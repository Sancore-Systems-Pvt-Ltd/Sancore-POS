<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if (! $this->app->environment('testing')) {
            return;
        }

        $connection = config('database.default');
        $settings = config("database.connections.{$connection}");

        if (! in_array($connection, ['mariadb', 'mysql'], true)
            || ($settings['database'] ?? null) !== 'sancore_pos_test'
            || ! empty($settings['url'])) {
            throw new RuntimeException('Testing requires a MariaDB or MySQL connection to sancore_pos_test without DB_URL.');
        }
    }
}
