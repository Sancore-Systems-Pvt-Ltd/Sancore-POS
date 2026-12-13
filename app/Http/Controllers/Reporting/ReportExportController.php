<?php

namespace App\Http\Controllers\Reporting;

use App\Http\Controllers\Controller;
use App\Jobs\ExportReportJob;
use App\Shared\Services\OperationsAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ReportExportController extends Controller
{
    public function __invoke(Request $request, string $report, OperationsAudit $audit): StreamedResponse|JsonResponse
    {
        if ($request->boolean('async')) {
            ReportRegistry::resolve($report, $request->user());
            $exportId = (string) Str::uuid();
            ExportReportJob::dispatch($exportId, $request->user()->id, $report, $request->query());
            $audit->record($request->user()->id, 'REP', 'report_export_queued', 'report', 0, [
                'export_id' => $exportId, 'report' => $report,
            ]);

            return response()->json([
                'queued' => true,
                'export_id' => $exportId,
                'download_url' => route('reports.export.download', ['exportId' => $exportId]),
            ], 202);
        }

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

    public function download(string $exportId): StreamedResponse
    {
        $path = "exports/{$exportId}.csv";
        abort_unless(Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->download($path, "report-{$exportId}.csv", [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }
}
