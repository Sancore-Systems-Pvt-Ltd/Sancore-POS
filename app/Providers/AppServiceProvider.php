<?php

namespace App\Providers;

use App\Domain\Catalogue\Contracts\StockAvailability;
use App\Domain\Identity\Enums\PermissionCode;
use App\Domain\Identity\Enums\RoleCode;
use App\Domain\Identity\Services\AuthorizationService;
use App\Domain\Inventory\Services\MovementStockAvailability;
use App\Models\User;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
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

        // NFR-09: HTTPS links and Secure session cookies whenever HTTPS is enforced (see EnforceHttps).
        $proxies = trim((string) config('pos.trusted_proxies'));
        if ($proxies !== '') {
            TrustProxies::at($proxies === '*' ? '*' : array_map('trim', explode(',', $proxies)));
        }
        if (config('pos.force_https')) {
            URL::forceScheme('https');
            config(['session.secure' => true]);
        }

        if (! $this->app->environment('testing')) {
            return;
        }

        $connection = config('database.default');
        $settings = config("database.connections.{$connection}");
        // The opt-in AT-21 capacity benchmark rebuilds its own disposable schema (tests/Feature/Perf/CapacityBenchmarkTest).
        $allowed = getenv('POS_CAPACITY_BENCHMARK') === '1' ? ['sancore_pos_test', 'sancore_pos_bench'] : ['sancore_pos_test'];

        if (! in_array($connection, ['mariadb', 'mysql'], true)
            || ! in_array($settings['database'] ?? null, $allowed, true)
            || ! empty($settings['url'])) {
            throw new RuntimeException('Testing requires a MariaDB or MySQL connection to sancore_pos_test without DB_URL.');
        }
    }
}
