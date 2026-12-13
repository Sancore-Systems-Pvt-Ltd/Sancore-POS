<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::call(function (): void {
    $directory = (string) env('POS_BACKUP_PATH', storage_path('app/backups'));
    if (! is_dir($directory)) {
        mkdir($directory, 0700, true);
    }
    $archive = $directory.DIRECTORY_SEPARATOR.'pos-backup-'.now()->format('Y-m-d_His').'.zip';
    $exit = Artisan::call('pos:backup', ['archive' => $archive]);
    if ($exit !== 0) {
        Log::error('Scheduled daily POS backup failed.', ['archive' => $archive, 'output' => Artisan::output()]);

        return;
    }
    Artisan::call('pos:backup-prune', ['--days' => 30, '--path' => $directory]);
})->dailyAt('02:00')->name('pos-daily-backup');
