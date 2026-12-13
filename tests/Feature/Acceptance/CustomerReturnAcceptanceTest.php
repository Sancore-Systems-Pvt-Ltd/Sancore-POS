<?php

namespace Tests\Feature\Acceptance;

use App\Domain\Inventory\Services\InventoryLedger;
use App\Domain\Payments\Services\CustomerFunds;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Acceptance\Concerns\ComputerShopFixture;
use Tests\TestCase;

/** AT-13 (FR-RET-01 to FR-RET-10): eligibility, condition, credit, refund and exchange. */
final class CustomerReturnAcceptanceTest extends TestCase
{
    use ComputerShopFixture;
    use RefreshDatabase;

    public function test_requested_return_can_be_voided_but_a_credited_return_cannot(): void
    {
        $f = $this->shop();
        $session = $this->openSession($f['cashier'], $f['register']);
        $invoice = $this->cashSale($f, $session, $f['mouse'], '1', 150000, ['customer_id' => $f['business']])['invoice_id'];
        $line = (int) DB::table('sales_invoice_lines')->where('sales_invoice_id', $invoice)->value('id');
        $return = $this->actingAs($f['manager'])->postJson('/returns', [
            'sales_invoice_id' => $invoice, 'reason' => 'Customer request',
            'lines' => [['sales_invoice_line_id' => $line, 'quantity' => '1']],
        ])->assertCreated()->json('data.customer_return_id');
        $this->postJson("/returns/{$return}/void", ['reason' => 'Customer withdrew request'])->assertOk();
        $this->assertDatabaseHas('customer_returns', ['id' => $return, 'status' => 'cancelled']);
        $this->postJson("/returns/{$return}/void", ['reason' => 'Again'])
            ->assertConflict()->assertJsonPath('code', 'return_not_voidable');
    }

    public function test_at13_receives_good_and_damaged_units_at_original_value_and_caps_refunds(): void
    {
        $f = $this->shop();
        $session = $this->openSession($f['cashier'], $f['register']);
        $invoice = $this->cashSale($f, $session, $f['mouse'], '2', 300000, ['customer_id' => $f['business']])['invoice_id'];
        $invoiceLine = (int) DB::table('sales_invoice_lines')->where('sales_invoice_id', $invoice)->value('id');
        $return = $this->actingAs($f['manager'])->postJson('/returns', [
            'sales_invoice_id' => $invoice, 'reason' => 'One unopened and one damaged in transit',
            'lines' => [['sales_invoice_line_id' => $invoiceLine, 'quantity' => '2']],
        ])->assertCreated()->json('data.customer_return_id');
        $this->postJson('/returns', [
            'sales_invoice_id' => $invoice, 'reason' => 'Duplicate pending request',
            'lines' => [['sales_invoice_line_id' => $invoiceLine, 'quantity' => '1']],
        ])->assertConflict()->assertJsonPath('code', 'return_quantity_exceeded');
        $this->actingAs($f['cashier'])->postJson("/returns/{$return}/approve")->assertForbidden();
        $this->actingAs($f['manager'])->postJson("/returns/{$return}/approve")->assertOk();
        $returnLine = (int) DB::table('customer_return_lines')->where('customer_return_id', $return)->value('id');
        $credit = $this->actingAs($f['inventory'])->postJson("/returns/{$return}/receive", [
            'posting_key' => (string) Str::uuid(), 'lines' => [[
                'customer_return_line_id' => $returnLine, 'sellable_quantity' => '1',
                'damaged_quantity' => '1', 'rejected_quantity' => '0',
            ]],
        ])->assertCreated()->json('data.credit_note_id');

        $this->assertDatabaseHas('credit_notes', ['id' => $credit, 'amount_minor' => 300000, 'status' => 'posted']);
        $this->assertDatabaseHas('customer_return_lines', ['id' => $returnLine, 'credited_minor' => 300000, 'received_by' => $f['inventory']->id]);
        $this->assertSame(19 * 1000000, app(InventoryLedger::class)->balance($f['location'], $f['mouse'], 'sellable'));
        $this->assertSame(1 * 1000000, app(InventoryLedger::class)->balance($f['location'], $f['mouse'], 'damaged'));
        $this->assertDatabaseHas('return_cost_restorations', ['customer_return_line_id' => $returnLine, 'cost_minor' => 100000, 'condition' => 'sellable']);
        $this->assertDatabaseHas('return_cost_restorations', ['customer_return_line_id' => $returnLine, 'cost_minor' => 100000, 'condition' => 'damaged']);
        $this->assertSame(300000, app(CustomerFunds::class)->creditAvailable($credit));

        $refund = $this->actingAs($f['manager'])->postJson("/returns/credits/{$credit}/refund", [
            'posting_key' => (string) Str::uuid(), 'tender_id' => $f['cash'], 'amount_minor' => 100000,
            'status' => 'pending', 'reference' => 'CASH-RETURN-1',
        ])->assertCreated()->json('data.refund_id');
        $this->assertDatabaseMissing('cash_movements', ['source_type' => 'customer_refund', 'source_id' => $refund]);
        $managerSession = $this->openSession($f['manager'], $f['register2'], 500000);
        $this->postJson("/returns/refunds/{$refund}/status", ['status' => 'confirmed'])->assertOk();
        $this->assertDatabaseHas('cash_movements', ['cash_session_id' => $managerSession, 'source_type' => 'customer_refund', 'source_id' => $refund, 'amount_minor' => 100000]);
        $this->postJson("/returns/credits/{$credit}/refund", [
            'posting_key' => (string) Str::uuid(), 'tender_id' => $f['cash'], 'amount_minor' => 200001, 'status' => 'confirmed',
        ])->assertConflict()->assertJsonPath('code', 'invalid_credit_refund');
    }

