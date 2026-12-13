<?php

namespace App\Http\Controllers\Reporting;

use App\Http\Controllers\Controller;
use App\Jobs\ExportReportJob;
use App\Shared\Services\OperationsAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ReportExportController extends Controller
{
    public function __invoke(Request $request, string $report, OperationsAudit $audit): StreamedResponse|JsonResponse|RedirectResponse
    {
        if ($request->boolean('async')) {
            $definition = ReportRegistry::resolve($report, $request->user());
            if ($definition['mode'] === 'range') {
                $request->validate(['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from']]);
            }
            $id = (string) Str::uuid();
            DB::table('async_exports')->insert([
                'id' => $id, 'user_id' => $request->user()->id, 'kind' => 'report', 'name' => $report,
                'filters' => json_encode($request->except('async'), JSON_THROW_ON_ERROR),
                'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $audit->record($request->user()->id, 'REP', 'report_export_requested', 'report', 0, ['report' => $report, 'export_id' => $id]);
            ExportReportJob::dispatch($id)->onQueue('exports');

            return $request->expectsJson()
                ? response()->json([
                    'id' => $id, 'export_id' => $id, 'queued' => true, 'status' => 'pending',
                    'status_url' => route('exports.show', $id),
                    'download_url' => route('reports.export.download', ['exportId' => $id]),
                ], 202)
                : redirect()->route('notifications.index');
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

    /**
     * Legacy alias for a report export download: only the requesting user's own, completed export.
     */
    public function download(Request $request, string $exportId, AsyncExportController $exports): BinaryFileResponse
    {
        $kind = DB::table('async_exports')->where('id', $exportId)->where('user_id', $request->user()->id)->value('kind');
        abort_unless($kind === 'report', 404);

        return $exports->download($request, $exportId);
    }
}
