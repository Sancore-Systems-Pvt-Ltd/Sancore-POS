<?php

namespace App\Http\Controllers\Reporting;

use App\Http\Controllers\Controller;
use App\Shared\Services\OperationsAudit;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ReportExportController extends Controller
{
    public function __invoke(Request $request, string $report, OperationsAudit $audit): StreamedResponse
    {
        $payload = ReportRegistry::execute($report, $request);
        $rows = ReportRegistry::extractRows($payload);
        $audit->record($request->user()->id, 'REP', 'report_exported', 'report', 0, [
            'report' => $report, 'filters' => $request->query(),
        ]);

        return response()->streamDownload(function () use ($rows): void {
            $output = fopen('php://output', 'wb');
            if ($rows !== []) {
                $columns = array_keys($rows[0]);
                fputcsv($output, $columns);
                foreach ($rows as $row) {
                    $values = [];
                    foreach ($columns as $column) {
                        $value = $row[$column] ?? null;
                        $value = is_array($value) ? json_encode($value) : $value;
                        $values[] = is_string($value) && preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
                    }
                    fputcsv($output, $values);
                }
            }
            fclose($output);
        }, $report.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
