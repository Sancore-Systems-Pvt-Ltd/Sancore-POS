<?php

namespace Tests\Feature\Ops;

use App\Console\Support\DatabaseClient;
use Illuminate\Support\Facades\File;
use Tests\TestCase;
use ZipArchive;

/** NFR-08: backup archives are AES-256 encrypted and can only be verified or restored with their password. */
final class EncryptedBackupTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        if (DatabaseClient::find('mysqldump') === null) {
            $this->markTestSkipped('No mariadb-dump or mysqldump on this machine.');
        }
        $this->directory = storage_path('framework/testing/encrypted-backup-'.uniqid());
        File::makeDirectory($this->directory, 0755, true);
    }

    protected function tearDown(): void
    {
        if (isset($this->directory)) {
            File::deleteDirectory($this->directory);
        }
        parent::tearDown();
    }

    public function test_nfr08_backup_entries_are_encrypted_and_verify_only_with_the_password(): void
    {
        config(['pos.backup_password' => 'correct horse battery 2026']);
        $archive = $this->directory.DIRECTORY_SEPARATOR.'backup.zip';

        $this->artisan('pos:backup', ['archive' => $archive])->assertSuccessful();

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($archive));
        $this->assertGreaterThanOrEqual(2, $zip->numFiles);
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $this->assertSame(ZipArchive::EM_AES_256, $zip->statIndex($index)['encryption_method'], $zip->getNameIndex($index));
        }
        $this->assertFalse($zip->getFromName('database.sql'), 'The dump must not be readable without the password.');
        $zip->close();
        $this->assertStringNotContainsString('CREATE TABLE', (string) file_get_contents($archive));

        $this->artisan('pos:restore', ['archive' => $archive, '--verify-only' => true])
            ->expectsOutputToContain('Backup checksums verified.')->assertSuccessful();

        config(['pos.backup_password' => 'wrong password']);
        $this->artisan('pos:restore', ['archive' => $archive, '--verify-only' => true])
            ->expectsOutputToContain('wrong password or damaged archive')->assertFailed();

        config(['pos.backup_password' => '']);
        $this->artisan('pos:restore', ['archive' => $archive, '--verify-only' => true, '--no-interaction' => true])
            ->expectsOutputToContain('This backup is encrypted')->assertFailed();
    }

    public function test_nfr08_a_shop_install_refuses_to_write_an_unencrypted_backup(): void
    {
        config(['pos.backup_password' => '']);
        $archive = $this->directory.DIRECTORY_SEPARATOR.'plain.zip';

        $this->app->detectEnvironment(fn (): string => 'production');
        try {
            $this->artisan('pos:backup', ['archive' => $archive])
                ->expectsOutputToContain('POS_BACKUP_PASSWORD is not set')->assertFailed();
        } finally {
            $this->app->detectEnvironment(fn (): string => 'testing');
        }
        $this->assertFileDoesNotExist($archive);
    }
}
