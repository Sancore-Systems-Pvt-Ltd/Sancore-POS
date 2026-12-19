<?php

namespace Tests\Feature\Sales;

use App\Domain\Identity\Enums\RoleCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class SalesInventoryBaselineTest extends TestCase
{
    use RefreshDatabase;

    public function test_counter_sale_posts_invoice_fulfillment_cash_and_fifo_once(): void
    {
        $f = $this->foundation();
        $session = $this->actingAs($f['cashier'])->postJson('/sessions', [
            'register_id' => $f['register'], 'opening_cash_minor' => 5000,
        ])->assertCreated()->json('data.cash_session_id');
        $payload = [
            'request_key' => (string) Str::uuid(), 'register_id' => $f['register'], 'cash_session_id' => $session,
            'lines' => [['item_variant_id' => $f['variant'], 'quantity' => '2']],
            'tenders' => [['tender_id' => $f['cash_tender'], 'amount_minor' => 3000, 'tendered_minor' => 3000]],
        ];
        $first = $this->postJson('/pos/complete', $payload)->assertOk()->json('data');
        $second = $this->postJson('/pos/complete', $payload)->assertOk()->json('data');
        $this->assertSame($first['invoice_id'], $second['invoice_id']);
        $this->assertDatabaseCount('sales_invoices', 1);
        $this->assertDatabaseCount('sales_fulfillments', 1);
        $this->assertDatabaseHas('stock_movements', ['movement_kind' => 'dispatch', 'quantity' => '-2.000000']);
        $this->assertDatabaseHas('inventory_cost_allocations', ['quantity' => '2.000000', 'cost_minor' => 2000]);
        $this->assertDatabaseHas('cash_movements', ['cash_session_id' => $session, 'direction' => 'in', 'amount_minor' => 3000]);

        $this->postJson("/sessions/{$session}/count", ['actual_cash_minor' => 8000])->assertOk()->assertJsonPath('data.variance_minor', 0);
        $this->postJson("/sessions/{$session}/close")->assertOk();
        $this->actingAs($f['manager'])->postJson("/sessions/{$session}/reconcile", ['note' => 'Drawer handed to manager'])->assertOk();
        $this->assertDatabaseHas('cash_sessions', ['id' => $session, 'status' => 'reconciled']);
    }

    public function test_sales_order_reserves_invoices_dispatches_and_cancels_only_outstanding(): void
    {
        $f = $this->foundation();
        $order = $this->actingAs($f['manager'])->postJson('/sales/orders', [
            'location_id' => $f['location'], 'customer_id' => $f['customer'], 'order_date' => '2026-12-04',
            'lines' => [['item_variant_id' => $f['variant'], 'quantity' => '5']],
        ])->assertCreated()->json('data.sales_order_id');
        $this->postJson("/sales/orders/{$order}/confirm")->assertOk()->assertJsonPath('data.reservations.0.reserved', '5.000000');
        $orderLine = DB::table('sales_order_lines')->where('sales_order_id', $order)->value('id');
        $invoice = $this->postJson("/sales/orders/{$order}/invoice", [
            'posting_key' => (string) Str::uuid(), 'lines' => [['sales_order_line_id' => $orderLine, 'quantity' => '2']],
        ])->assertCreated()->json('data.sales_invoice_id');
        $invoiceLine = DB::table('sales_invoice_lines')->where('sales_invoice_id', $invoice)->value('id');
        $this->postJson('/sales/dispatches', [
            'posting_key' => (string) Str::uuid(), 'sales_order_id' => $order, 'sales_invoice_id' => $invoice,
            'dispatch_date' => '2026-12-04', 'lines' => [[
                'sales_order_line_id' => $orderLine, 'sales_invoice_line_id' => $invoiceLine, 'quantity' => '2',
            ]],
        ])->assertCreated();
        $this->postJson("/sales/orders/{$order}/cancel", ['reason' => 'Customer cancelled remainder'])->assertOk();
        $this->assertDatabaseHas('sales_order_lines', [
            'id' => $orderLine, 'dispatched_quantity' => '2.000000', 'cancelled_quantity' => '3.000000',
        ]);
        $this->assertDatabaseHas('stock_reservations', [
            'sales_order_line_id' => $orderLine, 'consumed_quantity' => '2.000000', 'released_quantity' => '3.000000',
        ]);
    }

    public function test_customer_payment_allocates_advance_and_reverses_without_stock(): void
    {
        $f = $this->foundation();
        [$invoice] = $this->invoiceAndDispatch($f, 2);
        $before = DB::table('stock_movements')->count();
        $payment = $this->actingAs($f['accounts'])->postJson('/payments', [
            'posting_key' => (string) Str::uuid(), 'customer_id' => $f['customer'], 'tender_id' => $f['bank_tender'],
            'location_id' => $f['location'], 'amount_minor' => 4000, 'external_reference' => 'BANK-001',
            'effective_date' => '2026-12-04', 'allocations' => [['invoice_id' => $invoice, 'amount_minor' => 3000]],
        ])->assertCreated()->json('data.customer_payment_id');
        $this->assertDatabaseHas('customer_payments', ['id' => $payment, 'amount_minor' => 4000, 'status' => 'recorded']);
        $this->assertDatabaseHas('customer_payment_allocations', ['customer_payment_id' => $payment, 'amount_minor' => 3000]);
        $this->postJson("/payments/{$payment}/reverse", ['reason' => 'Bank entry rejected'])->assertOk();
        $this->assertDatabaseHas('customer_payments', ['id' => $payment, 'status' => 'reversed']);
        $this->assertSame($before, DB::table('stock_movements')->count());
    }

    public function test_return_restores_stock_original_cost_and_credits_remaining_invoice(): void
    {
        $f = $this->foundation();
        [$invoice] = $this->invoiceAndDispatch($f, 2);
        $invoiceLine = DB::table('sales_invoice_lines')->where('sales_invoice_id', $invoice)->value('id');
        $return = $this->actingAs($f['manager'])->postJson('/returns', [
            'sales_invoice_id' => $invoice, 'reason' => 'Customer changed mind',
            'lines' => [['sales_invoice_line_id' => $invoiceLine, 'quantity' => '1']],
        ])->assertCreated()->json('data.customer_return_id');
        $this->postJson("/returns/{$return}/approve")->assertOk();
        $returnLine = DB::table('customer_return_lines')->where('customer_return_id', $return)->value('id');
        $credit = $this->actingAs($f['inventory'])->postJson("/returns/{$return}/receive", [
            'posting_key' => (string) Str::uuid(), 'lines' => [[
                'customer_return_line_id' => $returnLine, 'sellable_quantity' => '1',
                'damaged_quantity' => '0', 'rejected_quantity' => '0',
            ]],
        ])->assertCreated()->json('data.credit_note_id');
        $this->assertDatabaseHas('stock_movements', ['movement_kind' => 'sale_return', 'quantity' => '1.000000']);
        $this->assertDatabaseHas('return_cost_restorations', ['customer_return_line_id' => $returnLine, 'quantity' => '1.000000', 'cost_minor' => 1000]);
        $this->assertDatabaseHas('credit_notes', ['id' => $credit, 'amount_minor' => 1500]);
        $this->assertDatabaseHas('credit_note_uses', ['credit_note_id' => $credit, 'use_type' => 'invoice', 'amount_minor' => 1500]);

        // Margin and sales analysis net the return off the invoice line (batched per-line sums, NFR-03).
        $dates = http_build_query(['from' => '2026-12-01', 'to' => now()->toDateString()]);
        $this->actingAs($this->user(RoleCode::Administrator))->getJson("/reports/gross-profit?{$dates}")->assertOk()
            ->assertJsonCount(1, 'rows')
            ->assertJsonPath('rows.0.net_revenue_minor', 1500)
            ->assertJsonPath('rows.0.sold_cost_minor', 1000)
            ->assertJsonPath('rows.0.unfulfilled', false)
            ->assertJsonPath('rows.0.provisional_cost', false)
            ->assertJsonPath('gross_profit_minor', 500);
        $this->getJson("/reports/analysis/sales?{$dates}")->assertOk()
            ->assertJsonPath('rows.0.return_credit_minor', 1500)
            ->assertJsonPath('total_minor', 1500);
    }

    public function test_stock_count_posts_one_fifo_valued_adjustment(): void
    {
        $f = $this->foundation();
        $count = $this->actingAs($f['inventory'])->postJson('/inventory/counts', [
            'location_id' => $f['location'], 'item_variant_ids' => [$f['variant']],
        ])->assertCreated()->json('data.stock_count_id');
        $line = DB::table('stock_count_lines')->where('stock_count_id', $count)->where('condition', 'sellable')->value('id');
        $this->putJson("/inventory/counts/{$count}", ['lines' => [[
            'stock_count_line_id' => $line, 'counted_quantity' => '9', 'reason' => 'One damaged unit found',
        ]]])->assertOk();
        $this->actingAs($f['manager'])->postJson("/inventory/counts/{$count}/approve")->assertOk();
        $this->postJson("/inventory/counts/{$count}/post")->assertOk();
        $this->assertDatabaseHas('stock_adjustments', ['stock_count_line_id' => $line, 'quantity' => '-1.000000', 'value_minor' => -1000]);
        $this->assertDatabaseCount('inventory_adjustment_cost_allocations', 1);
        $this->actingAs($f['manager'])->postJson("/inventory/counts/{$count}/post")->assertConflict();
    }

    public function test_operational_pages_render_for_authorized_roles(): void
    {
        $f = $this->foundation();
        $this->withoutVite();

        $this->actingAs($f['cashier'])->get('/pos')->assertOk();
        $this->get('/sessions')->assertOk();

        $this->actingAs($f['manager'])->get('/sales')->assertOk();
        $this->get('/payments')->assertOk();
        $this->get('/returns')->assertOk();
        $this->get('/inventory')->assertOk();
        $this->get('/valuation')->assertOk();
    }

    private function invoiceAndDispatch(array $f, int $quantity): array
    {
        $order = $this->actingAs($f['manager'])->postJson('/sales/orders', [
            'location_id' => $f['location'], 'customer_id' => $f['customer'], 'order_date' => '2026-12-04',
            'lines' => [['item_variant_id' => $f['variant'], 'quantity' => (string) $quantity]],
        ])->json('data.sales_order_id');
        $this->postJson("/sales/orders/{$order}/confirm")->assertOk();
        $orderLine = DB::table('sales_order_lines')->where('sales_order_id', $order)->value('id');
        $invoice = $this->postJson("/sales/orders/{$order}/invoice", [
            'posting_key' => (string) Str::uuid(), 'lines' => [['sales_order_line_id' => $orderLine, 'quantity' => (string) $quantity]],
        ])->json('data.sales_invoice_id');
        $invoiceLine = DB::table('sales_invoice_lines')->where('sales_invoice_id', $invoice)->value('id');
        $this->postJson('/sales/dispatches', [
            'posting_key' => (string) Str::uuid(), 'sales_order_id' => $order, 'sales_invoice_id' => $invoice,
            'dispatch_date' => '2026-12-04', 'lines' => [[
                'sales_order_line_id' => $orderLine, 'sales_invoice_line_id' => $invoiceLine, 'quantity' => (string) $quantity,
            ]],
        ])->assertCreated();

        return [$invoice, $order];
    }

    private function foundation(): array
    {
        DB::table('business_settings')->where('id', 1)->update([
            'currency' => 'LKR', 'inventory_start_date' => '2026-01-01', 'return_window_days' => 30,
            'approval_threshold_minor' => 10000, 'rounding_increment_minor' => 1,
        ]);
        $cashier = $this->user(RoleCode::Cashier);
        $manager = $this->user(RoleCode::StoreManager);
        $inventory = $this->user(RoleCode::InventoryOfficer);
        $accounts = $this->user(RoleCode::AccountsOfficer);
        $location = DB::table('locations')->insertGetId(['code' => 'MAIN', 'name' => 'Main', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $register = DB::table('registers')->insertGetId(['location_id' => $location, 'code' => 'R1', 'name' => 'Register 1', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('location_staff')->insert(['location_id' => $location, 'user_id' => $cashier->id]);
        DB::table('register_staff')->insert(['register_id' => $register, 'location_id' => $location, 'user_id' => $cashier->id]);
        foreach ([$manager, $inventory, $accounts] as $staff) {
            // Location-scoped operations require each operator to be assigned to the location.
            DB::table('location_staff')->insert(['location_id' => $location, 'user_id' => $staff->id]);
        }
        $party = DB::table('parties')->insertGetId(['type' => 'individual', 'display_name' => 'Test Customer', 'normalized_name' => 'test customer', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $customer = DB::table('customers')->insertGetId(['party_id' => $party, 'account_number' => 'C-001', 'terms_days' => 30, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('customer_credit_policies')->insert(['customer_id' => $customer, 'eligible' => true, 'credit_limit_minor' => 100000, 'due_period_days' => 30, 'on_hold' => false, 'effective_from' => '2026-01-01', 'created_at' => now(), 'updated_at' => now()]);
        $item = DB::table('items')->insertGetId(['type' => 'goods', 'name' => 'FIFO Item', 'category_id' => DB::table('categories')->value('id'), 'unit_id' => DB::table('units')->value('id'), 'default_sales_price_minor' => 1500, 'default_purchase_price_minor' => 1000, 'default_tax_code' => 'NO_TAX', 'default_tracking_mode' => 'quantity', 'returnable' => true, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $variant = DB::table('item_variants')->insertGetId(['item_id' => $item, 'sku' => 'FIFO-1', 'combination_key' => hash('sha256', 'default'), 'sales_price_minor' => 1500, 'purchase_price_minor' => 1000, 'tax_code' => 'NO_TAX', 'tracking_mode' => 'quantity', 'returnable' => true, 'is_default' => true, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $priceList = DB::table('pricing_settings')->where('id', 1)->value('default_price_list_id');
        DB::table('price_entries')->insert(['price_list_id' => $priceList, 'item_variant_id' => $variant, 'unit_price_minor' => 1500, 'tax_basis' => 'exclusive', 'effective_from' => '2026-01-01', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $opening = DB::table('opening_stock')->insertGetId(['location_id' => $location, 'item_variant_id' => $variant, 'sku' => 'FIFO-1', 'name' => 'FIFO Item', 'quantity' => 10, 'available_quantity' => 10, 'unit_cost_minor' => 1000, 'selling_price_minor' => 1500, 'inventory_start_date' => '2026-01-01', 'currency' => 'LKR', 'valuation_method' => 'fifo', 'posted_by' => $manager->id, 'posted_at' => now()]);
        DB::table('inventory_opening_cost_layers')->insert(['opening_stock_id' => $opening, 'location_id' => $location, 'item_variant_id' => $variant, 'received_quantity' => '10.000000', 'remaining_quantity' => '10.000000', 'unit_cost_minor' => 1000, 'effective_date' => '2026-01-01', 'created_at' => now(), 'updated_at' => now()]);
        $cashTender = DB::table('tenders')->insertGetId(['code' => 'CASH', 'name' => 'Cash', 'type' => 'cash', 'payment_account_id' => DB::table('payment_accounts')->where('code', 'CASH')->value('id'), 'reference_required' => false, 'register_enabled' => true, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $bankTender = DB::table('tenders')->insertGetId(['code' => 'BANK', 'name' => 'Bank', 'type' => 'bank', 'payment_account_id' => DB::table('payment_accounts')->where('code', 'BANK')->value('id'), 'reference_required' => true, 'register_enabled' => true, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);

        return compact('cashier', 'manager', 'inventory', 'accounts', 'location', 'register', 'customer', 'variant') + [
            'cash_tender' => $cashTender,
            'bank_tender' => $bankTender,
        ];
    }

    private function user(RoleCode $role): User
    {
        $user = User::factory()->create();
        DB::table('role_assignments')->insert(['user_id' => $user->id, 'role_id' => DB::table('roles')->where('code', $role->value)->value('id'), 'assigned_by' => null, 'assigned_at' => now()]);

        return $user;
    }
}
