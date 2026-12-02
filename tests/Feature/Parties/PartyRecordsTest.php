<?php

namespace Tests\Feature\Parties;

use App\Domain\Identity\Enums\RoleCode;
use App\Domain\Parties\Services\AccountLedger;
use App\Domain\Parties\Services\CustomerCreditGuard;
use App\Domain\Parties\Services\PartyStatement;
use App\Models\User;
use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PartyRecordsTest extends TestCase
{
    use RefreshDatabase;

    public function test_duplicate_contacts_warn_and_are_never_automatically_merged(): void
    {
        $admin = $this->userWithRole(RoleCode::Administrator);
        $first = $this->actingAs($admin)->postJson('/parties', [
            'type' => 'individual', 'display_name' => 'Kamal Perera',
            'contacts' => [['type' => 'phone', 'value' => '+94 77 123 4567', 'primary' => true]],
            'addresses' => [['type' => 'billing', 'line_1' => '10 Main Street', 'city' => 'Colombo']],
        ])->assertCreated()->json('data.party_id');

        $this->postJson('/parties', [
            'type' => 'individual', 'display_name' => 'Another Name',
            'contacts' => [['type' => 'phone', 'value' => '+94771234567']],
        ])->assertConflict()->assertJsonPath('code', 'possible_duplicate_party');
        $this->assertDatabaseCount('parties', 1);

        $second = $this->postJson('/parties', [
            'type' => 'individual', 'display_name' => 'Another Name', 'acknowledge_duplicates' => true,
            'contacts' => [['type' => 'phone', 'value' => '+94771234567']],
        ])->assertCreated()->json('data.party_id');

        self::assertNotSame($first, $second);
        $this->assertDatabaseCount('parties', 2);
        $this->assertDatabaseHas('party_duplicate_warnings', [
            'party_id' => $second, 'candidate_party_id' => $first, 'status' => 'acknowledged',
        ]);
        $this->assertDatabaseHas('party_audit_events', ['action' => 'party_created', 'subject_id' => $second]);
        $this->withoutVite()->get('/parties')->assertOk()->assertSee('Kamal Perera')->assertSee('Another Name');
    }

    public function test_dual_role_party_keeps_receivables_and_payables_separate_as_of_a_date(): void
    {
        $admin = $this->userWithRole(RoleCode::Administrator);
        $party = $this->createParty($admin, 'Dual Role Trading');
        $customer = $this->postJson("/parties/{$party}/customers", [
            'account_number' => 'CUS-100', 'terms_days' => 30,
        ])->assertCreated()->json('data.customer_id');
        $supplier = $this->postJson("/parties/{$party}/suppliers", [
            'code' => 'SUP-100', 'payment_terms_days' => 14, 'tax_reference' => 'TIN-123',
        ])->assertCreated()->json('data.supplier_id');

        $ledger = app(AccountLedger::class);
        $invoice = $ledger->recordReceivable($admin, $customer, [
            'kind' => 'invoice', 'direction' => 'debit', 'document_number' => 'INV-1',
            'effective_date' => '2026-12-01', 'due_date' => '2026-12-31', 'currency' => 'LKR', 'amount_minor' => 1000,
        ]);
        $payment = $ledger->recordReceivable($admin, $customer, [
            'kind' => 'payment', 'direction' => 'credit', 'document_number' => 'PAY-1',
            'effective_date' => '2026-12-02', 'currency' => 'LKR', 'amount_minor' => 250,
        ]);
        $ledger->allocateReceivable($admin, $invoice, $payment, 250, '2026-12-02');
        $ledger->recordPayable($admin, $supplier, [
            'kind' => 'bill', 'direction' => 'credit', 'document_number' => 'BILL-1',
            'effective_date' => '2026-12-01', 'currency' => 'LKR', 'amount_minor' => 600,
        ]);

        $statements = app(PartyStatement::class);
        self::assertSame(750, $statements->receivable($customer, '2026-12-02')['balance_minor']);
        self::assertSame(600, $statements->payable($supplier, '2026-12-02')['balance_minor']);
        self::assertSame(1000, $statements->receivable($customer, '2026-12-01')['balance_minor']);
        $this->getJson("/parties/customers/{$customer}/statement?as_of=2026-12-02")
            ->assertOk()->assertJsonPath('data.balance_minor', 750);
        $this->getJson("/parties/suppliers/{$supplier}/statement?as_of=2026-12-02")
            ->assertOk()->assertJsonPath('data.balance_minor', 600);
    }

    public function test_credit_policy_limit_hold_permissions_and_deactivation_are_enforced(): void
    {
        $accounts = $this->userWithRole(RoleCode::AccountsOfficer);
        $party = $this->createParty($accounts, 'Credit Customer');
        $customer = $this->postJson("/parties/{$party}/customers", [
            'account_number' => 'CR-001', 'terms_days' => 30,
        ])->assertCreated()->json('data.customer_id');
        $this->postJson("/parties/customers/{$customer}/credit-policies", [
            'eligible' => true, 'credit_limit_minor' => 1000, 'due_period_days' => 30,
            'effective_from' => '2026-01-01',
        ])->assertCreated();

        $guard = app(CustomerCreditGuard::class);
        self::assertSame('2027-01-01', $guard->authorize($customer, 900, '2026-12-02')['due_date']);
        try {
            $guard->authorize($customer, 1001, '2026-12-02');
            self::fail('The credit limit should be enforced.');
        } catch (BusinessRuleException $exception) {
            self::assertSame('customer_credit_limit_exceeded', $exception->ruleCode);
        }

        DB::table('customer_credit_policies')->where('customer_id', $customer)->update(['on_hold' => true, 'hold_reason' => 'Overdue']);
        try {
            $guard->authorize($customer, 1, '2026-12-02');
            self::fail('A held account should reject new credit.');
        } catch (BusinessRuleException $exception) {
            self::assertSame('customer_credit_hold', $exception->ruleCode);
        }

        $cashier = $this->userWithRole(RoleCode::Cashier);
        $this->actingAs($cashier)->postJson("/parties/customers/{$customer}/credit-policies", [
            'eligible' => true, 'credit_limit_minor' => 2000, 'due_period_days' => 30,
            'effective_from' => '2027-01-01',
        ])->assertForbidden();

        $this->actingAs($accounts)->patchJson("/parties/{$party}/status", ['active' => false])->assertOk();
        $this->assertDatabaseHas('parties', ['id' => $party, 'active' => false]);
        $this->assertDatabaseHas('customers', ['id' => $customer, 'active' => false]);
        $this->assertDatabaseHas('customer_credit_policies', ['customer_id' => $customer]);
    }

    public function test_named_customer_price_and_credit_sale_post_to_receivables_without_payment(): void
    {
        $admin = $this->userWithRole(RoleCode::Administrator);
        [$register, $stock, $variant, $tender] = $this->saleFoundation();
        $party = $this->createParty($admin, 'Named Buyer');
        $customer = $this->postJson("/parties/{$party}/customers", [
            'account_number' => 'BUY-001', 'terms_days' => 30,
        ])->assertCreated()->json('data.customer_id');
        $this->postJson("/parties/customers/{$customer}/credit-policies", [
            'eligible' => true, 'credit_limit_minor' => 5000, 'due_period_days' => 30,
            'effective_from' => '2026-01-01',
        ])->assertCreated();

        $list = $this->postJson('/pricing/price-lists', [
            'code' => 'NAMED', 'name' => 'Named customer price', 'kind' => 'customer', 'priority' => 100,
            'currency' => 'LKR', 'effective_from' => '2026-01-01',
        ])->assertCreated()->json('data.id');
        $this->postJson('/pricing/entries', [
            'price_list_id' => $list, 'item_variant_id' => $variant, 'unit_price_minor' => 900,
            'tax_basis' => 'inclusive', 'effective_from' => '2026-01-01',
        ])->assertCreated();
        $this->postJson("/parties/customers/{$customer}/price-lists", [
            'price_list_id' => $list, 'effective_from' => '2026-01-01',
        ])->assertCreated();
        $this->postJson('/pricing/quote', [
            'customer_id' => $customer, 'lines' => [['item_variant_id' => $variant, 'quantity' => '1']],
        ])->assertOk()->assertJsonPath('data.payable_minor', 900);

        $sale = [
            'request_id' => (string) Str::uuid(), 'register_id' => $register, 'opening_stock_id' => $stock,
            'customer_id' => $customer, 'settlement_type' => 'credit', 'quantity' => 1,
        ];
        $receipt = $this->post('/sample-sales', $sale)->assertStatus(303)->headers->get('Location');
        $this->get($receipt)->assertOk()->assertSee('Customer credit')->assertSee('Posted to receivables');
        $this->assertDatabaseHas('setup_sales', ['customer_id' => $customer, 'settlement_type' => 'credit', 'total_minor' => 900]);
        $this->assertDatabaseCount('setup_sale_payments', 0);
        $this->assertDatabaseHas('customer_receivable_entries', [
            'customer_id' => $customer, 'kind' => 'invoice', 'direction' => 'debit', 'amount_minor' => 900,
        ]);

        DB::table('customer_credit_policies')->where('customer_id', $customer)->update(['on_hold' => true]);
        $this->postJson('/sample-sales', array_replace($sale, ['request_id' => (string) Str::uuid()]))
            ->assertConflict()->assertJsonPath('code', 'customer_credit_hold');

        $this->post('/sample-sales', [
            'request_id' => (string) Str::uuid(), 'register_id' => $register, 'opening_stock_id' => $stock,
            'settlement_type' => 'tender', 'tender_id' => $tender, 'quantity' => 1,
            'line_discount' => ['method' => ''], 'document_discount' => ['method' => ''],
        ])->assertStatus(303);
    }

    private function createParty(User $actor, string $name): int
    {
        return $this->actingAs($actor)->postJson('/parties', [
            'type' => 'business', 'display_name' => $name,
            'contacts' => [['type' => 'email', 'value' => Str::slug($name).'@example.test']],
        ])->assertCreated()->json('data.party_id');
    }

    private function userWithRole(RoleCode $role): User
    {
        $user = User::factory()->create();
        DB::table('role_assignments')->insert([
            'user_id' => $user->id, 'role_id' => DB::table('roles')->where('code', $role->value)->value('id'),
            'assigned_by' => null, 'assigned_at' => now(),
        ]);

        return $user;
    }

    /** @return array{int,int,int,int} */
    private function saleFoundation(): array
    {
        DB::table('business_settings')->where('id', 1)->update([
            'business_name' => 'Issue 5 Shop', 'currency' => 'LKR', 'inventory_start_date' => '2026-01-01',
            'tax_basis' => 'inclusive', 'max_discount_percent' => 100, 'rounding_increment_minor' => 1,
        ]);
        $location = DB::table('locations')->insertGetId(['code' => 'MAIN', 'name' => 'Main', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $register = DB::table('registers')->insertGetId(['location_id' => $location, 'code' => 'POS1', 'name' => 'POS 1', 'active' => true, 'first_document_number' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $tender = DB::table('tenders')->insertGetId(['code' => 'CASH', 'name' => 'Cash', 'type' => 'cash', 'active' => true]);
        $item = DB::table('items')->insertGetId([
            'type' => 'goods', 'name' => 'Issue 5 item', 'category_id' => DB::table('categories')->value('id'),
            'unit_id' => DB::table('units')->value('id'), 'default_sales_price_minor' => 1000,
            'default_tax_code' => 'NO_TAX', 'default_tracking_mode' => 'quantity', 'returnable' => true, 'active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $variant = DB::table('item_variants')->insertGetId([
            'item_id' => $item, 'sku' => 'ISSUE5', 'combination_key' => hash('sha256', 'default'),
            'sales_price_minor' => 1000, 'tax_code' => 'NO_TAX', 'tracking_mode' => 'quantity', 'returnable' => true,
            'is_default' => true, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('price_entries')->insert([
            'price_list_id' => DB::table('pricing_settings')->value('default_price_list_id'), 'item_variant_id' => $variant,
            'unit_price_minor' => 1000, 'tax_basis' => 'inclusive', 'tax_profile_id' => DB::table('tax_profiles')->where('code', 'NO_TAX')->value('id'),
            'effective_from' => '2026-01-01', 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $stock = DB::table('opening_stock')->insertGetId([
            'location_id' => $location, 'item_variant_id' => $variant, 'sku' => 'ISSUE5', 'name' => 'Issue 5 item',
            'quantity' => 10, 'available_quantity' => 10, 'unit_cost_minor' => 500, 'inventory_start_date' => '2026-01-01',
            'currency' => 'LKR', 'valuation_method' => 'fifo', 'posted_by' => DB::table('users')->value('id'), 'posted_at' => now(),
        ]);

        return [$register, $stock, $variant, $tender];
    }
}
