<?php

namespace Tests\Feature\Acceptance;

use App\Domain\Payments\Services\CustomerFunds;
use App\Domain\Sessions\Actions\CashSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Acceptance\Concerns\ComputerShopFixture;
use Tests\TestCase;

/** AT-12 (FR-PAY-01 to FR-PAY-08): receipts, installments, advances and linked reversals. */
final class CustomerPaymentAcceptanceTest extends TestCase
{
    use ComputerShopFixture;
    use RefreshDatabase;

    public function test_at12_allocates_installments_and_advance_across_oldest_invoices(): void
    {
        $f = $this->shop();
        $first = $this->invoice($f, $f['mouse'], '2');
        $second = $this->invoice($f, $f['keyboard'], '1');
        DB::table('sales_invoices')->where('id', $first)->update(['due_date' => '2026-02-01']);
        DB::table('sales_invoices')->where('id', $second)->update(['due_date' => '2026-03-01']);

        $payment = $this->actingAs($f['accounts'])->postJson('/payments', [
            'posting_key' => (string) Str::uuid(), 'customer_id' => $f['business'], 'tender_id' => $f['bank'],
            'location_id' => $f['location'], 'amount_minor' => 600000, 'external_reference' => 'BANK-88421',
            'effective_date' => '2026-02-10', 'allocations' => [
                ['invoice_id' => $first, 'amount_minor' => 300000],
                ['invoice_id' => $second, 'amount_minor' => 200000],
            ],
        ])->assertCreated()->json('data.customer_payment_id');

        $funds = app(CustomerFunds::class);
        $this->assertSame(100000, $funds->paymentAvailable($payment));
        $this->assertSame(0, $funds->invoiceOutstanding($first));
        $this->assertSame(250000, $funds->invoiceOutstanding($second));
        $this->get('/payments')->assertOk()->assertSee('BANK-88421')->assertSee('LKR 1,000.00');
        $this->get('/payments/create?customer_id='.$f['business'])->assertOk()
            ->assertSeeInOrder([DB::table('sales_invoices')->where('id', $second)->value('number')]);
        $this->get("/payments/{$payment}")->assertOk()->assertSee('Available advance')->assertSee('LKR 1,000.00');

        $this->postJson("/payments/{$payment}/allocate", ['invoice_id' => $second, 'amount_minor' => 100001])
            ->assertConflict()->assertJsonPath('code', 'allocation_exceeds_payment');
        $this->postJson("/payments/{$payment}/allocate", ['invoice_id' => $second, 'amount_minor' => 100000])->assertCreated();
        $this->assertSame(0, $funds->paymentAvailable($payment));
        $this->assertSame(150000, $funds->invoiceOutstanding($second));
    }

    public function test_at12_unapplies_and_reverses_without_moving_stock(): void
    {
        $f = $this->shop();
        $invoice = $this->invoice($f, $f['mouse'], '1');
        $beforeStock = (int) DB::table('stock_movements')->where('item_variant_id', $f['mouse'])->count();
        $payment = $this->actingAs($f['accounts'])->postJson('/payments', [
            'posting_key' => (string) Str::uuid(), 'customer_id' => $f['business'], 'tender_id' => $f['card'],
            'location_id' => $f['location'], 'amount_minor' => 150000, 'external_reference' => 'CARD-SLIP-77',
            'effective_date' => now()->toDateString(), 'allocations' => [['invoice_id' => $invoice, 'amount_minor' => 100000]],
        ])->assertCreated()->json('data.customer_payment_id');
        $allocation = (int) DB::table('customer_payment_allocations')->where('customer_payment_id', $payment)->value('id');
        $ledgerAllocation = (int) DB::table('customer_payment_allocations')->where('id', $allocation)->value('receivable_allocation_id');

        $this->postJson("/payments/allocations/{$allocation}/unapply", ['reason' => 'Applied to the wrong installment'])->assertOk();
        $this->assertNotNull(DB::table('customer_payment_allocations')->where('id', $allocation)->value('reversed_at'));
        $this->assertNotNull(DB::table('customer_receivable_allocations')->where('id', $ledgerAllocation)->value('reversed_at'));
        $this->assertSame(150000, app(CustomerFunds::class)->paymentAvailable($payment));
        $this->assertSame(150000, app(CustomerFunds::class)->invoiceOutstanding($invoice));

        $reversal = $this->postJson("/payments/{$payment}/reverse", ['reason' => 'Duplicate terminal receipt'])
            ->assertOk()->json('data.reversal_id');
        $this->assertDatabaseHas('customer_payments', ['id' => $payment, 'status' => 'reversed']);
        $this->assertDatabaseHas('customer_payments', ['id' => $reversal, 'status' => 'reversal', 'reversal_of_id' => $payment]);
        $this->assertSame($beforeStock, (int) DB::table('stock_movements')->where('item_variant_id', $f['mouse'])->count());
        $this->assertDatabaseHas('operations_audit_events', ['module' => 'PAY', 'action' => 'customer_payment_reversed', 'subject_id' => $payment]);
    }

