<?php

namespace App\Jobs;

use App\Http\Controllers\Reporting\ReportRegistry;
use App\Models\User;
use App\Shared\Services\OperationsAudit;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

final class ExportReportJob implements ShouldQueue
{
    use Queueable;

    /**
     * @param  array<string, mixed>  $query
     */
    public function __construct(
        public readonly string $exportId,
        public readonly int $userId,
        public readonly string $report,
        public readonly array $query,
    ) {}

    public function handle(OperationsAudit $audit): void
    {
        $user = User::query()->findOrFail($this->userId);
        $request = Request::create('/reports/export/'.$this->report, 'GET', $this->query);
        $request->setUserResolver(fn (): User => $user);

        $payload = ReportRegistry::execute($this->report, $request);
        $rows = ReportRegistry::extractRows($payload);

        $stream = fopen('php://temp', 'w+b');
        if ($rows !== []) {
            $columns = array_keys($rows[0]);
            fputcsv($stream, $columns);
            foreach ($rows as $row) {
                $values = [];
                foreach ($columns as $column) {
                    $value = $row[$column] ?? null;
                    $value = is_array($value) ? json_encode($value) : $value;
                    $values[] = is_string($value) && preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
                }
                fputcsv($stream, $values);
            }
        }
        rewind($stream);
        $csv = stream_get_contents($stream) ?: '';
        fclose($stream);

        Storage::disk('local')->put("exports/{$this->exportId}.csv", $csv);
        $audit->record($this->userId, 'REP', 'report_export_ready', 'report', 0, [
            'export_id' => $this->exportId,
            'report' => $this->report,
        ]);
    }
}
