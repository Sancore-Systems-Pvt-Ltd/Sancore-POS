<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

final class PosBackupDaily extends Command
{
    protected $signature = 'pos:backup-daily {--prune-only}';

    protected $description = 'Create a daily POS backup and remove expired daily archives';

    public function handle(): int
    {
        $directory = (string) config('pos.backup_path');
        if (is_file($directory) || (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory))) {
            return $this->failBackup('Cannot create backup directory.');
        }

        if (! $this->option('prune-only')) {
            $archive = $directory.DIRECTORY_SEPARATOR.'pos-'.now()->format('Y-m-d-His').'.zip';
            try {
                $result = Artisan::call('pos:backup', ['archive' => $archive]);
                if ($result !== self::SUCCESS) {
                    return $this->failBackup(trim(Artisan::output()) ?: 'Backup command failed.');
                }
            } catch (\Throwable $exception) {
                return $this->failBackup($exception->getMessage());
            }
        }

        $cutoff = now()->subDays((int) config('pos.backup_retention_days'))->startOfDay()->getTimestamp();
        // Also prune archives named by the earlier scheduler closure (pos-backup-YYYY-MM-DD_HHMMSS.zip).
        $daily = [...(glob($directory.DIRECTORY_SEPARATOR.'pos-????-??-??-??????.zip') ?: []),
            ...(glob($directory.DIRECTORY_SEPARATOR.'pos-backup-????-??-??_??????.zip') ?: [])];
        foreach ($daily as $path) {
            if (is_file($path) && filemtime($path) < $cutoff && ! unlink($path)) {
                Log::warning('Could not prune expired POS backup', ['path' => $path]);
            }
        }

        return self::SUCCESS;
    }

    private function failBackup(string $reason): int
    {
        Log::error('Scheduled POS backup failed', ['reason' => $reason]);
        try {
            DB::table('failed_jobs')->insert([
                'uuid' => (string) Str::uuid(),
                'connection' => 'scheduler',
                'queue' => 'backups',
                'payload' => json_encode(['displayName' => 'Scheduled POS backup'], JSON_THROW_ON_ERROR),
                'exception' => $reason,
                'failed_at' => now(),
            ]);
        } catch (\Throwable $exception) {
            Log::error('Could not record scheduled POS backup alert', ['reason' => $exception->getMessage()]);
        }
        $this->error($reason);

        return self::FAILURE;
    }
}
