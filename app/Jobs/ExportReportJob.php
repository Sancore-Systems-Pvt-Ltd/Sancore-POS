<?php

namespace App\Jobs;

use App\Domain\Identity\Services\AuthorizationService;
use App\Http\Controllers\Data\PortableExportController;
use App\Http\Controllers\Reporting\ReportRegistry;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

final class ExportReportJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $exportId) {}

    public function handle(): void
    {
        $export = DB::table('async_exports')->where('id', $this->exportId)->first();
        if ($export === null || $export->status !== 'pending') {
            return;
        }
        $user = User::findOrFail($export->user_id);
        $path = 'exports/'.$this->exportId.'.csv';
        $disk = Storage::disk('local');
        $disk->makeDirectory('exports');
        $stream = fopen($disk->path($path), 'wb');
        if ($stream === false) {
            throw new \RuntimeException('Cannot create export file.');
        }
        try {
            $permission = $export->kind === 'report' ? 'reports.export' : 'protected_data.export';
            abort_unless(app(AuthorizationService::class)->allows($user, $permission), 403);
            if ($export->kind === 'report') {
                $request = Request::create('/reports/export/'.$export->name, 'GET', json_decode($export->filters ?: '{}', true));
                $request->setUserResolver(fn () => $user);
                $rows = ReportRegistry::extractRows(ReportRegistry::execute($export->name, $request));
                $columns = $rows === [] ? [] : array_keys($rows[0]);
                if ($columns !== []) {
                    fputcsv($stream, $columns);
                }
                foreach ($rows as $row) {
                    $this->writeRow($stream, $columns, $row);
                }
            } else {
                $table = PortableExportController::tableFor($export->name);
                $columns = Schema::getColumnListing($table);
                fputcsv($stream, $columns);
                DB::table($table)->orderBy('id')->chunk(500, function ($rows) use ($stream, $columns): void {
                    foreach ($rows as $row) {
                        $this->writeRow($stream, $columns, (array) $row);
                    }
                });
            }
            DB::table('async_exports')->where('id', $this->exportId)->update([
                'status' => 'ready', 'path' => $path, 'updated_at' => now(),
            ]);
        } catch (\Throwable $exception) {
            fclose($stream);
            $stream = null;
            $disk->delete($path);
            DB::table('async_exports')->where('id', $this->exportId)->update([
                'status' => 'failed', 'error' => 'Export generation failed.', 'updated_at' => now(),
            ]);
            throw $exception;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    private function writeRow($stream, array $columns, array $row): void
    {
        $values = [];
        foreach ($columns as $column) {
            $value = $row[$column] ?? null;
            $value = is_array($value) ? json_encode($value) : $value;
            $values[] = is_string($value) && preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
        }
        fputcsv($stream, $values);
    }
}
