<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

final class PosBackupPrune extends Command
{
    protected $signature = 'pos:backup-prune {--days= : Days to keep (default POS_BACKUP_RETENTION_DAYS, 30)} {--path=}';

    protected $description = 'Prune POS backup archives older than the configured retention period';

    public function handle(): int
    {
        $days = max(1, (int) ($this->option('days') ?: config('pos.backup_retention_days')));
        $directory = (string) ($this->option('path') ?: env('POS_BACKUP_PATH', storage_path('app/backups')));
        if (! is_dir($directory)) {
            $this->info('Backup directory does not exist; nothing to prune.');

            return self::SUCCESS;
        }

        $cutoff = now()->subDays($days)->getTimestamp();
        $deleted = 0;
        foreach (glob($directory.DIRECTORY_SEPARATOR.'*.zip') ?: [] as $file) {
            if (is_file($file) && filemtime($file) !== false && filemtime($file) < $cutoff) {
                if (@unlink($file)) {
                    $deleted++;
                }
            }
        }

        $this->info("Pruned {$deleted} backup archive(s) older than {$days} days.");

        return self::SUCCESS;
    }
}
