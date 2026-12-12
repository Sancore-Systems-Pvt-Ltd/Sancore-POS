<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use ZipArchive;

final class PosBackup extends Command
{
    protected $signature = 'pos:backup {archive}';

    protected $description = 'Create a database and private attachment backup archive';

    public function handle(): int
    {
        if (! class_exists(ZipArchive::class)) {
            $this->error('The PHP zip extension is required.');

            return self::FAILURE;
        }
        $connection = DB::connection();
        $config = $connection->getConfig();
        if (! in_array($config['driver'], ['mysql', 'mariadb'], true)) {
            $this->error('This backup command requires MariaDB or MySQL.');

            return self::FAILURE;
        }
        $binary = dirname(PHP_BINARY).DIRECTORY_SEPARATOR.'..'.DIRECTORY_SEPARATOR.'mysql'.DIRECTORY_SEPARATOR.'bin'.DIRECTORY_SEPARATOR.'mysqldump.exe';
        $dump = new Process([
            is_file($binary) ? $binary : 'mariadb-dump', '--single-transaction', '--routines', '--triggers',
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
            'format' => 1, 'created_at' => now()->toIso8601String(),
            'database_sha256' => hash('sha256', $sql), 'files' => $files,
        ], JSON_THROW_ON_ERROR));
        $zip->close();
        $this->info('Backup created at '.$archivePath);

        return self::SUCCESS;
    }
}
