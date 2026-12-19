<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// NFR-08 / NFR-18: daily encrypted backup with 30 daily restore points. pos:backup-daily records a failure as a failed
// job, which shows in administrator notifications and turns the /health backup and queue checks to "degraded".
Schedule::command('pos:backup-daily')->dailyAt('02:00')->withoutOverlapping()->name('pos-daily-backup');
