<?php

namespace App\Console\Support;

use Symfony\Component\Process\ExecutableFinder;

/**
 * Locates the MariaDB/MySQL command-line tools for backup and restore: XAMPP's bundled copy next to PHP on Windows,
 * otherwise whichever of the MariaDB or MySQL names is on PATH (MySQL 8.4 servers ship only mysqldump/mysql).
 */
final class DatabaseClient
{
    /** @param  'mysqldump'|'mysql'  $tool */
    public static function find(string $tool): ?string
    {
        $xampp = dirname(PHP_BINARY).DIRECTORY_SEPARATOR.'..'.DIRECTORY_SEPARATOR.'mysql'.DIRECTORY_SEPARATOR.'bin'.DIRECTORY_SEPARATOR.$tool.'.exe';
        if (is_file($xampp)) {
            return $xampp;
        }
        $finder = new ExecutableFinder;
        foreach ($tool === 'mysqldump' ? ['mariadb-dump', 'mysqldump'] : ['mariadb', 'mysql'] as $name) {
            $path = $finder->find($name);
            if ($path !== null) {
                return $path;
            }
        }

        return null;
    }
}