    public function test_at12_cash_reversal_uses_current_session_and_links_original(): void
    {
        $f = $this->shop();
        $originalSession = $this->openSession($f['manager'], $f['register'], 500000);
        $payment = $this->actingAs($f['manager'])->postJson('/payments', [
            'posting_key' => (string) Str::uuid(), 'customer_id' => $f['business'], 'tender_id' => $f['cash'],
            'location_id' => $f['location'], 'register_id' => $f['register'], 'cash_session_id' => $originalSession,
            'amount_minor' => 100000, 'effective_date' => now()->toDateString(),
        ])->assertCreated()->json('data.customer_payment_id');
        app(CashSessionService::class)->count($f['manager'], $originalSession, 600000);
        app(CashSessionService::class)->close($f['manager'], $originalSession);
        $currentSession = $this->openSession($f['manager'], $f['register2'], 500000);

        $reversal = $this->actingAs($f['manager'])->postJson("/payments/{$payment}/reverse", ['reason' => 'Cash receipt entered twice'])
            ->assertOk()->json('data.reversal_id');
        $this->assertDatabaseHas('cash_movements', [
            'cash_session_id' => $currentSession, 'related_session_id' => $originalSession,
            'source_type' => 'customer_payment_reversal', 'source_id' => $reversal, 'direction' => 'out', 'amount_minor' => 100000,
        ]);
        $this->assertDatabaseMissing('cash_movements', ['cash_session_id' => $originalSession, 'source_type' => 'customer_payment_reversal']);
    }

    public function test_at12_permissions_references_sessions_and_allocation_boundaries_are_enforced(): void
    {
        $f = $this->shop();
        $invoice = $this->invoice($f, $f['mouse'], '1');
        $payload = [
            'posting_key' => (string) Str::uuid(), 'customer_id' => $f['business'], 'tender_id' => $f['card'],
            'location_id' => $f['location'], 'amount_minor' => 200000, 'effective_date' => now()->toDateString(),
        ];
        $this->actingAs($f['auditor'])->postJson('/payments', $payload)->assertForbidden();
        $this->actingAs($f['accounts'])->postJson('/payments', $payload)
            ->assertConflict()->assertJsonPath('code', 'payment_reference_required');
        $this->postJson('/payments', array_replace($payload, ['posting_key' => (string) Str::uuid(), 'tender_id' => $f['cash']]))
            ->assertConflict()->assertJsonPath('code', 'open_cash_session_required');

        $advance = $this->actingAs($f['cashier'])->postJson('/payments', array_replace($payload, [
            'posting_key' => (string) Str::uuid(), 'tender_id' => $f['bank'], 'external_reference' => 'TRANSFER-1',
            'amount_minor' => 100000,
        ]))->assertCreated()->json('data.customer_payment_id');
        $this->postJson("/payments/{$advance}/allocate", ['invoice_id' => $invoice, 'amount_minor' => 100000])->assertForbidden();
        $this->postJson("/payments/{$advance}/reverse", ['reason' => 'Not permitted'])->assertForbidden();

        $this->actingAs($f['accounts'])->postJson("/payments/{$advance}/allocate", ['invoice_id' => $invoice, 'amount_minor' => 150001])
            ->assertConflict()->assertJsonPath('code', 'allocation_exceeds_payment');
        $this->postJson("/payments/{$advance}/allocate", ['invoice_id' => $invoice, 'amount_minor' => 100000])->assertCreated();
        $this->postJson("/payments/{$advance}/allocate", ['invoice_id' => $invoice, 'amount_minor' => 1])
            ->assertConflict()->assertJsonPath('code', 'allocation_exceeds_payment');
    }

    private function invoice(array $f, int $variant, string $quantity): int
    {
        $order = $this->actingAs($f['manager'])->postJson('/sales/orders', [
            'location_id' => $f['location'], 'customer_id' => $f['business'], 'order_date' => now()->toDateString(),
            'lines' => [['item_variant_id' => $variant, 'quantity' => $quantity]],
        ])->assertCreated()->json('data.sales_order_id');
        $this->postJson("/sales/orders/{$order}/confirm")->assertOk();
        $line = (int) DB::table('sales_order_lines')->where('sales_order_id', $order)->value('id');

        return (int) $this->postJson("/sales/orders/{$order}/invoice", [
            'posting_key' => (string) Str::uuid(), 'lines' => [['sales_order_line_id' => $line, 'quantity' => $quantity]],
        ])->assertCreated()->json('data.sales_invoice_id');
    }
}