    public function test_at13_original_serial_walk_in_credit_lookup_and_exchange_at_different_price(): void
    {
        $f = $this->shop();
        $session = $this->openSession($f['cashier'], $f['register']);
        $laptopSale = $this->cashSale($f, $session, $f['laptop'], '1', 25000000, ['lines' => [[
            'item_variant_id' => $f['laptop'], 'quantity' => '1', 'serial_holding_ids' => [$f['serials']['LAP-SN-001']],
        ]]])['invoice_id'];
        $line = (int) DB::table('sales_invoice_lines')->where('sales_invoice_id', $laptopSale)->value('id');
        $this->actingAs($f['manager'])->postJson('/returns', [
            'sales_invoice_id' => $laptopSale, 'reason' => 'Wrong serial attempted',
            'lines' => [['sales_invoice_line_id' => $line, 'quantity' => '1', 'serial_holding_ids' => [$f['serials']['LAP-SN-002']]]],
        ])->assertConflict()->assertJsonPath('code', 'invalid_return_serial');
        $return = $this->postJson('/returns', [
            'sales_invoice_id' => $laptopSale, 'reason' => 'Customer changed mind',
            'lines' => [['sales_invoice_line_id' => $line, 'quantity' => '1', 'serial_holding_ids' => [$f['serials']['LAP-SN-001']]]],
        ])->assertCreated()->json('data.customer_return_id');
        $this->postJson("/returns/{$return}/approve")->assertOk();
        $returnLine = (int) DB::table('customer_return_lines')->where('customer_return_id', $return)->value('id');
        $credit = $this->actingAs($f['inventory'])->postJson("/returns/{$return}/receive", [
            'posting_key' => (string) Str::uuid(), 'lines' => [[
                'customer_return_line_id' => $returnLine, 'sellable_quantity' => '1', 'damaged_quantity' => '0', 'rejected_quantity' => '0',
                'sellable_serial_holding_ids' => [$f['serials']['LAP-SN-001']],
            ]],
        ])->assertCreated()->json('data.credit_note_id');
        $number = DB::table('credit_notes')->where('id', $credit)->value('number');
        $this->actingAs($f['cashier'])->getJson('/pos/credit-notes?number='.urlencode($number))->assertOk()
            ->assertJsonPath('data.customer_id', null)->assertJsonPath('data.available_minor', 25000000);
        $replacement = $this->postJson('/pos/complete', [
            'request_key' => (string) Str::uuid(), 'register_id' => $f['register'], 'cash_session_id' => $session,
            'lines' => [['item_variant_id' => $f['mouse'], 'quantity' => '1']],
            'credit_note_applications' => [['credit_note_id' => $credit, 'amount_minor' => 150000]], 'tenders' => [],
        ])->assertOk()->json('data.invoice_id');
        $exchange = $this->actingAs($f['manager'])->postJson("/returns/{$return}/exchange", ['replacement_invoice_id' => $replacement])
            ->assertCreated()->json('data.exchange_id');
        $this->assertDatabaseHas('sales_exchanges', ['id' => $exchange, 'difference_minor' => -24850000]);
        $this->assertSame(24850000, app(CustomerFunds::class)->creditAvailable($credit));
    }

