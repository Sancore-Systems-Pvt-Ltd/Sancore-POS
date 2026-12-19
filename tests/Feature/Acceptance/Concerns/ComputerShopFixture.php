<?php

namespace Tests\Feature\Acceptance\Concerns;

use App\Domain\Identity\Enums\RoleCode;
use App\Domain\Purchasing\Actions\GoodsReceiptWriter;
use App\Domain\Purchasing\Actions\ReceiptPoster;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A small computer shop used by the RS acceptance scenarios (AT-09 to AT-16).
 *
 * Amounts are integer minor units: LKR 1,500.00 is 150000.
 */
trait ComputerShopFixture
{
    protected function shop(): array
    {
        DB::table('business_settings')->where('id', 1)->update([
            'business_name' => 'SanCore Computers', 'currency' => 'LKR', 'inventory_start_date' => '2026-01-01',
            'return_window_days' => 30, 'approval_threshold_minor' => 10000000, 'cash_variance_threshold_minor' => 2000,
            'rounding_increment_minor' => 1, 'max_discount_percent' => 20,
        ]);
        $users = [];
        foreach ([
            'cashier' => RoleCode::Cashier, 'cashier2' => RoleCode::Cashier, 'manager' => RoleCode::StoreManager,
            'manager2' => RoleCode::StoreManager, 'inventory' => RoleCode::InventoryOfficer,
            'accounts' => RoleCode::AccountsOfficer, 'auditor' => RoleCode::Auditor,
        ] as $key => $role) {
            $users[$key] = $this->shopUser($role);
        }
        $location = DB::table('locations')->insertGetId(['code' => 'CMB', 'name' => 'Colombo showroom', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $register = DB::table('registers')->insertGetId(['location_id' => $location, 'code' => 'R1', 'name' => 'Front counter 1', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $register2 = DB::table('registers')->insertGetId(['location_id' => $location, 'code' => 'R2', 'name' => 'Front counter 2', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([[$users['cashier'], $register], [$users['cashier2'], $register2]] as [$user, $registerId]) {
            DB::table('location_staff')->insert(['location_id' => $location, 'user_id' => $user->id]);
            DB::table('register_staff')->insert(['register_id' => $registerId, 'location_id' => $location, 'user_id' => $user->id]);
        }
        foreach (['manager', 'manager2', 'inventory', 'accounts'] as $key) {
            DB::table('location_staff')->insert(['location_id' => $location, 'user_id' => $users[$key]->id]);
        }

        $business = $this->shopCustomer('Lanka Traders (Pvt) Ltd', 'business', 'C-LT-001', 100000000);
        $individual = $this->shopCustomer('Nimal Perera', 'individual', 'C-NP-002', null);
        $address = DB::table('party_addresses')->insertGetId([
            'party_id' => DB::table('customers')->where('id', $business)->value('party_id'), 'type' => 'shipping',
            'label' => 'Warehouse', 'line_1' => '42 Galle Road', 'city' => 'Colombo 03', 'country_code' => 'LK',
            'primary' => true, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $mouse = $this->shopItem($location, 'MSE-WL', 'Wireless mouse', 150000, 100000, 'quantity', 20, $users['manager']);
        $keyboard = $this->shopItem($location, 'KBD-USB', 'USB keyboard', 450000, 300000, 'quantity', 10, $users['manager']);
        $laptop = $this->shopItem($location, 'LAP-14', 'Business laptop 14"', 25000000, 20000000, 'serialized', 0, $users['manager']);
        $supplier = DB::table('suppliers')->insertGetId(['code' => 'SUP-TECH', 'name' => 'Tech Distributors', 'payment_terms_days' => 30, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $receipt = app(GoodsReceiptWriter::class)->create($users['inventory'], [
            'supplier_id' => $supplier, 'destination_location_id' => $location, 'receipt_date' => '2026-01-02',
            'standalone_reason' => 'Opening laptop delivery', 'lines' => [[
                'item_variant_id' => $laptop, 'sellable_quantity' => '3', 'unit_cost_minor' => 20000000,
                'serials' => [['serial' => 'LAP-SN-001'], ['serial' => 'LAP-SN-002'], ['serial' => 'LAP-SN-003']],
            ]],
        ]);
        app(ReceiptPoster::class)->post($users['inventory'], $receipt, (string) Str::uuid());

        $tender = fn (string $code, string $name, string $type, string $account, bool $reference): int => DB::table('tenders')->insertGetId([
            'code' => $code, 'name' => $name, 'type' => $type, 'active' => true, 'register_enabled' => true,
            'payment_account_id' => DB::table('payment_accounts')->where('code', $account)->value('id'),
            'reference_required' => $reference, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $users + [
            'location' => $location, 'register' => $register, 'register2' => $register2,
            'business' => $business, 'individual' => $individual, 'address' => $address,
            'mouse' => $mouse, 'keyboard' => $keyboard, 'laptop' => $laptop, 'supplier' => $supplier, 'receipt' => $receipt,
            'serials' => DB::table('stock_serial_holdings')->where('item_variant_id', $laptop)->orderBy('id')->pluck('id', 'serial')->all(),
            'cash' => $tender('CASH', 'Cash', 'cash', 'CASH', false),
            'card' => $tender('CARD', 'Card (manual terminal)', 'card', 'CARD', true),
            'bank' => $tender('BANK', 'Bank transfer', 'bank', 'BANK', true),
        ];
    }

    protected function openSession(User $cashier, int $register, int $openingMinor = 500000): int
    {
        return (int) $this->actingAs($cashier)->postJson('/sessions', [
            'register_id' => $register, 'opening_cash_minor' => $openingMinor,
        ])->assertCreated()->json('data.cash_session_id');
    }

    protected function approve(User $requester, User $approver, string $permission, ?int $register, ?int $amountMinor): int
    {
        $this->actingAs($requester)->post('/approvals', array_filter([
            'permission' => $permission, 'register_id' => $register, 'amount_minor' => $amountMinor,
            'reason' => 'Acceptance scenario exception',
        ], fn ($value) => $value !== null))->assertRedirect();
        $approval = (int) DB::table('approvals')->where('requester_id', $requester->id)->max('id');
        $this->actingAs($approver)->patch("/approvals/{$approval}", ['decision' => 'approved'])->assertRedirect();

        return $approval;
    }

    protected function cashSale(array $f, int $session, int $variant, string $quantity, int $amount, array $extra = []): array
    {
        return $this->actingAs($f['cashier'])->postJson('/pos/complete', array_replace([
            'request_key' => (string) Str::uuid(), 'register_id' => $f['register'], 'cash_session_id' => $session,
            'lines' => [['item_variant_id' => $variant, 'quantity' => $quantity]],
            'tenders' => [['tender_id' => $f['cash'], 'amount_minor' => $amount, 'tendered_minor' => $amount]],
        ], $extra))->assertOk()->json('data');
    }

    private function shopUser(RoleCode $role): User
    {
        $user = User::factory()->create();
        DB::table('role_assignments')->insert([
            'user_id' => $user->id, 'role_id' => DB::table('roles')->where('code', $role->value)->value('id'),
            'assigned_by' => null, 'assigned_at' => now(),
        ]);

        return $user;
    }

    private function shopCustomer(string $name, string $type, string $account, ?int $creditLimit): int
    {
        $party = DB::table('parties')->insertGetId([
            'type' => $type, 'display_name' => $name, 'normalized_name' => mb_strtolower($name),
            'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $customer = DB::table('customers')->insertGetId([
            'party_id' => $party, 'account_number' => $account, 'terms_days' => 30, 'active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($creditLimit !== null) {
            DB::table('customer_credit_policies')->insert([
                'customer_id' => $customer, 'eligible' => true, 'credit_limit_minor' => $creditLimit, 'due_period_days' => 30,
                'on_hold' => false, 'effective_from' => '2026-01-01', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $customer;
    }

    private function shopItem(int $location, string $sku, string $name, int $price, int $cost, string $tracking, int $openingQuantity, User $poster): int
    {
        $item = DB::table('items')->insertGetId([
            'type' => 'goods', 'name' => $name, 'category_id' => DB::table('categories')->value('id'),
            'unit_id' => DB::table('units')->value('id'), 'default_sales_price_minor' => $price,
            'default_purchase_price_minor' => $cost, 'default_tax_code' => 'NO_TAX', 'default_tracking_mode' => $tracking,
            'default_reorder_level' => 5, 'returnable' => true, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $variant = DB::table('item_variants')->insertGetId([
            'item_id' => $item, 'sku' => $sku, 'combination_key' => hash('sha256', $sku), 'sales_price_minor' => $price,
            'purchase_price_minor' => $cost, 'tax_code' => 'NO_TAX', 'tracking_mode' => $tracking, 'reorder_level' => 5,
            'returnable' => true, 'is_default' => true, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('price_entries')->insert([
            'price_list_id' => DB::table('pricing_settings')->where('id', 1)->value('default_price_list_id'),
            'item_variant_id' => $variant, 'unit_price_minor' => $price, 'tax_basis' => 'exclusive',
            'effective_from' => '2026-01-01', 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($openingQuantity > 0) {
            $opening = DB::table('opening_stock')->insertGetId([
                'location_id' => $location, 'item_variant_id' => $variant, 'sku' => $sku, 'name' => $name,
                'quantity' => $openingQuantity, 'available_quantity' => $openingQuantity, 'unit_cost_minor' => $cost,
                'selling_price_minor' => $price, 'inventory_start_date' => '2026-01-01', 'currency' => 'LKR',
                'valuation_method' => 'fifo', 'posted_by' => $poster->id, 'posted_at' => now(),
            ]);
            DB::table('inventory_opening_cost_layers')->insert([
                'opening_stock_id' => $opening, 'location_id' => $location, 'item_variant_id' => $variant,
                'received_quantity' => $openingQuantity.'.000000', 'remaining_quantity' => $openingQuantity.'.000000',
                'unit_cost_minor' => $cost, 'effective_date' => '2026-01-01', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $variant;
    }
}
