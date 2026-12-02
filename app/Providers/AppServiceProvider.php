<?php

namespace App\Providers;

use App\Domain\Catalogue\Contracts\StockAvailability;
use App\Domain\Identity\Enums\PermissionCode;
use App\Domain\Identity\Enums\RoleCode;
use App\Domain\Identity\Services\AuthorizationService;
use App\Domain\Inventory\Services\MovementStockAvailability;
use App\Models\User;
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
        $this->app->bind(StockAvailability::class, MovementStockAvailability::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $authorization = app(AuthorizationService::class);

        foreach (PermissionCode::cases() as $permission) {
            Gate::define(
                $permission->value,
                fn (User $user): bool => $authorization->allows($user, $permission),
            );
        }

        Gate::define(
            'administer-organization',
            fn (User $user): bool => $authorization->hasRole($user, RoleCode::Administrator),
        );

        Gate::define(
            'manage-organization',
            fn (User $user): bool => $authorization->allows($user, PermissionCode::OrganizationView),
        );

        Gate::define(
            'post-setup-sale',
            fn (User $user): bool => $authorization->allows($user, PermissionCode::SetupSalesView),
        );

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