    public function test_at13_uses_dispatched_quantity_return_window_rounding_and_approved_financial_credit(): void
    {
        $f = $this->shop();
        $order = $this->actingAs($f['manager'])->postJson('/sales/orders', [
            'location_id' => $f['location'], 'customer_id' => $f['business'], 'order_date' => now()->toDateString(),
            'lines' => [['item_variant_id' => $f['mouse'], 'quantity' => '3']],
        ])->assertCreated()->json('data.sales_order_id');
        $this->postJson("/sales/orders/{$order}/confirm")->assertOk();
        $orderLine = (int) DB::table('sales_order_lines')->where('sales_order_id', $order)->value('id');
        $invoice = $this->postJson("/sales/orders/{$order}/invoice", [
            'posting_key' => (string) Str::uuid(), 'lines' => [['sales_order_line_id' => $orderLine, 'quantity' => '3']],
        ])->assertCreated()->json('data.sales_invoice_id');
        $invoiceLine = (int) DB::table('sales_invoice_lines')->where('sales_invoice_id', $invoice)->value('id');
        DB::table('sales_invoice_lines')->where('id', $invoiceLine)->update(['total_minor' => 450001]);
        DB::table('sales_invoices')->where('id', $invoice)->update(['total_minor' => 450001]);
        $this->postJson('/sales/dispatches', [
            'sales_order_id' => $order, 'sales_invoice_id' => $invoice, 'dispatch_date' => now()->toDateString(),
            'lines' => [['sales_order_line_id' => $orderLine, 'quantity' => '1']],
        ])->assertCreated();
        $this->actingAs($f['manager'])->postJson('/returns', [
            'sales_invoice_id' => $invoice, 'reason' => 'Only one dispatched',
            'lines' => [['sales_invoice_line_id' => $invoiceLine, 'quantity' => '2']],
        ])->assertConflict()->assertJsonPath('code', 'return_quantity_exceeded');

        DB::table('sales_invoices')->where('id', $invoice)->update(['invoice_date' => now()->subDays(31)->toDateString()]);
        $this->postJson('/returns', [
            'sales_invoice_id' => $invoice, 'reason' => 'Outside policy',
            'lines' => [['sales_invoice_line_id' => $invoiceLine, 'quantity' => '1']],
        ])->assertConflict()->assertJsonPath('code', 'return_window_expired');
        DB::table('sales_invoices')->where('id', $invoice)->update(['invoice_date' => now()->toDateString()]);

        $before = DB::table('stock_movements')->count();
        $approval = $this->approve($f['manager'], $f['manager2'], 'returns.credits.post', null, 50000);
        $credit = $this->actingAs($f['manager'])->postJson('/returns/financial-credits', [
            'posting_key' => (string) Str::uuid(), 'sales_invoice_id' => $invoice, 'amount_minor' => 50000,
            'reason' => 'Approved delivery service correction', 'approval_id' => $approval,
        ])->assertCreated()->json('data.credit_note_id');
        $this->assertDatabaseHas('credit_notes', ['id' => $credit, 'customer_return_id' => null, 'amount_minor' => 50000]);
        $this->assertSame($before, DB::table('stock_movements')->count());
        $this->postJson('/returns/financial-credits', [
            'posting_key' => (string) Str::uuid(), 'sales_invoice_id' => $invoice, 'amount_minor' => 50000,
            'reason' => 'Reuse approval', 'approval_id' => $approval,
        ])->assertConflict()->assertJsonPath('code', 'financial_credit_approval_required');
    }

    public function test_at13_final_returned_unit_absorbs_minor_unit_rounding(): void
    {
        $f = $this->shop();
        $order = $this->actingAs($f['manager'])->postJson('/sales/orders', [
            'location_id' => $f['location'], 'customer_id' => $f['business'], 'order_date' => now()->toDateString(),
            'lines' => [['item_variant_id' => $f['mouse'], 'quantity' => '3']],
        ])->assertCreated()->json('data.sales_order_id');
        $this->postJson("/sales/orders/{$order}/confirm")->assertOk();
        $orderLine = (int) DB::table('sales_order_lines')->where('sales_order_id', $order)->value('id');
        $invoice = $this->postJson("/sales/orders/{$order}/invoice", [
            'posting_key' => (string) Str::uuid(), 'lines' => [['sales_order_line_id' => $orderLine, 'quantity' => '3']],
        ])->assertCreated()->json('data.sales_invoice_id');
        $invoiceLine = (int) DB::table('sales_invoice_lines')->where('sales_invoice_id', $invoice)->value('id');
        DB::table('sales_invoice_lines')->where('id', $invoiceLine)->update(['total_minor' => 450001]);
        DB::table('sales_invoices')->where('id', $invoice)->update(['total_minor' => 450001]);
        $this->postJson('/sales/dispatches', [
            'sales_order_id' => $order, 'sales_invoice_id' => $invoice, 'dispatch_date' => now()->toDateString(),
            'lines' => [['sales_order_line_id' => $orderLine, 'quantity' => '3']],
        ])->assertCreated();

        $credits = [];
        for ($unit = 1; $unit <= 3; $unit++) {
            $return = $this->actingAs($f['manager'])->postJson('/returns', [
                'sales_invoice_id' => $invoice, 'reason' => "Return unit {$unit}",
                'lines' => [['sales_invoice_line_id' => $invoiceLine, 'quantity' => '1']],
            ])->assertCreated()->json('data.customer_return_id');
            $this->postJson("/returns/{$return}/approve")->assertOk();
            $returnLine = (int) DB::table('customer_return_lines')->where('customer_return_id', $return)->value('id');
            $credit = $this->actingAs($f['inventory'])->postJson("/returns/{$return}/receive", [
                'posting_key' => (string) Str::uuid(), 'lines' => [[
                    'customer_return_line_id' => $returnLine, 'sellable_quantity' => '1', 'damaged_quantity' => '0', 'rejected_quantity' => '0',
                ]],
            ])->assertCreated()->json('data.credit_note_id');
            $credits[] = (int) DB::table('credit_notes')->where('id', $credit)->value('amount_minor');
        }
        $this->assertSame([150000, 150000, 150001], $credits);
        $this->assertSame(450001, (int) DB::table('credit_notes')->where('sales_invoice_id', $invoice)->sum('amount_minor'));
    }
}
