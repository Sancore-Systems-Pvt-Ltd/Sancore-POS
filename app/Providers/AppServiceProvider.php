<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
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
        Gate::define('administer-organization', function (User $user): bool {
            $email = config('organization.setup_admin_email');

            return is_string($email)
                && $email !== ''
                && strcasecmp($user->email, $email) === 0;
        });

        Gate::define('manage-organization', fn (User $user): bool => $user->can('administer-organization')
            || DB::table('store_manager_roles')->where('user_id', $user->id)->exists());

        Gate::define('post-setup-sale', fn (User $user): bool => $user->can('manage-organization')
            || DB::table('cashier_roles')->where('user_id', $user->id)->exists());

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
