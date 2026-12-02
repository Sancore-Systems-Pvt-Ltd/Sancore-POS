<?php

namespace Tests\Feature;

use App\Domain\Identity\Enums\RoleCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class SetupPostingTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_assigned_cashier_can_post_and_reconcile_a_sample_sale_once(): void
    {
        $admin = User::factory()->create();
        $cashier = User::factory()->create();
        DB::table('role_assignments')->insert([
            'user_id' => $admin->id,
            'role_id' => DB::table('roles')->where('code', RoleCode::Administrator->value)->value('id'),
            'assigned_by' => null,
            'assigned_at' => now(),
        ]);
        $location = DB::table('locations')->insertGetId(['code' => 'MAIN', 'name' => 'Main']);
        $register = DB::table('registers')->insertGetId([
            'location_id' => $location, 'code' => 'FRONT', 'name' => 'Front counter',
        ]);
        $otherRegister = DB::table('registers')->insertGetId([
            'location_id' => $location, 'code' => 'BACK', 'name' => 'Back counter',
        ]);
        $tender = DB::table('tenders')->insertGetId([
            'code' => 'CASH', 'name' => 'Cash', 'type' => 'cash', 'active' => true,
        ]);
        $settings = [
            'business_name' => 'Example Shop', 'reporting_year_start' => '2026-01-01',
            'currency' => 'LKR', 'timezone' => 'Asia/Colombo', 'date_format' => 'Y-m-d',
            'quantity_precision' => 0, 'inventory_start_date' => '2026-11-28',
            'payment_terms_days' => 0, 'tax_basis' => 'inclusive', 'max_discount_percent' => 5,
            'rounding_increment_minor' => 1, 'return_window_days' => 7, 'approval_threshold_minor' => 10000,
        ];
        $this->actingAs($admin)->patch('/setup/settings', $settings)->assertRedirect('/setup');
        $registerSettings = [
            'location_id' => $location, 'code' => 'FRONT', 'name' => 'Front counter', 'active' => true,
            'number_prefix' => 'main', 'first_document_number' => 100,
        ];
        $this->patch("/setup/registers/{$register}", $registerSettings)->assertRedirect('/setup');
        $this->post('/setup/opening-stock', [
            'location_id' => $location, 'sku' => 'TEST-001', 'name' => 'Sample item',
            'quantity' => 10, 'unit_cost_minor' => 1000,
        ])->assertRedirect('/sample-sales');
        $stock = DB::table('opening_stock')->where('sku', 'TEST-001')->value('id');
        $this->patch("/setup/opening-stock/{$stock}/price", ['selling_price_minor' => 2500])->assertStatus(303);
        $this->patchJson('/setup/settings', array_replace($settings, ['currency' => 'USD']))->assertConflict();
        $this->patchJson('/setup/settings', array_replace($settings, ['inventory_start_date' => '2026-11-29']))->assertConflict();
        $this->patch('/setup/settings', $settings + ['document_footer' => 'Thank you'])->assertRedirect('/setup');

        $this->post('/setup/cashier-role', ['user_id' => $cashier->id, 'enabled' => 1])->assertStatus(303);
        $this->post('/setup/staff-assignments', ['user_id' => $cashier->id, 'location_id' => $location])->assertStatus(303);
        $this->post('/setup/staff-assignments', ['user_id' => $cashier->id, 'register_id' => $register])->assertStatus(303);
        $this->post('/logout')->assertRedirect('/login');
        $this->post('/login', ['email' => $cashier->email, 'password' => 'password'])->assertRedirect('/sample-sales');
        $this->get('/setup')->assertForbidden();
        $this->withoutVite()->get('/sample-sales')->assertOk()->assertSee('Front counter')->assertDontSee('Back counter')
            ->assertSee('data-unit-price="2500"', false);

        $sale = [
            'request_id' => (string) Str::uuid(), 'register_id' => $register, 'opening_stock_id' => $stock,
            'tender_id' => $tender, 'quantity' => 2,
        ];
        $this->postJson('/sample-sales', array_replace($sale, ['register_id' => $otherRegister]))->assertForbidden();
        $this->postJson('/sample-sales', $sale + ['override_price' => true, 'unit_price_minor' => 3000])
            ->assertForbidden();
        $this->postJson('/sample-sales', array_replace($sale, ['amount_minor' => 100]))->assertConflict();
        $this->assertDatabaseCount('setup_sales', 0);
        $this->assertDatabaseCount('document_sequences', 0);
        $this->assertDatabaseHas('opening_stock', ['id' => $stock, 'available_quantity' => 10]);

        $receipt = $this->post('/sample-sales', $sale)->assertStatus(303)->headers->get('Location');
        $this->post('/sample-sales', $sale)->assertRedirect($receipt);
        $this->postJson('/sample-sales', array_replace($sale, ['quantity' => 1]))->assertConflict();
        $this->get($receipt)->assertOk()->assertSee('5000')->assertSee('Verified');
        $this->get($receipt)->assertOk()->assertSee('Subtotal')->assertSee('Payable');
        $this->assertDatabaseCount('setup_sales', 1);
        $this->assertDatabaseCount('pricing_calculations', 1);
        $this->assertDatabaseHas('pricing_calculation_lines', [
            'sku' => 'TEST-001', 'unit_price_minor' => 2500, 'total_minor' => 5000,
        ]);
        $this->assertDatabaseHas('setup_sales', [
            'request_id' => $sale['request_id'],
            'document_number' => "MAIN-SMP-R{$register}-000100",
        ]);
        $this->assertDatabaseCount('setup_sale_payments', 1);
        $this->assertDatabaseHas('setup_sale_payments', ['amount_minor' => 5000]);
        $this->assertDatabaseCount('setup_sale_stock_movements', 1);
        $this->assertDatabaseHas('opening_stock', ['id' => $stock, 'available_quantity' => 8]);

        $this->actingAs($admin)->get('/setup')
            ->assertSee('Opening stock — Posted')
            ->assertSee('Cashier role assigned at an active register — Configured')
            ->assertSee('Reconciled sample transaction — Verified');
        $this->patchJson("/setup/registers/{$register}", array_replace($registerSettings, ['first_document_number' => 1]))
            ->assertConflict();
        $this->patch("/setup/registers/{$register}", array_replace($registerSettings, ['number_prefix' => 'NEW']))
            ->assertRedirect('/setup');
        $override = array_replace($sale, [
            'request_id' => (string) Str::uuid(),
            'override_price' => true,
            'unit_price_minor' => 3000,
            'amount_minor' => 7000,
        ]);
        $this->postJson('/sample-sales', array_replace($override, ['override_price' => false]))->assertConflict();
        $card = DB::table('tenders')->insertGetId([
            'code' => 'CARD', 'name' => 'Card', 'type' => 'card', 'active' => true,
        ]);
        $this->postJson('/sample-sales', array_replace($override, ['tender_id' => $card]))->assertConflict();
        $cashReceipt = $this->post('/sample-sales', $override)->assertStatus(303)->headers->get('Location');
        $this->post('/sample-sales', $override)->assertRedirect($cashReceipt);
        $this->postJson('/sample-sales', array_replace($override, ['amount_minor' => 8000]))->assertConflict();
        $this->get($cashReceipt)->assertOk()->assertSee('Change due')->assertSee('1000 minor units')->assertSee('Verified');
        $this->assertDatabaseHas('setup_sales', [
            'request_id' => $override['request_id'],
            'document_number' => "NEW-SMP-R{$register}-000101",
            'total_minor' => 6000,
        ]);
        $this->assertDatabaseHas('setup_audit_events', ['actor_id' => $admin->id, 'action' => 'posted', 'subject_type' => 'sample_sale']);
        $this->assertDatabaseHas('setup_sale_payments', ['amount_minor' => 6000, 'tendered_minor' => 7000]);
        $this->assertDatabaseHas('opening_stock', ['id' => $stock, 'selling_price_minor' => 2500]);
        $this->assertDatabaseHas('pricing_audit_events', ['action' => 'price_override_applied']);
        $discounted = array_replace($sale, [
            'request_id' => (string) Str::uuid(), 'quantity' => 1,
            'document_discount' => ['method' => 'amount', 'amount_minor' => 100],
            'amount_minor' => 2400,
        ]);
        $discountReceipt = $this->post('/sample-sales', $discounted)->assertStatus(303)->headers->get('Location');
        $this->get($discountReceipt)->assertOk()->assertSee('Document discount')->assertSee('2400');
        $this->assertDatabaseHas('pricing_calculations', [
            'document_discount_minor' => 100, 'payable_minor' => 2400,
        ]);
        $this->post('/setup/cashier-role', ['user_id' => $cashier->id, 'enabled' => 0])->assertStatus(303);
        $this->actingAs($cashier)->get('/sample-sales')->assertForbidden();
    }
}
