<?php

namespace Tests\Feature;

use App\Domain\Identity\Enums\RoleCode;
use App\Models\User;
use App\Organization\AllocateDocumentNumber;
use App\Organization\ReceiptPrintConfiguration;
use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OrganizationSetupTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_open_setup(): void
    {
        $this->get('/setup')->assertRedirect('/login');
    }

    public function test_setup_admin_can_sign_in_and_out(): void
    {
        $admin = User::factory()->create();
        $this->assignRole($admin, RoleCode::Administrator);

        $this->withoutVite()->get('/login')->assertOk()->assertSee('Staff sign in');

        $staff = User::factory()->create();
        $this->from('/login')->post('/login', ['email' => $staff->email, 'password' => 'password'])
            ->assertRedirect('/');
        $this->assertAuthenticatedAs($staff);
        $this->post('/logout')->assertRedirect('/login');

        $this->post('/login', ['email' => $admin->email, 'password' => 'password'])
            ->assertRedirect('/setup');
        $this->assertAuthenticatedAs($admin);

        $this->post('/logout')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_only_designated_admin_can_manage_locations_and_registers(): void
    {
        $admin = User::factory()->create();
        $this->assignRole($admin, RoleCode::Administrator);

        $location = ['code' => 'main', 'name' => 'Main branch', 'active' => true];

        $this->actingAs(User::factory()->create())
            ->post('/setup/locations', $location)
            ->assertForbidden();

        $this->actingAs($admin)
            ->post('/setup/locations', $location)
            ->assertRedirect('/setup');

        $this->postJson('/setup/locations', $location)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('code');

        $locationId = DB::table('locations')->where('code', 'MAIN')->value('id');
        $this->patch("/setup/locations/{$locationId}", $location)
            ->assertRedirect('/setup');

        $register = ['location_id' => $locationId, 'code' => 'one', 'name' => 'Counter one', 'active' => true];
        $this->post('/setup/registers', $register)->assertRedirect('/setup');
        $registerId = DB::table('registers')->where('code', 'ONE')->value('id');
        $this->assertNotNull($registerId);
        $register['receipt_footer'] = 'Thank you';
        $this->patch("/setup/registers/{$registerId}", $register)->assertRedirect('/setup');

        $this->withoutVite()->get('/setup')
            ->assertOk()
            ->assertSee('href="'.route('catalogue.index').'"', false)
            ->assertSee('Counter one')
            ->assertSee('Thank you');
    }

    public function test_admin_can_save_business_settings(): void
    {
        $admin = User::factory()->create();
        $this->assignRole($admin, RoleCode::Administrator);
        $this->actingAs($admin);

        $this->patchJson('/setup/settings', ['timezone' => 'invalid'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['business_name', 'timezone']);

        $this->patch('/setup/settings', [
            'business_name' => 'Example Shop',
            'reporting_year_start' => '2026-01-01',
            'currency' => 'lkr',
            'timezone' => 'Asia/Colombo',
            'date_format' => 'Y-m-d',
            'quantity_precision' => 2,
            'inventory_start_date' => '2026-11-28',
            'payment_terms_days' => 30,
            'tax_basis' => 'inclusive',
            'max_discount_percent' => '10.25',
            'rounding_increment_minor' => 1,
            'return_window_days' => 14,
            'approval_threshold_minor' => 10000,
        ])->assertRedirect('/setup');

        $this->assertDatabaseHas('business_settings', [
            'id' => 1,
            'business_name' => 'Example Shop',
            'currency' => 'LKR',
            'max_discount_percent' => '10.25',
        ]);
    }

    public function test_only_admin_can_delegate_store_manager_access(): void
    {
        $admin = User::factory()->create();
        $manager = User::factory()->create();
        $other = User::factory()->create();
        $this->assignRole($admin, RoleCode::Administrator);
        $grant = ['user_id' => $manager->id, 'role' => 'store_manager', 'enabled' => 1];

        $this->actingAs($manager)->get('/setup')->assertForbidden();
        $this->actingAs($admin)->post('/setup/cashier-role', $grant)->assertStatus(303);
        $this->assertDatabaseHas('setup_audit_events', [
            'actor_id' => $admin->id, 'action' => 'granted', 'subject_type' => 'staff_role', 'subject_id' => $manager->id,
        ]);

        $this->actingAs($manager)->withoutVite()->get('/setup')->assertOk();
        $this->post('/setup/locations', ['name' => 'New branch', 'code' => 'BRANCH', 'active' => true])
            ->assertRedirect('/setup');
        $this->post('/setup/cashier-role', array_replace($grant, ['user_id' => $other->id]))->assertForbidden();

        $this->actingAs($admin)
            ->post('/setup/cashier-role', array_replace($grant, ['enabled' => 0]))->assertStatus(303);
        $this->actingAs($manager)->get('/setup')->assertForbidden();
    }

    public function test_register_assignments_require_location_access_and_are_removed_with_it(): void
    {
        $admin = User::factory()->create();
        $staff = User::factory()->create();
        $this->assignRole($admin, RoleCode::Administrator);
        $registerId = $this->createRegister('ONE');
        $locationId = DB::table('registers')->where('id', $registerId)->value('location_id');
        $register = ['user_id' => $staff->id, 'register_id' => $registerId];
        $location = ['user_id' => $staff->id, 'location_id' => $locationId];

        $this->actingAs($staff)->postJson('/setup/staff-assignments', $location)->assertForbidden();
        $this->actingAs($admin)->postJson('/setup/staff-assignments', $register)->assertConflict();
        $this->postJson('/setup/staff-assignments', $register + $location)
            ->assertUnprocessable()->assertJsonValidationErrors('location_id');
        $this->post('/setup/staff-assignments', $location)->assertStatus(303);
        $this->post('/setup/staff-assignments', $register)->assertStatus(303);
        $this->post('/setup/staff-assignments', $register)->assertStatus(303);
        $this->assertDatabaseCount('register_staff', 1);
        $this->assertDatabaseCount('staff_assignment_events', 2);
        $this->withoutVite()->get('/setup')->assertOk()->assertSee($staff->email);

        $newLocation = DB::table('locations')->insertGetId(['code' => 'TWO', 'name' => 'Second']);
        $this->patchJson("/setup/registers/{$registerId}", [
            'location_id' => $newLocation,
            'code' => 'ONE',
            'name' => 'Counter',
            'active' => true,
        ])->assertConflict();

        $this->delete('/setup/staff-assignments', $location)->assertStatus(303);
        $this->assertDatabaseCount('register_staff', 0);
        $this->assertDatabaseHas('staff_assignment_events', $location + [
            'actor_id' => $admin->id,
            'action' => 'removed',
        ]);
    }

    public function test_numbers_are_unique_across_registers_and_advance_per_series(): void
    {
        $first = $this->createRegister('ONE');
        $second = $this->createRegister('TWO');
        $allocate = app(AllocateDocumentNumber::class);

        $numbers = DB::transaction(fn () => [
            $allocate($first, 'SAL'),
            $allocate($second, 'SAL'),
            $allocate($first, 'SAL'),
        ]);

        $this->assertSame([
            sprintf('SAL-R%d-000001', $first),
            sprintf('SAL-R%d-000001', $second),
            sprintf('SAL-R%d-000002', $first),
        ], $numbers);
    }

    public function test_payment_method_readiness_uses_active_tenders(): void
    {
        $admin = User::factory()->create();
        $this->assignRole($admin, RoleCode::Administrator);
        $tender = ['code' => 'cash', 'name' => 'Cash at counter', 'type' => 'cash', 'active' => true];

        $this->actingAs(User::factory()->create())->post('/setup/tenders', $tender)->assertForbidden();
        $this->actingAs($admin)->post('/setup/tenders', $tender)->assertRedirect('/setup#tenders');
        $this->postJson('/setup/tenders', $tender)->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->withoutVite()->get('/setup')->assertOk()->assertSee('Payment methods — Configured');

        $id = DB::table('tenders')->where('code', 'CASH')->value('id');
        $tender['active'] = false;
        $this->patch("/setup/tenders/{$id}", $tender)->assertRedirect('/setup#tenders');
        $this->get('/setup')->assertSee('Payment methods — Pending');
    }

    public function test_receipt_confirmation_records_verifier_and_expires_after_receipt_changes(): void
    {
        $admin = User::factory()->create();
        $this->assignRole($admin, RoleCode::Administrator);
        $registerId = $this->createRegister('ONE');
        DB::table('business_settings')->where('id', 1)->update(['business_name' => 'Example Shop']);
        $register = DB::table('registers')->find($registerId);
        $hash = ReceiptPrintConfiguration::hash(
            DB::table('business_settings')->find(1),
            DB::table('locations')->find($register->location_id),
            $register,
        );
        $url = "/setup/registers/{$registerId}/test-receipt";

        $this->actingAs($admin)->withoutVite()->get($url)
            ->assertOk()->assertSee('TEST RECEIPT')->assertSee('Example Shop')->assertSee($hash);
        $this->postJson($url, ['configuration_hash' => $hash])
            ->assertUnprocessable()->assertJsonValidationErrors('printed');
        $confirmation = ['configuration_hash' => $hash, 'printed' => '1'];
        $this->post($url, $confirmation)->assertStatus(303)->assertRedirect('/setup#setup-readiness');
        $this->assertDatabaseHas('receipt_print_checks', ['register_id' => $registerId, 'verified_by' => $admin->id]);
        $this->get('/setup')->assertSee('Receipt printing — Verified');

        DB::table('registers')->where('id', $registerId)->update(['receipt_footer' => 'Changed footer']);
        $this->postJson($url, $confirmation)->assertConflict();
        $this->get('/setup')->assertSee('Receipt printing — Pending');
    }

    public function test_numbering_rejects_registers_at_inactive_locations(): void
    {
        $register = $this->createRegister('ONE');
        DB::table('locations')->update(['active' => false]);

        $this->expectException(BusinessRuleException::class);

        DB::transaction(fn () => app(AllocateDocumentNumber::class)($register, 'SAL'));
    }

    private function createRegister(string $code): int
    {
        $location = DB::table('locations')->insertGetId([
            'code' => 'LOC'.$code,
            'name' => 'Location '.$code,
        ]);

        return DB::table('registers')->insertGetId([
            'location_id' => $location,
            'code' => $code,
            'name' => 'Register '.$code,
        ]);
    }

    private function assignRole(User $user, RoleCode $role): void
    {
        DB::table('role_assignments')->insert([
            'user_id' => $user->id,
            'role_id' => DB::table('roles')->where('code', $role->value)->value('id'),
            'assigned_by' => null,
            'assigned_at' => now(),
        ]);
    }
}
