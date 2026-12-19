<?php

namespace Tests\Feature\Acceptance;

use App\Domain\Payments\Services\CustomerFunds;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Acceptance\Concerns\ComputerShopFixture;
use Tests\TestCase;

/**
 * FR-RET-10: a sale is voided only while nothing depends on it. Once goods left, money was
 * applied, or a credit or return exists, the void is refused and the dependent effect must be
 * reversed or credited first, in that order.
 */
final class SalesInvoiceVoidTest extends TestCase
{
    use ComputerShopFixture;
    use RefreshDatabase;

    public function test_ret10_undispatched_unpaid_invoice_is_voided_and_its_quantity_reopens(): void
    {
        $f = $this->shop();
        [$order, $line, $invoice] = $this->invoicedOrder($f, $f['mouse'], '2');
        $funds = app(CustomerFunds::class);
        $this->assertSame(300000, $funds->invoiceOutstanding($invoice));

        $this->actingAs($f['cashier'])->postJson("/sales/invoices/{$invoice}/void", ['reason' => 'Wrong customer'])->assertForbidden();
        $this->actingAs($f['accounts'])->postJson("/sales/invoices/{$invoice}/void", ['reason' => 'Wrong customer'])->assertForbidden();
        $this->actingAs($f['manager'])->postJson("/sales/invoices/{$invoice}/void", ['reason' => ''])->assertUnprocessable();

        $movements = DB::table('stock_movements')->count();
        $this->postJson("/sales/invoices/{$invoice}/void", ['reason' => 'Posted against the wrong customer'])->assertOk();
        $this->assertDatabaseHas('sales_invoices', ['id' => $invoice, 'status' => 'voided']);
        $this->assertDatabaseHas('sales_order_lines', ['id' => $line, 'invoiced_quantity' => '0.000000']);
        $this->assertDatabaseHas('sales_orders', ['id' => $order, 'status' => 'confirmed']);
        $this->assertSame(0, $funds->invoiceOutstanding($invoice));
        $this->assertDatabaseHas('customer_receivable_entries', [
            'source_type' => 'sales_invoice_void', 'source_id' => $invoice, 'kind' => 'correction', 'direction' => 'credit', 'amount_minor' => 300000,
        ]);
        $this->assertDatabaseHas('operations_audit_events', ['action' => 'sales_invoice_voided', 'subject_type' => 'sales_invoice', 'subject_id' => $invoice]);
        $this->assertSame($movements, DB::table('stock_movements')->count());

        // A void is final; nothing more can be posted against the voided invoice.
        $this->postJson("/sales/invoices/{$invoice}/void", ['reason' => 'Again'])->assertConflict()->assertJsonPath('code', 'invoice_not_voidable');
        $this->postJson('/sales/dispatches', [
            'sales_order_id' => $order, 'sales_invoice_id' => $invoice, 'dispatch_date' => now()->toDateString(),
            'lines' => [['sales_order_line_id' => $line, 'quantity' => '2']],
        ])->assertConflict()->assertJsonPath('code', 'invoice_not_dispatchable');

        // The reopened quantity is invoiced again on the right document.
        $this->postJson("/sales/orders/{$order}/invoice", [
            'posting_key' => (string) Str::uuid(), 'lines' => [['sales_order_line_id' => $line, 'quantity' => '2']],
        ])->assertCreated();
        $this->assertDatabaseHas('sales_order_lines', ['id' => $line, 'invoiced_quantity' => '2.000000']);
        $this->get("/sales/orders/{$order}")->assertOk()->assertSee('Voided')->assertSee('Posted against the wrong customer');
    }

