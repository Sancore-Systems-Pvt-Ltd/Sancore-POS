<?php

namespace Tests\Feature\Identity;

use App\Domain\Identity\Enums\PermissionCode;
use App\Domain\Identity\Enums\RoleCode;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Tests\TestCase;

class IdentityAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_staff_authenticates_and_inactive_staff_is_rejected_generically(): void
    {
        $active = User::factory()->create();

        $this->post('/login', ['email' => $active->email, 'password' => 'password'])
            ->assertRedirect('/');
        $this->assertAuthenticatedAs($active);
        $this->assertDatabaseHas('auth_sessions', ['user_id' => $active->id, 'revoked_at' => null]);

        $this->post('/logout')->assertRedirect('/login');
        $active->forceFill(['active' => false, 'deactivated_at' => now()])->save();

        $this->from('/login')->post('/login', ['email' => $active->email, 'password' => 'password'])
            ->assertRedirect('/login')->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_password_reset_request_does_not_disclose_account_existence(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        $existing = $this->post('/forgot-password', ['email' => $user->email]);
        $missing = $this->post('/forgot-password', ['email' => 'missing@example.com']);

        $existing->assertSessionHas('status', 'If an active account matches that address, a password reset link has been sent.');
        $missing->assertSessionHas('status', 'If an active account matches that address, a password reset link has been sent.');
        Notification::assertSentTo($user, ResetPassword::class);
    }

    public function test_password_reset_revokes_existing_sessions(): void
    {
        $user = User::factory()->create();
        $sessionId = (string) Str::uuid();
        DB::table('auth_sessions')->insert([
            'id' => $sessionId,
            'user_id' => $user->id,
            'last_activity_at' => now(),
            'expires_at' => now()->addHour(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $token = Password::broker()->createToken($user);

        $this->post('/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'A-new-secure-password-123!',
            'password_confirmation' => 'A-new-secure-password-123!',
        ])->assertRedirect('/login');

        $this->assertTrue(Hash::check('A-new-secure-password-123!', $user->fresh()->password));
        $this->assertDatabaseMissing('auth_sessions', ['id' => $sessionId, 'revoked_at' => null]);
    }

    public function test_revoked_tracked_session_is_rejected_on_the_next_request(): void
    {
        $user = User::factory()->create();
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/');
        $sessionId = session('identity_auth_session_id');
        DB::table('auth_sessions')->where('id', $sessionId)->update(['revoked_at' => now()]);

        $this->get('/approvals')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_administrator_manages_users_roles_and_sessions_without_deleting_history(): void
    {
        Notification::fake();
        $admin = User::factory()->create();
        $this->assignRole($admin, RoleCode::Administrator);

        $this->actingAs($admin)->withoutVite()->get('/identity')->assertOk();
        $this->post('/identity/users', ['name' => 'Cashier One', 'email' => 'cashier@example.com'])
            ->assertRedirect();
        $cashier = User::query()->where('email', 'cashier@example.com')->firstOrFail();
        Notification::assertSentTo($cashier, ResetPassword::class);

        $this->post('/identity/roles', [
            'user_id' => $cashier->id,
            'role' => RoleCode::Cashier->value,
            'enabled' => 1,
        ])->assertRedirect();
        $this->assertTrue($cashier->fresh()->roles()->where('code', RoleCode::Cashier->value)->exists());

        DB::table('auth_sessions')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $cashier->id,
            'last_activity_at' => now(), 'expires_at' => now()->addHour(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->patch("/identity/users/{$cashier->id}/status", ['active' => 0])->assertRedirect();
        $this->assertFalse($cashier->fresh()->active);
        $this->assertDatabaseMissing('auth_sessions', ['user_id' => $cashier->id, 'revoked_at' => null]);
        $this->assertDatabaseHas('identity_audit_events', [
            'actor_id' => $admin->id, 'subject_user_id' => $cashier->id, 'action' => 'user_deactivated',
        ]);
    }

    public function test_auditor_is_read_only_and_protected_export_is_separate(): void
    {
        $auditor = User::factory()->create();
        $this->assignRole($auditor, RoleCode::Auditor);

        $this->actingAs($auditor)->withoutVite()->get('/identity')->assertOk();
        $this->post('/identity/users', ['name' => 'Denied', 'email' => 'denied@example.com'])
            ->assertForbidden();
        $this->assertFalse($auditor->can(PermissionCode::ProtectedDataExport->value));

        $this->assignRole($auditor, RoleCode::ProtectedDataExporter);
        $this->assertTrue($auditor->can(PermissionCode::ProtectedDataExport->value));
    }

    public function test_location_scope_rejects_a_direct_request_for_another_location(): void
    {
        $manager = User::factory()->create();
        $this->assignRole($manager, RoleCode::StoreManager);
        $first = DB::table('locations')->insertGetId(['code' => 'ONE', 'name' => 'One']);
        $second = DB::table('locations')->insertGetId(['code' => 'TWO', 'name' => 'Two']);
        DB::table('location_staff')->insert(['user_id' => $manager->id, 'location_id' => $first]);

        $this->actingAs($manager)->patch("/setup/locations/{$second}", [
            'code' => 'TWO', 'name' => 'Changed', 'active' => true,
        ])->assertForbidden();
        $this->assertDatabaseHas('locations', ['id' => $second, 'name' => 'Two']);
    }

    public function test_approval_cannot_be_self_approved_and_matches_only_its_exact_action(): void
    {
        $cashier = User::factory()->create();
        $admin = User::factory()->create();
        $this->assignRole($cashier, RoleCode::Cashier);
        $this->assignRole($admin, RoleCode::Administrator);
        $register = $this->createRegisterAndScope($cashier);

        $this->actingAs($cashier)->post('/approvals', [
            'permission' => PermissionCode::PricesOverride->value,
            'register_id' => $register,
            'amount_minor' => 2500,
            'reason' => 'Customer-approved exception.',
        ])->assertRedirect();
        $approval = DB::table('approvals')->first();

        $this->assignRole($cashier, RoleCode::Administrator);
        $this->withoutVite()
            ->patch("/approvals/{$approval->id}", ['decision' => 'approved'])
            ->assertConflict();
        $this->actingAs($admin)->patch("/approvals/{$approval->id}", ['decision' => 'approved'])
            ->assertRedirect();
        $this->assertDatabaseHas('approvals', [
            'id' => $approval->id, 'approver_id' => $admin->id, 'status' => 'approved',
        ]);
    }

    public function test_price_override_consumes_only_an_exact_matching_approval(): void
    {
        $cashier = User::factory()->create();
        $this->assignRole($cashier, RoleCode::Cashier);
        $register = $this->createRegisterAndScope($cashier);
        $location = DB::table('registers')->where('id', $register)->value('location_id');
        DB::table('business_settings')->where('id', 1)->update([
            'currency' => 'LKR', 'inventory_start_date' => '2026-11-30',
        ]);
        $stock = DB::table('opening_stock')->insertGetId([
            'location_id' => $location, 'sku' => 'APPROVAL-ITEM', 'name' => 'Approval item',
            'quantity' => 5, 'available_quantity' => 5, 'unit_cost_minor' => 1000,
            'selling_price_minor' => 2000, 'inventory_start_date' => '2026-11-30',
            'currency' => 'LKR', 'valuation_method' => 'fifo', 'posted_by' => $cashier->id,
            'posted_at' => now(),
        ]);
        $tender = DB::table('tenders')->insertGetId([
            'code' => 'CASH', 'name' => 'Cash', 'type' => 'cash', 'active' => true,
        ]);
        $permission = DB::table('permissions')->where('code', PermissionCode::PricesOverride->value)->value('id');
        $approval = DB::table('approvals')->insertGetId([
            'requester_id' => $cashier->id, 'approver_id' => null, 'permission_id' => $permission,
            'location_id' => $location, 'register_id' => $register, 'amount_minor' => 2500,
            'status' => 'approved', 'reason' => 'Exact approved price', 'requested_at' => now(),
            'decided_at' => now(), 'expires_at' => now()->addMinutes(30),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $sale = [
            'request_id' => (string) Str::uuid(), 'register_id' => $register,
            'opening_stock_id' => $stock, 'tender_id' => $tender, 'quantity' => 1,
            'override_price' => 1, 'unit_price_minor' => 2500, 'amount_minor' => 2500,
            'approval_id' => $approval,
        ];
        $this->actingAs($cashier)->post('/sample-sales', $sale)->assertRedirect();
        $this->assertDatabaseHas('approvals', ['id' => $approval, 'status' => 'consumed']);
        $this->assertDatabaseHas('setup_sales', ['posted_by' => $cashier->id, 'unit_price_minor' => 2500]);

        $this->postJson('/sample-sales', array_replace($sale, [
            'request_id' => (string) Str::uuid(), 'unit_price_minor' => 2600, 'amount_minor' => 2600,
        ]))->assertConflict();
    }

    private function assignRole(User $user, RoleCode $role): void
    {
        $roleId = DB::table('roles')->where('code', $role->value)->value('id');
        DB::table('role_assignments')->insert([
            'user_id' => $user->id,
            'role_id' => $roleId,
            'assigned_by' => null,
            'assigned_at' => now(),
        ]);
    }

    private function createRegisterAndScope(User $user): int
    {
        $location = DB::table('locations')->insertGetId(['code' => 'MAIN', 'name' => 'Main']);
        $register = DB::table('registers')->insertGetId([
            'location_id' => $location, 'code' => 'FRONT', 'name' => 'Front',
        ]);
        DB::table('location_staff')->insert(['user_id' => $user->id, 'location_id' => $location]);
        DB::table('register_staff')->insert([
            'user_id' => $user->id, 'location_id' => $location, 'register_id' => $register,
        ]);

        return $register;
    }
}
