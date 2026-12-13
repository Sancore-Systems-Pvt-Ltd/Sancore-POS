<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

final class BackupScheduleTest extends TestCase
{
    use RefreshDatabase;

    public function test_prune_removes_only_expired_daily_archives(): void
    {
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pos-backup-test-'.bin2hex(random_bytes(5));
        mkdir($directory);
        config(['pos.backup_path' => $directory]);
        $old = $directory.DIRECTORY_SEPARATOR.'pos-2020-01-01-020000.zip';
        $recent = $directory.DIRECTORY_SEPARATOR.'pos-'.now()->format('Y-m-d-His').'.zip';
        $manual = $directory.DIRECTORY_SEPARATOR.'manual.zip';
        foreach ([$old, $recent, $manual] as $path) {
            file_put_contents($path, 'test');
        }
        touch($old, now()->subDays(31)->getTimestamp());

        try {
            $this->assertSame(0, Artisan::call('pos:backup-daily', ['--prune-only' => true]));
            $this->assertFileDoesNotExist($old);
            $this->assertFileExists($recent);
            $this->assertFileExists($manual);
        } finally {
            foreach (glob($directory.DIRECTORY_SEPARATOR.'*') ?: [] as $path) {
                unlink($path);
            }
            rmdir($directory);
        }
    }

    public function test_directory_failure_is_logged(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'pos-backup-block-');
        config(['pos.backup_path' => $path]);
        Log::spy();

        try {
            $this->assertSame(1, Artisan::call('pos:backup-daily'));
            Log::shouldHaveReceived('error')->with('Scheduled POS backup failed', \Mockery::type('array'));
            $this->assertDatabaseHas('failed_jobs', ['queue' => 'backups']);
        } finally {
            unlink($path);
        }
    }
}