    public function test_ret10_void_is_refused_while_a_dependent_effect_exists_and_names_the_next_step(): void
    {
        $f = $this->shop();

        // Paid: unapply the payment first, then the void is allowed.
        [, , $paid] = $this->invoicedOrder($f, $f['mouse'], '1');
        $payment = $this->actingAs($f['accounts'])->postJson('/payments', [
            'posting_key' => (string) Str::uuid(), 'customer_id' => $f['business'], 'tender_id' => $f['bank'],
            'location_id' => $f['location'], 'amount_minor' => 150000, 'external_reference' => 'BANK-1',
            'effective_date' => now()->toDateString(), 'allocations' => [['invoice_id' => $paid, 'amount_minor' => 150000]],
        ])->assertCreated()->json('data.customer_payment_id');
        $this->actingAs($f['manager'])->postJson("/sales/invoices/{$paid}/void", ['reason' => 'Duplicate invoice'])
            ->assertConflict()->assertJsonPath('code', 'invoice_void_paid')
            ->assertJsonPath('message', fn (string $message) => str_contains($message, 'Unapply'));
        $allocation = (int) DB::table('customer_payment_allocations')->where('customer_payment_id', $payment)->value('id');
        $this->actingAs($f['accounts'])->postJson("/payments/allocations/{$allocation}/unapply", ['reason' => 'Invoice to be voided'])->assertOk();
        $this->actingAs($f['manager'])->postJson("/sales/invoices/{$paid}/void", ['reason' => 'Duplicate invoice'])->assertOk();

        // Dispatched: goods left, so the correction is a return.
        [$order, $line, $dispatched] = $this->invoicedOrder($f, $f['mouse'], '1');
        $this->postJson('/sales/dispatches', [
            'sales_order_id' => $order, 'sales_invoice_id' => $dispatched, 'dispatch_date' => now()->toDateString(),
            'lines' => [['sales_order_line_id' => $line, 'quantity' => '1']],
        ])->assertCreated();
        $this->postJson("/sales/invoices/{$dispatched}/void", ['reason' => 'Wrong item'])
            ->assertConflict()->assertJsonPath('code', 'invoice_void_dispatched');

        // Shipped on a delivery note before invoicing: voiding would leave dispatched goods uninvoiced.
        [$noteOrder, $noteLine] = $this->confirmedOrder($f, $f['keyboard'], '2');
        $this->postJson('/sales/dispatches', [
            'sales_order_id' => $noteOrder, 'dispatch_date' => now()->toDateString(),
            'lines' => [['sales_order_line_id' => $noteLine, 'quantity' => '1']],
        ])->assertCreated();
        $noted = $this->postJson("/sales/orders/{$noteOrder}/invoice", [
            'posting_key' => (string) Str::uuid(), 'lines' => [['sales_order_line_id' => $noteLine, 'quantity' => '2']],
        ])->assertCreated()->json('data.sales_invoice_id');
        $this->postJson("/sales/invoices/{$noted}/void", ['reason' => 'Wrong price'])
            ->assertConflict()->assertJsonPath('code', 'invoice_void_dispatched');

        // Credited: the credit note stays, so the invoice is corrected by credit, not voided.
        [, , $credited] = $this->invoicedOrder($f, $f['mouse'], '2');
        $approval = $this->approve($f['manager'], $f['manager2'], 'returns.credits.post', null, 10000);
        $this->actingAs($f['manager'])->postJson('/returns/financial-credits', [
            'posting_key' => (string) Str::uuid(), 'sales_invoice_id' => $credited, 'amount_minor' => 10000,
            'reason' => 'Price correction', 'approval_id' => $approval,
        ])->assertCreated();
        $this->postJson("/sales/invoices/{$credited}/void", ['reason' => 'Wrong price'])
            ->assertConflict()->assertJsonPath('code', 'invoice_void_credited');

        // Counter sale: goods and payment were posted with the invoice.
        $session = $this->openSession($f['cashier'], $f['register']);
        $sale = $this->cashSale($f, $session, $f['mouse'], '1', 150000);
        $this->actingAs($f['manager'])->postJson("/sales/invoices/{$sale['invoice_id']}/void", ['reason' => 'Customer changed mind'])
            ->assertConflict()->assertJsonPath('code', 'invoice_void_dispatched');

        // Closed period: the invoice date is locked.
        [, , $closed] = $this->invoicedOrder($f, $f['mouse'], '1');
        DB::table('reporting_periods')->insert([
            'starts_on' => now()->startOfMonth()->toDateString(), 'ends_on' => now()->endOfMonth()->toDateString(),
            'status' => 'closed', 'closed_by' => $f['manager']->id, 'closed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->postJson("/sales/invoices/{$closed}/void", ['reason' => 'Late correction'])
            ->assertConflict()->assertJsonPath('code', 'closed_period_posting');
        $this->assertSame(['voided'], DB::table('sales_invoices')->where('status', '!=', 'posted')->distinct()->pluck('status')->all());
        $this->assertSame(1, DB::table('sales_invoices')->where('status', 'voided')->count());
    }

    public function test_ret10_goods_cannot_be_dispatched_against_a_fully_credited_invoice(): void
    {
        $f = $this->shop();
        [$order, $line, $invoice] = $this->invoicedOrder($f, $f['keyboard'], '1');
        $approval = $this->approve($f['manager'], $f['manager2'], 'returns.credits.post', null, 450000);
        $this->actingAs($f['manager'])->postJson('/returns/financial-credits', [
            'posting_key' => (string) Str::uuid(), 'sales_invoice_id' => $invoice, 'amount_minor' => 450000,
            'reason' => 'Customer cancelled before delivery', 'approval_id' => $approval,
        ])->assertCreated();

        $this->postJson('/sales/dispatches', [
            'sales_order_id' => $order, 'sales_invoice_id' => $invoice, 'dispatch_date' => now()->toDateString(),
            'lines' => [['sales_order_line_id' => $line, 'quantity' => '1']],
        ])->assertConflict()->assertJsonPath('code', 'invoice_not_dispatchable');
        $this->assertDatabaseHas('sales_order_lines', ['id' => $line, 'dispatched_quantity' => '0.000000']);
    }

    /** @return array{0:int,1:int} order id and its single line id */
    private function confirmedOrder(array $f, int $variant, string $quantity): array
    {
        $order = $this->actingAs($f['manager'])->postJson('/sales/orders', [
            'location_id' => $f['location'], 'customer_id' => $f['business'], 'order_date' => now()->toDateString(),
            'lines' => [['item_variant_id' => $variant, 'quantity' => $quantity]],
        ])->assertCreated()->json('data.sales_order_id');
        $this->postJson("/sales/orders/{$order}/confirm")->assertOk();

        return [(int) $order, (int) DB::table('sales_order_lines')->where('sales_order_id', $order)->value('id')];
    }

    /** @return array{0:int,1:int,2:int} order, line and invoice ids */
    private function invoicedOrder(array $f, int $variant, string $quantity): array
    {
        [$order, $line] = $this->confirmedOrder($f, $variant, $quantity);
        $invoice = $this->postJson("/sales/orders/{$order}/invoice", [
            'posting_key' => (string) Str::uuid(), 'lines' => [['sales_order_line_id' => $line, 'quantity' => $quantity]],
        ])->assertCreated()->json('data.sales_invoice_id');

        return [$order, $line, (int) $invoice];
    }
}
