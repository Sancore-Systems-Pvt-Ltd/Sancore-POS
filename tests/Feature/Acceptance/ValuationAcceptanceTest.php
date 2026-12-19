<?php

namespace Tests\Feature\Acceptance;

use App\Domain\Costing\Services\InventoryValuation;
use App\Domain\Identity\Enums\PermissionCode;
use App\Domain\Inventory\Services\InventoryLedger;
use App\Domain\Payments\Services\CustomerFunds;
use App\Domain\Purchasing\Actions\GoodsReceiptWriter;
use App\Domain\Purchasing\Actions\ReceiptPoster;
use App\Shared\Exceptions\BusinessRuleException;
use App\Shared\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Acceptance\Concerns\ComputerShopFixture;
use Tests\TestCase;

/** AT-16 (FR-VAL-01 to FR-VAL-06): as-of FIFO valuation, layer drill-down, reconciliation, provisional costs and closed periods. */
final class ValuationAcceptanceTest extends TestCase
{
    use ComputerShopFixture;
    use RefreshDatabase;

    public function test_at16_as_of_valuation_by_location_and_item_with_layer_drill_down(): void
    {
        $f = $this->shop();
        $session = $this->openSession($f['cashier'], $f['register']);
        $sale = $this->cashSale($f, $session, $f['mouse'], '2', 300000);
        $today = now()->toDateString();
        $yesterday = now()->subDay()->toDateString();
        $valuation = app(InventoryValuation::class);

        // Mouse 20 x 1,000.00, keyboard 10 x 3,000.00, laptops 3 x 200,000.00; two mice dispatched today.
        $this->assertSame(65000000, $valuation->value([$f['location']], $yesterday));
        $this->assertSame(64800000, $valuation->value([$f['location']], $today));
        $this->assertSame(0, $valuation->value([$f['location']], '2025-12-31'));
        // The as-of rebuild agrees with the live remaining quantities on the layers.
        $live = DB::table('inventory_opening_cost_layers')->where('location_id', $f['location'])->get()
            ->sum(fn ($layer) => (int) round((float) $layer->remaining_quantity * $layer->unit_cost_minor))
            + DB::table('inventory_cost_layers')->where('location_id', $f['location'])->get()
                ->sum(fn ($layer) => (int) round((float) $layer->remaining_quantity * $layer->unit_cost_minor));
        $this->assertSame($live, $valuation->value([$f['location']], $today));

        $this->actingAs($f['manager'])->get('/valuation?as_of='.$yesterday)->assertOk()
            ->assertSee('Colombo showroom')->assertSee('MSE-WL')->assertSee(Money::format(65000000))->assertSee('Includes provisional cost');
        $this->get('/valuation?as_of='.$today.'&location_id='.$f['location'])->assertOk()->assertSee(Money::format(64800000))->assertSee(Money::format(1800000));

        $layer = (int) DB::table('inventory_opening_cost_layers')->where('item_variant_id', $f['mouse'])->value('id');
        $this->get("/valuation/items/{$f['mouse']}?location_id={$f['location']}&as_of={$today}")->assertOk()
            ->assertSeeInOrder(['Received', 'Issued', 'Adjusted out', 'Returned', 'Remaining'])->assertSee("Opening #{$layer}");
        $fulfillment = DB::table('sales_fulfillments')->where('sales_invoice_id', $sale['invoice_id'])->value('number');
        $this->get("/valuation/layers/opening/{$layer}")->assertOk()
            ->assertSee('Allocated to dispatches')->assertSee($fulfillment)->assertSee(Money::format(200000))->assertSee('Returned cost');

        // Scope: no valuation for cashiers; unassigned locations are refused.
        $this->actingAs($f['cashier'])->get('/valuation')->assertForbidden();
        $other = DB::table('locations')->insertGetId(['code' => 'KDY', 'name' => 'Kandy branch', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($f['manager'])->get("/valuation/items/{$f['mouse']}?location_id={$other}")->assertForbidden();
        $this->get('/valuation')->assertOk()->assertDontSee('Kandy branch');
    }

    public function test_at16_reconciliation_ties_opening_receipts_issues_adjustments_and_returns_to_closing(): void
    {
        $f = $this->shop();
        $session = $this->openSession($f['cashier'], $f['register']);
        $sale = $this->cashSale($f, $session, $f['keyboard'], '2', 900000);
        // Return one keyboard as sellable stock.
        $invoiceLine = (int) DB::table('sales_invoice_lines')->where('sales_invoice_id', $sale['invoice_id'])->value('id');
        $return = $this->actingAs($f['manager'])->postJson('/returns', [
            'sales_invoice_id' => $sale['invoice_id'], 'reason' => 'Unopened', 'lines' => [['sales_invoice_line_id' => $invoiceLine, 'quantity' => '1']],
        ])->assertCreated()->json('data.customer_return_id');
        $this->postJson("/returns/{$return}/approve")->assertOk();
        $returnLine = (int) DB::table('customer_return_lines')->where('customer_return_id', $return)->value('id');
        $this->actingAs($f['inventory'])->postJson("/returns/{$return}/receive", [
            'posting_key' => (string) Str::uuid(), 'lines' => [[
                'customer_return_line_id' => $returnLine, 'sellable_quantity' => '1', 'damaged_quantity' => '0', 'rejected_quantity' => '0',
            ]],
        ])->assertCreated();
        // Write off one mouse.
        $this->postJson('/inventory/condition-movements', [
            'posting_key' => (string) Str::uuid(), 'location_id' => $f['location'], 'item_variant_id' => $f['mouse'],
            'quantity' => '1', 'action' => 'write_off', 'from_condition' => 'sellable', 'reason' => 'Crushed in storage',
        ])->assertCreated();

        $result = app(InventoryValuation::class)->reconcile([$f['location']], '2026-01-01', now()->toDateString());
        $this->assertSame(0, $result['opening']);
        $this->assertSame(5000000, $result['opening_layers']);
        $this->assertSame(60000000, $result['receipts']);
        $this->assertSame(600000, $result['issues']);
        $this->assertSame(300000, $result['returns']);
        $this->assertSame(100000, $result['adjustments_out']);
        $this->assertSame(64600000, $result['closing']);
        $this->assertSame(0, $result['difference']);

        // A later period opens with the earlier closing value.
        $january = app(InventoryValuation::class)->reconcile([$f['location']], '2026-01-01', '2026-01-31');
        $this->assertSame(65000000, $january['closing']);
        $this->assertSame(0, $january['difference']);
        $rest = app(InventoryValuation::class)->reconcile([$f['location']], '2026-02-01', now()->toDateString());
        $this->assertSame(65000000, $rest['opening']);
        $this->assertSame(0, $rest['difference']);

        $this->actingAs($f['accounts'])->get('/valuation/reconciliation?from=2026-01-01&to='.now()->toDateString())->assertOk()
            ->assertSee('Reconciled')->assertSee(Money::format(64600000))->assertSee('Customer returns (at original cost)');
        $this->get('/valuation/reconciliation?from=2026-02-01&to=2026-01-01')->assertOk()->assertSee('start date must be on or before');
    }

    public function test_at16_provisional_cost_review_and_authorised_audited_finalisation(): void
    {
        $f = $this->shop();
        $receiptLine = (int) DB::table('goods_receipt_lines')->where('goods_receipt_id', $f['receipt'])->value('id');
        $layer = (int) DB::table('inventory_cost_layers')->where('goods_receipt_line_id', $receiptLine)->value('id');
        $this->assertTrue((bool) DB::table('inventory_cost_layers')->where('id', $layer)->value('provisional'));
        $session = $this->openSession($f['cashier'], $f['register']);
        $this->cashSale($f, $session, $f['laptop'], '1', 25000000, ['lines' => [[
            'item_variant_id' => $f['laptop'], 'quantity' => '1', 'serial_holding_ids' => [$f['serials']['LAP-SN-001']],
        ]]]);

        // Before a bill is posted the review shows no bill.
        $this->actingAs($f['manager'])->get('/valuation/provisional')->assertOk()->assertSee('No posted bill');
        $billLine = $this->postedBillLine($f, $receiptLine, 19500000);
        $this->get('/valuation/provisional')->assertOk()->assertSee('BILL-AT16')
            ->assertSee(Money::format(-500000))->assertSee(Money::format(-1000000));

        // Only valuation adjusters at the layer's location may finalise; the bill line must match the receipt line.
        $this->actingAs($f['inventory'])->postJson("/valuation/layers/{$layer}/adjust", [
            'final_unit_cost_minor' => 19500000, 'reason' => 'Bill', 'supplier_bill_line_id' => $billLine,
        ])->assertForbidden();
        $otherLine = $this->postedBillLine($f, null, 100, 'BILL-OTHER');
        $this->actingAs($f['manager'])->postJson("/valuation/layers/{$layer}/adjust", [
            'final_unit_cost_minor' => 19500000, 'reason' => 'Bill', 'supplier_bill_line_id' => $otherLine,
        ])->assertConflict()->assertJsonPath('code', 'invalid_provisional_bill_line');

        $this->post("/valuation/layers/{$layer}/adjust", [
            'final_unit_cost' => '195000.00', 'reason' => 'Matched to supplier bill BILL-AT16', 'supplier_bill_line_id' => $billLine,
        ])->assertRedirect(route('valuation.layers.show', ['type' => 'receipt', 'layer' => $layer]));
        $this->assertDatabaseHas('inventory_cost_layers', ['id' => $layer, 'unit_cost_minor' => 19500000, 'provisional' => false]);
        $this->assertDatabaseHas('valuation_adjustments', [
            'inventory_cost_layer_id' => $layer, 'supplier_bill_line_id' => $billLine, 'unit_cost_difference_minor' => -500000,
            'remaining_stock_effect_minor' => -1000000, 'consumed_cost_effect_minor' => -500000, 'approved_by' => $f['manager']->id,
        ]);
        $this->assertDatabaseHas('operations_audit_events', ['action' => 'provisional_cost_adjusted', 'subject_id' => $layer]);
        // Final layers cannot be adjusted again.
        $this->postJson("/valuation/layers/{$layer}/adjust", ['final_unit_cost_minor' => 1, 'reason' => 'again'])
            ->assertConflict()->assertJsonPath('code', 'invalid_cost_adjustment');

        $this->get("/valuation/layers/receipt/{$layer}")->assertOk()->assertSee('Cost finalisations')->assertSee('BILL-AT16');
        $this->get('/valuation/provisional')->assertOk()->assertSee('No provisional cost layers');
        // Yesterday's value still uses the provisional cost; today's uses the final cost for the two laptops left.
        $valuation = app(InventoryValuation::class);
        $this->assertSame(65000000, $valuation->value([$f['location']], now()->subDay()->toDateString()));
        $this->assertSame(5000000 + 39000000, $valuation->value([$f['location']], now()->toDateString()));
        $reconciliation = $valuation->reconcile([$f['location']], '2026-01-01', now()->toDateString());
        $this->assertSame(-1000000, $reconciliation['cost_adjustments']);
        $this->assertSame(0, $reconciliation['difference']);
    }

    public function test_at16_periods_are_managed_by_authorised_users_and_closed_periods_block_postings(): void
    {
        $f = $this->shop();
        $this->actingAs($f['manager'])->get('/valuation/periods')->assertForbidden();
        $this->postJson('/valuation/periods', ['starts_on' => '2026-01-01', 'ends_on' => '2026-01-31'])->assertForbidden();

        $january = $this->actingAs($f['accounts'])->postJson('/valuation/periods', [
            'name' => 'January 2026', 'starts_on' => '2026-01-01', 'ends_on' => '2026-01-31',
        ])->assertCreated()->json('data.reporting_period_id');
        $this->postJson('/valuation/periods', ['starts_on' => '2026-01-15', 'ends_on' => '2026-02-15'])
            ->assertConflict()->assertJsonPath('code', 'period_overlap');
        $this->postJson('/valuation/periods', ['starts_on' => '2026-02-10', 'ends_on' => '2026-02-01'])
            ->assertConflict()->assertJsonPath('code', 'invalid_period_dates');
        $current = $this->postJson('/valuation/periods', [
            'name' => 'Current', 'starts_on' => now()->startOfMonth()->toDateString(), 'ends_on' => now()->endOfMonth()->toDateString(),
        ])->assertCreated()->json('data.reporting_period_id');
        $february = $this->postJson('/valuation/periods', ['starts_on' => '2026-02-01', 'ends_on' => '2026-02-28'])
            ->assertCreated()->json('data.reporting_period_id');

        $this->postJson("/valuation/periods/{$current}/close", ['note' => 'Too early'])
            ->assertConflict()->assertJsonPath('code', 'period_not_ended');
        $this->postJson("/valuation/periods/{$february}/close", ['note' => 'Out of order'])
            ->assertConflict()->assertJsonPath('code', 'earlier_period_open');
        $this->postJson("/valuation/periods/{$january}/close", ['note' => ''])->assertUnprocessable();
        $this->postJson("/valuation/periods/{$january}/close", ['note' => 'Stock count and valuation reviewed'])
            ->assertOk()->assertJsonPath('data.reconciliation.closing', 65000000)->assertJsonPath('data.reconciliation.difference', 0);
        $this->assertDatabaseHas('reporting_periods', ['id' => $january, 'status' => 'closed', 'closed_by' => $f['accounts']->id]);
        $this->assertDatabaseHas('operations_audit_events', ['action' => 'reporting_period_closed', 'subject_id' => $january]);
        $this->postJson("/valuation/periods/{$january}/close", ['note' => 'again'])
            ->assertConflict()->assertJsonPath('code', 'period_already_closed');
        $this->get('/valuation/periods')->assertOk()->assertSee('January 2026')->assertSee('Stock count and valuation reviewed');

        // A receipt dated inside the closed period is refused; one dated in an open period posts.
        $writer = app(GoodsReceiptWriter::class);
        $backdated = $writer->create($f['inventory'], [
            'supplier_id' => $f['supplier'], 'destination_location_id' => $f['location'], 'receipt_date' => '2026-01-20',
            'standalone_reason' => 'Late paperwork', 'lines' => [['item_variant_id' => $f['mouse'], 'sellable_quantity' => '1', 'unit_cost_minor' => 100000]],
        ]);
        try {
            app(ReceiptPoster::class)->post($f['inventory'], $backdated, (string) Str::uuid());
            $this->fail('A receipt dated in a closed period was posted.');
        } catch (BusinessRuleException $exception) {
            $this->assertSame('closed_period_posting', $exception->ruleCode);
        }
        $this->assertDatabaseHas('goods_receipts', ['id' => $backdated, 'status' => 'draft']);
        $dated = $writer->create($f['inventory'], [
            'supplier_id' => $f['supplier'], 'destination_location_id' => $f['location'], 'receipt_date' => '2026-02-03',
            'standalone_reason' => 'Late paperwork', 'lines' => [['item_variant_id' => $f['mouse'], 'sellable_quantity' => '1', 'unit_cost_minor' => 100000]],
        ]);
        app(ReceiptPoster::class)->post($f['inventory'], $dated, (string) Str::uuid());
        $this->assertDatabaseHas('goods_receipts', ['id' => $dated, 'status' => 'posted']);

        // Closing today's period blocks the POS and stock movements dated today.
        DB::table('reporting_periods')->where('id', $current)->update(['status' => 'closed', 'closed_at' => now()]);
        $session = $this->openSession($f['cashier'], $f['register']);
        $this->actingAs($f['cashier'])->postJson('/pos/complete', [
            'request_key' => (string) Str::uuid(), 'register_id' => $f['register'], 'cash_session_id' => $session,
            'lines' => [['item_variant_id' => $f['mouse'], 'quantity' => '1']],
            'tenders' => [['tender_id' => $f['cash'], 'amount_minor' => 150000]],
        ])->assertConflict()->assertJsonPath('code', 'closed_period_posting');
        $this->actingAs($f['inventory'])->postJson('/inventory/condition-movements', [
            'posting_key' => (string) Str::uuid(), 'location_id' => $f['location'], 'item_variant_id' => $f['mouse'],
            'quantity' => '1', 'action' => 'quarantine', 'from_condition' => 'sellable', 'reason' => 'Inspection',
        ])->assertConflict()->assertJsonPath('code', 'closed_period_posting');
    }

    /** RS 13.3 numerical acceptance scenario, end to end. */
    public function test_rs_13_3_numerical_scenario(): void
    {
        $f = $this->shop();
        $item = $this->scenarioItem();
        $ledger = app(InventoryLedger::class);

        // 1. Order 20 at 1,000. Ordering adds no physical stock.
        $order = DB::table('purchase_orders')->insertGetId([
            'number' => 'PO-RS133', 'supplier_id' => $f['supplier'], 'destination_location_id' => $f['location'],
            'status' => 'issued', 'order_date' => now()->toDateString(), 'terms_days' => 30, 'currency' => 'LKR',
            'subtotal_minor' => 2000000, 'tax_minor' => 0, 'total_minor' => 2000000,
            'created_by' => $f['inventory']->id, 'issued_by' => $f['inventory']->id, 'issued_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $orderLine = DB::table('purchase_order_lines')->insertGetId([
            'purchase_order_id' => $order, 'item_variant_id' => $item, 'line_number' => 1,
            'ordered_quantity' => '20.000000', 'received_quantity' => '0.000000', 'cancelled_quantity' => '0.000000',
            'unit_rate_minor' => 100000, 'tax_rate_ppm' => 0, 'subtotal_minor' => 2000000, 'tax_minor' => 0,
            'total_minor' => 2000000, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertSame(0, $ledger->balance($f['location'], $item));

        // 2. Receive 12, then 8.
        $receiptLines = [];
        foreach (['12', '8'] as $quantity) {
            $receipt = app(GoodsReceiptWriter::class)->create($f['inventory'], [
                'purchase_order_id' => $order, 'receipt_date' => now()->toDateString(),
                'lines' => [['purchase_order_line_id' => $orderLine, 'sellable_quantity' => $quantity]],
            ]);
            app(ReceiptPoster::class)->post($f['inventory'], $receipt, (string) Str::uuid());
            $receiptLines[] = (int) DB::table('goods_receipt_lines')->where('goods_receipt_id', $receipt)->value('id');
        }
        $this->assertSame(20000000, $ledger->balance($f['location'], $item));

        // 3. Bill 20,000 and pay 12,000 by bank: supplier due 8,000, stock unchanged.
        $bill = $this->actingAs($f['accounts'])->postJson('/billing/bills', [
            'supplier_id' => $f['supplier'], 'supplier_invoice_number' => 'RS133-INV', 'bill_date' => now()->toDateString(),
            'due_date' => now()->addDays(30)->toDateString(), 'lines' => [
                ['line_type' => 'item', 'item_variant_id' => $item, 'description' => 'Scenario pieces', 'quantity' => '12', 'unit_rate_minor' => 100000, 'goods_receipt_line_id' => $receiptLines[0]],
                ['line_type' => 'item', 'item_variant_id' => $item, 'description' => 'Scenario pieces', 'quantity' => '8', 'unit_rate_minor' => 100000, 'goods_receipt_line_id' => $receiptLines[1]],
            ],
        ])->assertCreated()->json('data.supplier_bill_id');
        $this->postJson("/billing/bills/{$bill}/post")->assertOk();
        $this->postJson('/billing/payments', [
            'supplier_id' => $f['supplier'], 'payment_date' => now()->toDateString(), 'method' => 'bank_transfer',
            'account' => 'Main bank', 'reference' => 'RS133-PAY', 'amount_minor' => 1200000,
            'allocations' => [['supplier_bill_id' => $bill, 'amount_minor' => 1200000]],
        ])->assertCreated();
        $this->getJson("/parties/suppliers/{$f['supplier']}/statement?as_of=".now()->toDateString())
            ->assertOk()->assertJsonPath('data.balance_minor', 800000);
        $this->assertSame(20000000, $ledger->balance($f['location'], $item));

        // 4. Open with 5,000; sell 2 at 1,500 less 5%; tender 3,000 cash, change 150.
        $session = $this->openSession($f['cashier'], $f['register'], 500000);
        $cashSale = [
            'register_id' => $f['register'], 'cash_session_id' => $session,
            'lines' => [['item_variant_id' => $item, 'quantity' => '2']],
            'document_discount' => ['method' => 'percentage', 'percentage' => '5'],
            'discount_approval_id' => $this->approve($f['cashier'], $f['manager'], PermissionCode::DiscountsApply->value, $f['register'], 15000),
            'tenders' => [['tender_id' => $f['cash'], 'amount_minor' => 285000, 'tendered_minor' => 300000]],
        ];
        $this->actingAs($f['cashier'])->postJson('/pos/complete', $cashSale + ['request_key' => (string) Str::uuid()])
            ->assertOk()->assertJsonPath('data.change_minor', 15000);

        // 5. Sell 3 on credit for 4,500; later collect 2,000 cash against that invoice.
        $creditApproval = $this->approve($f['cashier'], $f['manager'], PermissionCode::CreditSalesPost->value, $f['register'], 450000);
        $credit = $this->actingAs($f['cashier'])->postJson('/pos/complete', [
            'request_key' => (string) Str::uuid(), 'register_id' => $f['register'], 'cash_session_id' => $session,
            'customer_id' => $f['business'], 'lines' => [['item_variant_id' => $item, 'quantity' => '3']], 'credit_minor' => 450000,
            'credit_approval_id' => $creditApproval,
        ])->assertOk()->assertJsonPath('data.outstanding_minor', 450000)->json('data');
        // The cashier takes the cash into the drawer; the accounts officer allocates it to the invoice.
        $collection = $this->actingAs($f['cashier'])->postJson('/payments', [
            'posting_key' => (string) Str::uuid(), 'customer_id' => $f['business'], 'tender_id' => $f['cash'],
            'location_id' => $f['location'], 'register_id' => $f['register'], 'cash_session_id' => $session,
            'amount_minor' => 200000, 'effective_date' => now()->toDateString(),
        ])->assertCreated()->json('data.customer_payment_id');
        $this->actingAs($f['accounts'])->postJson("/payments/{$collection}/allocate", [
            'invoice_id' => $credit['invoice_id'], 'amount_minor' => 200000,
        ])->assertCreated();

        // 6. One good unit returned by the credit customer; 1,500 credit applied to that invoice, no cash refund.
        $invoiceLine = (int) DB::table('sales_invoice_lines')->where('sales_invoice_id', $credit['invoice_id'])->value('id');
        $return = $this->actingAs($f['manager'])->postJson('/returns', [
            'sales_invoice_id' => $credit['invoice_id'], 'reason' => 'Good unit returned',
            'lines' => [['sales_invoice_line_id' => $invoiceLine, 'quantity' => '1']],
        ])->assertCreated()->json('data.customer_return_id');
        $this->postJson("/returns/{$return}/approve")->assertOk();
        $this->actingAs($f['inventory'])->postJson("/returns/{$return}/receive", [
            'posting_key' => (string) Str::uuid(), 'lines' => [[
                'customer_return_line_id' => (int) DB::table('customer_return_lines')->where('customer_return_id', $return)->value('id'),
                'sellable_quantity' => '1', 'damaged_quantity' => '0', 'rejected_quantity' => '0',
            ]],
        ])->assertCreated();

        // 7. One other unit is damaged: quarantine it, then post its authorised write-off at 1,000.
        $this->actingAs($f['inventory'])->postJson('/inventory/condition-movements', [
            'posting_key' => (string) Str::uuid(), 'location_id' => $f['location'], 'item_variant_id' => $item,
            'quantity' => '1', 'action' => 'quarantine', 'from_condition' => 'sellable', 'reason' => 'Cracked casing found',
        ])->assertCreated();
        // The 1,000 write-off is within the configured approval threshold, so the inventory officer's own authority covers it.
        $writeOff = $this->actingAs($f['inventory'])->postJson('/inventory/condition-movements', [
            'posting_key' => (string) Str::uuid(), 'location_id' => $f['location'], 'item_variant_id' => $item,
            'quantity' => '1', 'action' => 'write_off', 'from_condition' => 'quarantined', 'reason' => 'Damaged beyond repair',
        ])->assertCreated()->json('data.stock_condition_change_id');

        // 8. Cash out 500 for an authorised delivery float; count 9,300.
        $floatApproval = $this->approve($f['cashier'], $f['manager'], PermissionCode::CashMovementsManage->value, $f['register'], 50000);
        $this->actingAs($f['cashier'])->postJson("/sessions/{$session}/movements", [
            'direction' => 'out', 'category' => 'delivery_float', 'amount_minor' => 50000, 'reason' => 'Delivery float',
            'approval_id' => $floatApproval,
        ])->assertCreated();
        $this->actingAs($f['cashier'])->postJson("/sessions/{$session}/count", ['actual_cash_minor' => 930000, 'variance_reason' => 'Counted short'])
            ->assertOk()->assertJsonPath('data.expected_minor', 935000)->assertJsonPath('data.variance_minor', -5000);

        // Checks.
        $this->assertSame(15000000, $ledger->balance($f['location'], $item));
        $this->assertSame(0, $ledger->balance($f['location'], $item, 'quarantined'));
        $layers = app(InventoryValuation::class)->layers([$f['location']], now()->toDateString(), $item);
        $this->assertSame(1500000, $layers->sum('value_minor'));
        $this->assertSame(800000, (int) $this->getJson("/parties/suppliers/{$f['supplier']}/statement?as_of=".now()->toDateString())->json('data.balance_minor'));
        $this->assertSame(100000, app(CustomerFunds::class)->invoiceOutstanding((int) $credit['invoice_id']));
        $invoices = DB::table('sales_invoices as invoice')->join('sales_invoice_lines as line', 'line.sales_invoice_id', '=', 'invoice.id')
            ->where('line.item_variant_id', $item)->distinct()->pluck('invoice.id');
        $grossSales = (int) DB::table('sales_invoices')->whereIn('id', $invoices)->sum('total_minor');
        $credits = (int) DB::table('credit_notes')->whereIn('sales_invoice_id', $invoices)->sum('amount_minor');
        $this->assertSame(585000, $grossSales - $credits);
        $issued = (int) DB::table('inventory_cost_allocations as allocation')
            ->join('sales_fulfillment_lines as line', 'line.id', '=', 'allocation.sales_fulfillment_line_id')
            ->where('line.item_variant_id', $item)->sum('allocation.cost_minor');
        $returned = (int) DB::table('return_cost_restorations')->where('customer_return_line_id',
            DB::table('customer_return_lines')->where('customer_return_id', $return)->value('id'))->sum('cost_minor');
        $this->assertSame(400000, $issued - $returned);
        $this->assertSame(185000, $grossSales - $credits - ($issued - $returned));
        $this->assertSame(-100000, (int) DB::table('stock_condition_changes')->where('id', $writeOff)->value('value_minor'));
    }

    private function postedBillLine(array $f, ?int $receiptLine, int $unitRate, string $number = 'BILL-AT16'): int
    {
        $bill = DB::table('supplier_bills')->insertGetId([
            'number' => $number, 'supplier_id' => $f['supplier'], 'supplier_invoice_number' => $number, 'normalized_invoice_number' => strtolower($number),
            'bill_date' => now()->toDateString(), 'due_date' => now()->addDays(30)->toDateString(), 'status' => 'posted', 'currency' => 'LKR',
            'subtotal_minor' => $unitRate, 'total_minor' => $unitRate, 'created_by' => $f['accounts']->id, 'posted_by' => $f['accounts']->id,
            'posted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('supplier_bill_lines')->insertGetId([
            'supplier_bill_id' => $bill, 'line_number' => 1, 'line_type' => 'item', 'item_variant_id' => $f['laptop'],
            'description' => 'Business laptop', 'quantity' => '3.000000', 'unit_rate_minor' => $unitRate,
            'subtotal_minor' => $unitRate * 3, 'total_minor' => $unitRate * 3, 'goods_receipt_line_id' => $receiptLine,
            'match_status' => $receiptLine === null ? 'not_applicable' : 'matched', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function scenarioItem(): int
    {
        $item = DB::table('items')->insertGetId([
            'type' => 'goods', 'name' => 'Scenario pieces', 'category_id' => DB::table('categories')->value('id'),
            'unit_id' => DB::table('units')->value('id'), 'default_sales_price_minor' => 150000, 'default_purchase_price_minor' => 100000,
            'default_tax_code' => 'NO_TAX', 'default_tracking_mode' => 'quantity', 'default_reorder_level' => 0, 'returnable' => true,
            'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $variant = DB::table('item_variants')->insertGetId([
            'item_id' => $item, 'sku' => 'RS-133', 'combination_key' => hash('sha256', 'RS-133'), 'sales_price_minor' => 150000,
            'purchase_price_minor' => 100000, 'tax_code' => 'NO_TAX', 'tracking_mode' => 'quantity', 'reorder_level' => 0,
            'returnable' => true, 'is_default' => true, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('price_entries')->insert([
            'price_list_id' => DB::table('pricing_settings')->where('id', 1)->value('default_price_list_id'),
            'item_variant_id' => $variant, 'unit_price_minor' => 150000, 'tax_basis' => 'exclusive',
            'effective_from' => '2026-01-01', 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $variant;
    }
}
