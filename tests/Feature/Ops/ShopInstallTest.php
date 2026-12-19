<?php

namespace Tests\Feature\Ops;

use App\Domain\Identity\Enums\RoleCode;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** First-administrator provisioning, the demo-seeder guard and HTTPS enforcement for a shop install. */
final class ShopInstallTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Shop-admin-2026';

    public function test_create_admin_provisions_the_first_administrator_with_a_hidden_password(): void
    {
        DB::table('roles')->delete();

        $this->artisan('pos:create-admin', ['email' => 'Owner@Shop.test', '--name' => 'Shop Owner'])
            ->expectsQuestion('Password (hidden)', self::PASSWORD)
            ->expectsQuestion('Confirm password', self::PASSWORD)
            ->expectsOutputToContain('Created administrator owner@shop.test.')
            ->assertSuccessful();

        $user = User::query()->where('email', 'owner@shop.test')->firstOrFail();
        $this->assertTrue($user->active);
        $this->assertTrue(Hash::check(self::PASSWORD, $user->password));
        $this->assertTrue($this->isAdministrator($user->id), 'Roles are seeded and the Administrator role assigned.');
        $this->assertDatabaseHas('identity_audit_events', ['subject_user_id' => $user->id, 'action' => 'user_created', 'actor_id' => null]);
        $this->assertDatabaseHas('identity_audit_events', ['subject_user_id' => $user->id, 'action' => 'role_assigned']);
        $this->assertStringNotContainsString(self::PASSWORD, (string) DB::table('identity_audit_events')->pluck('details')->implode(' '));
    }

    public function test_create_admin_rejects_weak_passwords_and_existing_accounts(): void
    {
        $this->artisan('pos:create-admin', ['email' => 'owner@shop.test', '--name' => 'Owner'])
            ->expectsQuestion('Password (hidden)', 'short')->expectsQuestion('Confirm password', 'short')
            ->expectsQuestion('Password (hidden)', 'longenoughbutnodigits')->expectsQuestion('Confirm password', 'longenoughbutnodigits')
            ->expectsQuestion('Password (hidden)', self::PASSWORD)->expectsQuestion('Confirm password', 'Different-2026')
            ->expectsOutputToContain('No password was set.')
            ->assertFailed();
        $this->assertDatabaseMissing('users', ['email' => 'owner@shop.test']);

        $staff = User::factory()->create(['email' => 'manager@shop.test']);
        $this->artisan('pos:create-admin', ['email' => 'manager@shop.test'])
            ->expectsOutputToContain('already exists')->assertFailed();
        $this->assertFalse($this->isAdministrator($staff->id));

        $this->artisan('pos:create-admin', ['email' => 'manager@shop.test', '--existing' => true])
            ->expectsOutputToContain('Granted the Administrator role to manager@shop.test.')->assertSuccessful();
        $this->assertTrue($this->isAdministrator($staff->id));
    }

    public function test_create_admin_can_email_a_reset_link_instead_of_taking_a_password(): void
    {
        Notification::fake();

        $this->artisan('pos:create-admin', ['email' => 'owner@shop.test', '--name' => 'Owner', '--send-reset-link' => true])
            ->expectsOutputToContain('A password reset link was sent to owner@shop.test.')
            ->assertSuccessful();

        $user = User::query()->where('email', 'owner@shop.test')->firstOrFail();
        Notification::assertSentTo($user, ResetPassword::class);
        $this->assertTrue($this->isAdministrator($user->id));
    }

    public function test_the_demo_user_is_never_seeded_outside_local_and_testing(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        try {
            $this->artisan('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true])
                ->expectsOutputToContain('Skipped the demo user')->assertSuccessful();
        } finally {
            $this->app->detectEnvironment(fn (): string => 'testing');
        }

        $this->assertDatabaseMissing('users', ['email' => 'maya@example.com']);
        $this->assertDatabaseHas('roles', ['code' => RoleCode::Administrator->value]);
    }

    public function test_nfr09_plain_http_is_redirected_or_refused_and_https_carries_hsts(): void
    {
        config(['pos.force_https' => true]);

        $this->get('http://localhost/login?next=pos')->assertStatus(301)
            ->assertRedirect('https://localhost/login?next=pos');
        $this->post('http://localhost/login', ['email' => 'a@b.test', 'password' => 'x'])->assertForbidden();
        $this->get('http://localhost/up')->assertOk();

        $this->get('https://localhost/login')->assertOk()
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }

    public function test_nfr09_https_is_not_forced_when_disabled(): void
    {
        config(['pos.force_https' => false]);

        $this->get('http://localhost/login')->assertOk()->assertHeaderMissing('Strict-Transport-Security');
    }

    private function isAdministrator(int $userId): bool
    {
        return DB::table('role_assignments')->join('roles', 'roles.id', '=', 'role_assignments.role_id')
            ->where('role_assignments.user_id', $userId)->where('roles.code', RoleCode::Administrator->value)->exists();
    }
}
