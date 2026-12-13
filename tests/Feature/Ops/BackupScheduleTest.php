<?php

namespace Tests\Feature\Ops;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

final class BackupScheduleTest extends TestCase
{
    public function test_nfr08_backup_prune_removes_archives_older_than_30_days(): void
    {
        $dir = storage_path('framework/testing/backup-prune-'.uniqid());
        File::makeDirectory($dir, 0755, true);

        $old = $dir.DIRECTORY_SEPARATOR.'old-backup.zip';
        $recent = $dir.DIRECTORY_SEPARATOR.'recent-backup.zip';
        file_put_contents($old, 'old');
        file_put_contents($recent, 'recent');
        touch($old, now()->subDays(31)->getTimestamp());
        touch($recent, now()->subDays(5)->getTimestamp());

        $this->artisan('pos:backup-prune', ['--days' => 30, '--path' => $dir])
            ->assertSuccessful();

        $this->assertFileDoesNotExist($old);
        $this->assertFileExists($recent);

        File::deleteDirectory($dir);
    }
}
