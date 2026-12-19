<?php

namespace App\Console\Commands;

use App\Console\Support\DatabaseClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;
use ZipArchive;

final class PosRestore extends Command
{
    protected $signature = 'pos:restore {archive} {--verify-only} {--files-path=}';

    protected $description = 'Verify a POS backup and restore it into an empty database and private file directory';

    public function handle(): int
    {
        $zip = new ZipArchive;
        if ($zip->open((string) $this->argument('archive')) !== true) {
            $this->error('Cannot open backup archive.');

            return self::FAILURE;
        }
        try {
            // Encrypted archives (NFR-08) need the password they were written with.
            if (($zip->statName('manifest.json')['encryption_method'] ?? 0) !== ZipArchive::EM_NONE) {
                $password = (string) config('pos.backup_password');
                if ($password === '' && $this->input->isInteractive()) {
                    $password = (string) $this->secret('Backup password (hidden)');
                }
                if ($password === '') {
                    throw new \RuntimeException('This backup is encrypted. Set POS_BACKUP_PASSWORD to the password it was created with.');
                }
                $zip->setPassword($password);
            }
            $manifestJson = $zip->getFromName('manifest.json');
            if ($manifestJson === false) {
                throw new \RuntimeException('Cannot read the backup: wrong password or damaged archive.');
            }
            $manifest = json_decode($manifestJson, true, flags: JSON_THROW_ON_ERROR);
            $sql = $zip->getFromName('database.sql');
            if ($manifest['format'] !== 1 || $sql === false || hash('sha256', $sql) !== $manifest['database_sha256']) {
                throw new \RuntimeException('Database backup checksum mismatch.');
            }
            foreach ($manifest['files'] as $name => $hash) {
                if (! str_starts_with($name, 'private/') || str_contains($name, '..') || str_contains($name, '\\')
                    || hash('sha256', (string) $zip->getFromName($name)) !== $hash) {
                    throw new \RuntimeException('Private file checksum or path mismatch.');
                }
            }
            if ($this->option('verify-only')) {
                $this->info('Backup checksums verified.');

                return self::SUCCESS;
            }
            $config = DB::connection()->getConfig();
            if (! in_array($config['driver'], ['mysql', 'mariadb'], true)) {
                throw new \RuntimeException('Restore requires MariaDB or MySQL.');
            }
            $tables = DB::select('SHOW TABLES');
            if ($tables !== []) {
                throw new \RuntimeException('Restore requires an empty target database.');
            }
            $privatePath = (string) ($this->option('files-path') ?: storage_path('app/private'));
            if (is_dir($privatePath) && count(scandir($privatePath)) > 2) {
                throw new \RuntimeException('Restore requires an empty private file directory.');
            }
            $binary = DatabaseClient::find('mysql') ?? throw new \RuntimeException('No database client found (mariadb or mysql).');
            $restore = new Process([
                $binary, '--host='.$config['host'], '--port='.(string) $config['port'],
                '--user='.$config['username'], $config['database'],
            ]);
            $restore->setEnv(['MYSQL_PWD' => (string) ($config['password'] ?? '')]);
            $restore->setInput($sql);
            $restore->run();
            if (! $restore->isSuccessful()) {
                throw new \RuntimeException($restore->getErrorOutput());
            }
            foreach (array_keys($manifest['files']) as $name) {
                $destination = $privatePath.DIRECTORY_SEPARATOR.substr($name, strlen('private/'));
                if (! is_dir(dirname($destination))) {
                    mkdir(dirname($destination), 0700, true);
                }
                file_put_contents($destination, $zip->getFromName($name));
                if (hash_file('sha256', $destination) !== $manifest['files'][$name]) {
                    throw new \RuntimeException('Restored private file checksum mismatch: '.$name);
                }
            }
            $tableCount = count(DB::select('SHOW TABLES'));
            if ($tableCount === 0) {
                throw new \RuntimeException('Restored database contains no tables.');
            }
            if (Schema::hasTable('data_recovery_verifications')) {
                DB::table('data_recovery_verifications')->insert([
                    'archive_sha256' => hash_file('sha256', (string) $this->argument('archive')),
                    'table_count' => $tableCount, 'private_file_count' => count($manifest['files']),
                    'status' => 'verified', 'verified_at' => now(),
                ]);
            }
            $this->info('Database and private files restored.');

            return self::SUCCESS;
        } catch (\Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } finally {
            $zip->close();
        }
    }
}
