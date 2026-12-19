<?php

namespace App\Console\Commands;

use App\Console\Support\DatabaseClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use ZipArchive;

final class PosBackup extends Command
{
    protected $signature = 'pos:backup {archive}';

    protected $description = 'Create a database and private attachment backup archive, encrypted with POS_BACKUP_PASSWORD';

    public function handle(): int
    {
        if (! class_exists(ZipArchive::class)) {
            $this->error('The PHP zip extension is required.');

            return self::FAILURE;
        }
        // NFR-08: every entry is AES-256 encrypted. A shop install refuses to write an unencrypted archive; only local
        // development and tests may, with a warning.
        $password = (string) config('pos.backup_password');
        if ($password === '' && ! app()->environment(['local', 'testing'])) {
            $this->error('POS_BACKUP_PASSWORD is not set. Backups contain customer and financial data and must be encrypted.');

            return self::FAILURE;
        }
        if ($password === '') {
            $this->warn('POS_BACKUP_PASSWORD is not set: writing an UNENCRYPTED archive (local/testing only).');
        } elseif (! ZipArchive::isEncryptionMethodSupported(ZipArchive::EM_AES_256)) {
            $this->error('This PHP zip extension cannot write AES-256 encrypted archives.');

            return self::FAILURE;
        }
        $connection = DB::connection();
        $config = $connection->getConfig();
        if (! in_array($config['driver'], ['mysql', 'mariadb'], true)) {
            $this->error('This backup command requires MariaDB or MySQL.');

            return self::FAILURE;
        }
        $binary = DatabaseClient::find('mysqldump');
        if ($binary === null) {
            $this->error('No database dump tool found (mariadb-dump or mysqldump).');

            return self::FAILURE;
        }
        // --no-tablespaces: MySQL 8 otherwise needs the PROCESS privilege for a non-root account.
        $dump = new Process([
            $binary, '--single-transaction', '--routines', '--triggers', '--no-tablespaces',
            '--host='.$config['host'], '--port='.(string) $config['port'],
            '--user='.$config['username'], $config['database'],
        ]);
        $dump->setEnv(['MYSQL_PWD' => (string) ($config['password'] ?? '')]);
        $dump->run();
        if (! $dump->isSuccessful()) {
            $this->error($dump->getErrorOutput());

            return self::FAILURE;
        }
        $archivePath = (string) $this->argument('archive');
        $zip = new ZipArchive;
        if ($zip->open($archivePath, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            $this->error('Cannot create backup archive.');

            return self::FAILURE;
        }
        $sql = $dump->getOutput();
        $zip->addFromString('database.sql', $sql);
        $files = [];
        $privatePath = storage_path('app/private');
        if (is_dir($privatePath)) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($privatePath, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if (! $file->isFile() || $file->isLink()) {
                    continue;
                }
                $relative = substr($file->getPathname(), strlen($privatePath) + 1);
                $name = 'private/'.str_replace('\\', '/', $relative);
                $zip->addFile($file->getPathname(), $name);
                $files[$name] = hash_file('sha256', $file->getPathname());
            }
        }
        $zip->addFromString('manifest.json', json_encode([
            'format' => 1, 'created_at' => now()->toIso8601String(), 'encrypted' => $password !== '',
            'database_sha256' => hash('sha256', $sql), 'files' => $files,
        ], JSON_THROW_ON_ERROR));
        if ($password !== '') {
            for ($index = 0; $index < $zip->numFiles; $index++) {
                if (! $zip->setEncryptionIndex($index, ZipArchive::EM_AES_256, $password)) {
                    $zip->close();
                    @unlink($archivePath);
                    $this->error('Cannot encrypt the backup archive.');

                    return self::FAILURE;
                }
            }
        }
        if (! $zip->close()) {
            @unlink($archivePath);
            $this->error('Cannot write the backup archive.');

            return self::FAILURE;
        }
        @chmod($archivePath, 0600);
        $this->info('Backup created at '.$archivePath);

        return self::SUCCESS;
    }
}
