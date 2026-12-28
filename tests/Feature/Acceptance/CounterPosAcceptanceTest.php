<?php

namespace Tests\Feature\Acceptance;

use App\Domain\Identity\Enums\PermissionCode;
use App\Domain\Inventory\Services\InventoryLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Acceptance\Concerns\ComputerShopFixture;
use Tests\TestCase;

/**
 * AT-09 (FR-POS-01 to FR-POS-08): scan, serials, discounts, overrides, split tender, credit and change.
 * AT-10 (FR-POS-09 to FR-POS-12): hold and recall with revalidation, last-unit protection,
 * idempotent completion with recovery, and receipt reprint audit.
 */
final class CounterPosAcceptanceTest extends TestCase
{
    use ComputerShopFixture;
    use RefreshDatabase;

    public function test_at09_split_tender_with_serial_approved_discount_and_cash_change(): void
    {
        $f = $this->shop();
        $session = $this->openSession($f['cashier'], $f['register']);
        $sale = [
            'register_id' => $f['register'], 'cash_session_id' => $session,
            'lines' => [
                ['item_variant_id' => $f['laptop'], 'quantity' => '1', 'serial_holding_ids' => [$f['serials']['LAP-SN-001']]],
                ['item_variant_id' => $f['mouse'], 'quantity' => '2'],
            ],
            'document_discount' => ['method' => 'percentage', 'percentage' => '10'],
        ];

        // A cashier cannot discount without permission or an approval for the exact amount.
        $this->actingAs($f['cashier'])->postJson('/pos/quote', $sale)->assertConflict()->assertJsonPath('code', 'discount_not_authorized');
        $wrong = $this->approve($f['cashier'], $f['manager'], PermissionCode::DiscountsApply->value, $f['register'], 100);
        $this->actingAs($f['cashier'])->postJson('/pos/quote', $sale + ['discount_approval_id' => $wrong])
            ->assertConflict()->assertJsonPath('code', 'approval_mismatch');
        $approval = $this->approve($f['cashier'], $f['manager'], PermissionCode::DiscountsApply->value, $f['register'], 2530000);
        $sale['discount_approval_id'] = $approval;
        // Quotes check the approval without consuming it.
        $this->actingAs($f['cashier'])->postJson('/pos/quote', $sale)->assertOk()
            ->assertJsonPath('data.subtotal_minor', 25300000)->assertJsonPath('data.document_discount_minor', 2530000)
            ->assertJsonPath('data.payable_minor', 22770000);
        $this->assertDatabaseHas('approvals', ['id' => $approval, 'status' => 'approved']);

        // Card cannot be over-tendered (no cash back) and payments must equal the payable amount.
        $this->complete($f, $sale + ['tenders' => [
            ['tender_id' => $f['card'], 'amount_minor' => 20000000, 'tendered_minor' => 20100000, 'external_reference' => 'AUTH-1'],
            ['tender_id' => $f['cash'], 'amount_minor' => 2770000],
        ]])->assertConflict()->assertJsonPath('code', 'pos_cash_back_not_allowed');
        $this->complete($f, $sale + ['tenders' => [['tender_id' => $f['cash'], 'amount_minor' => 2770000]]])
            ->assertConflict()->assertJsonPath('code', 'pos_tender_mismatch');
        $this->complete($f, $sale + ['expected_payable_minor' => 25300000, 'tenders' => [['tender_id' => $f['cash'], 'amount_minor' => 22770000]]])
            ->assertConflict()->assertJsonPath('code', 'pos_total_changed');
        $this->complete($f, $sale + ['tenders' => [
            ['tender_id' => $f['card'], 'amount_minor' => 20000000],
            ['tender_id' => $f['cash'], 'amount_minor' => 2770000],
        ]])->assertConflict()->assertJsonPath('code', 'invalid_pos_tender');

        $result = $this->complete($f, $sale + ['expected_payable_minor' => 22770000, 'tenders' => [
            ['tender_id' => $f['card'], 'amount_minor' => 20000000, 'external_reference' => 'AUTH-55120'],
            ['tender_id' => $f['cash'], 'amount_minor' => 2770000, 'tendered_minor' => 2800000],
        ]])->assertOk()->assertJsonPath('data.total_minor', 22770000)->assertJsonPath('data.change_minor', 30000)->json('data');

        $this->assertDatabaseHas('approvals', ['id' => $approval, 'status' => 'consumed']);
        $this->assertDatabaseHas('stock_serial_holdings', ['id' => $f['serials']['LAP-SN-001'], 'active' => false]);
        $this->assertSame(2, DB::table('sales_invoice_tenders')->where('sales_invoice_id', $result['invoice_id'])->count());
        // Only the cash applied, not the cash handed over, enters the drawer; card stays out.
        $this->assertSame(2770000, (int) DB::table('cash_movements')->where('cash_session_id', $session)->where('category', 'pos_sale')->sum('amount_minor'));
        $this->assertDatabaseHas('pos_completion_requests', ['invoice_id' => $result['invoice_id'], 'operator_id' => $f['cashier']->id]);

        // A sold serial cannot be sold again.
        $this->complete($f, [
            'register_id' => $f['register'], 'cash_session_id' => $session,
            'lines' => [['item_variant_id' => $f['laptop'], 'quantity' => '1', 'serial_holding_ids' => [$f['serials']['LAP-SN-001']]]],
            'tenders' => [['tender_id' => $f['cash'], 'amount_minor' => 25000000]],
        ])->assertConflict()->assertJsonPath('code', 'serial_unavailable');
    }

    public function test_at09_price_override_requires_reason_and_matching_approval(): void
    {
        $f = $this->shop();
        $session = $this->openSession($f['cashier'], $f['register']);
        $line = ['item_variant_id' => $f['keyboard'], 'quantity' => '1', 'override_unit_price_minor' => 420000];
        $base = ['register_id' => $f['register'], 'cash_session_id' => $session, 'tenders' => [['tender_id' => $f['cash'], 'amount_minor' => 420000]]];

        $this->complete($f, $base + ['lines' => [$line]])->assertUnprocessable()->assertJsonValidationErrors('lines.0.override_reason');
        $line['override_reason'] = 'Price match with competitor flyer';
        $this->complete($f, $base + ['lines' => [$line]])->assertConflict()->assertJsonPath('code', 'price_override_not_authorized');
        $line['override_approval_id'] = $this->approve($f['cashier'], $f['manager'], PermissionCode::PricesOverride->value, $f['register'], 420000);
        $invoice = $this->complete($f, $base + ['lines' => [$line]])->assertOk()->json('data.invoice_id');
        $this->assertSame(420000, (int) DB::table('sales_invoices')->where('id', $invoice)->value('total_minor'));
        $this->assertDatabaseHas('approvals', ['id' => $line['override_approval_id'], 'status' => 'consumed']);

        // The consumed approval cannot be reused.
        $this->complete($f, $base + ['lines' => [$line]])->assertConflict();
    }

    public function test_at09_named_customer_uses_advance_and_authorised_credit(): void
    {
        $f = $this->shop();
        $session = $this->openSession($f['cashier'], $f['register']);
        $advance = $this->actingAs($f['accounts'])->postJson('/payments', [
            'posting_key' => (string) Str::uuid(), 'customer_id' => $f['business'], 'tender_id' => $f['bank'],
            'location_id' => $f['location'], 'amount_minor' => 500000, 'external_reference' => 'BOC-TRF-8812',
            'effective_date' => now()->toDateString(),
        ])->assertCreated()->json('data.customer_payment_id');

        $this->actingAs($f['cashier'])->getJson("/pos/customers/{$f['business']}/funds")->assertOk()
            ->assertJsonPath('data.advances.0.available_minor', 500000)->assertJsonPath('data.credit.eligible', true);

        $sale = [
            'register_id' => $f['register'], 'cash_session_id' => $session, 'customer_id' => $f['business'],
            'lines' => [['item_variant_id' => $f['keyboard'], 'quantity' => '1'], ['item_variant_id' => $f['mouse'], 'quantity' => '1']],
            'advance_applications' => [['customer_payment_id' => $advance, 'amount_minor' => 400000]],
            'credit_minor' => 200000,
        ];
        // Credit on a walk-in sale is refused; a cashier needs an approval for credit.
        $this->complete($f, array_merge($sale, ['customer_id' => null, 'advance_applications' => []], ['tenders' => [['tender_id' => $f['cash'], 'amount_minor' => 400000]]]))
            ->assertConflict()->assertJsonPath('code', 'named_customer_required');
        $this->complete($f, $sale)->assertConflict()->assertJsonPath('code', 'credit_sale_not_authorized');
        $this->complete($f, array_replace($sale, ['advance_applications' => [['customer_payment_id' => $advance, 'amount_minor' => 600000]], 'credit_minor' => 0]))
            ->assertConflict()->assertJsonPath('code', 'advance_exceeds_available');

        $sale['credit_approval_id'] = $this->approve($f['cashier'], $f['manager'], PermissionCode::CreditSalesPost->value, $f['register'], 200000);
        $result = $this->complete($f, $sale)->assertOk()->assertJsonPath('data.outstanding_minor', 200000)->json('data');

        $invoice = DB::table('sales_invoices')->find($result['invoice_id']);
        $this->assertNotNull($invoice->due_date);
        $this->actingAs($f['cashier'])->getJson("/pos/customers/{$f['business']}/funds")->assertOk()
            ->assertJsonPath('data.advances.0.available_minor', 100000);
        // No cash entered the drawer for an advance-and-credit sale.
        $this->assertSame(0, DB::table('cash_movements')->where('cash_session_id', $session)->where('category', '!=', 'opening')->count());
    }

    public function test_at10_hold_and_recall_revalidates_price_and_converts_once(): void
    {
        $f = $this->shop();
        $session = $this->openSession($f['cashier'], $f['register']);
        $cart = $this->actingAs($f['cashier'])->postJson('/pos/carts', [
            'register_id' => $f['register'], 'lines' => [['item_variant_id' => $f['mouse'], 'quantity' => '2']],
        ])->assertCreated()->json('data.cart_id');
        $this->getJson('/pos/carts?register_id='.$f['register'])->assertOk()->assertJsonPath('data.0.id', $cart)
            ->assertJsonPath('data.0.quote_total_minor', 300000);

        // Another cashier cannot see or recall it; holding does not reserve stock.
        $this->actingAs($f['cashier2'])->getJson("/pos/carts/{$cart}")->assertConflict()->assertJsonPath('code', 'held_cart_not_found');
        $this->assertSame(0, DB::table('stock_reservations')->count());

        DB::table('price_entries')->where('item_variant_id', $f['mouse'])->update(['unit_price_minor' => 160000]);
        $recall = $this->actingAs($f['cashier'])->getJson("/pos/carts/{$cart}")->assertOk()
            ->assertJsonPath('data.requires_review', true)->assertJsonPath('data.held_total_minor', 300000)
            ->assertJsonPath('data.current_total_minor', 320000)->json('data');
        $this->assertSame('price', $recall['issues'][0]['type']);

        $sale = [
            'register_id' => $f['register'], 'cash_session_id' => $session, 'held_cart_id' => $cart,
            'lines' => [['item_variant_id' => $f['mouse'], 'quantity' => '2']], 'expected_payable_minor' => 320000,
            'tenders' => [['tender_id' => $f['cash'], 'amount_minor' => 320000]],
        ];
        $this->complete($f, $sale)->assertOk();
        $this->assertDatabaseHas('held_carts', ['id' => $cart, 'status' => 'converted']);
        $this->complete($f, $sale)->assertConflict()->assertJsonPath('code', 'held_cart_not_found');

        // Discarding is audited and only works on held carts.
        $other = $this->postJson('/pos/carts', ['register_id' => $f['register'], 'lines' => [['item_variant_id' => $f['keyboard'], 'quantity' => '1']]])->json('data.cart_id');
        $this->deleteJson("/pos/carts/{$other}")->assertOk();
        $this->assertDatabaseHas('held_carts', ['id' => $other, 'status' => 'abandoned']);
        $this->assertDatabaseHas('operations_audit_events', ['action' => 'cart_abandoned', 'subject_id' => $other]);
    }

    public function test_at10_last_unit_cannot_be_sold_twice_from_two_registers(): void
    {
        $f = $this->shop();
        $first = $this->openSession($f['cashier'], $f['register']);
        $second = $this->openSession($f['cashier2'], $f['register2']);
        $this->cashSale($f, $first, $f['keyboard'], '9', 4050000);

        // Both counters have the final keyboard in a held cart; the first to complete wins.
        foreach ([[$f['cashier'], $f['register']], [$f['cashier2'], $f['register2']]] as [$user, $register]) {
            $this->actingAs($user)->postJson('/pos/carts', ['register_id' => $register, 'lines' => [['item_variant_id' => $f['keyboard'], 'quantity' => '1']]])->assertCreated();
        }
        $this->cashSale($f, $first, $f['keyboard'], '1', 450000);
        $this->actingAs($f['cashier2'])->postJson('/pos/complete', [
            'request_key' => (string) Str::uuid(), 'register_id' => $f['register2'], 'cash_session_id' => $second,
            'lines' => [['item_variant_id' => $f['keyboard'], 'quantity' => '1']],
            'tenders' => [['tender_id' => $f['cash'], 'amount_minor' => 450000]],
        ])->assertConflict()->assertJsonPath('code', 'insufficient_stock');

        // Recalling the second cart reports the stock problem for review.
        $cart = (int) DB::table('held_carts')->where('operator_id', $f['cashier2']->id)->value('id');
        $this->getJson("/pos/carts/{$cart}")->assertOk()->assertJsonPath('data.issues.0.type', 'stock');
        // A cashier cannot sell on a register they are not assigned to.
        $this->actingAs($f['cashier2'])->postJson('/pos/quote', [
            'register_id' => $f['register'], 'lines' => [['item_variant_id' => $f['mouse'], 'quantity' => '1']],
        ])->assertConflict()->assertJsonPath('code', 'register_not_assigned');

        // NFR-18: the lost race is recorded for administrators; the data-entry rejection is not.
        $this->assertDatabaseCount('posting_conflicts', 1);
        $this->assertDatabaseHas('posting_conflicts', ['rule_code' => 'insufficient_stock', 'category' => 'stock',
            'method' => 'POST', 'path' => '/pos/complete', 'actor_id' => $f['cashier2']->id, 'resolved_at' => null]);
    }

    public function test_device_settings_and_card_only_checkout(): void
    {
        $f = $this->shop();
        $session = $this->openSession($f['cashier'], $f['register']);
        $this->actingAs($f['auditor'])->get('/pos/devices')->assertForbidden();
        $this->actingAs($f['cashier'])->get('/pos/devices')->assertOk()
            ->assertSee('Barcode scanner')->assertSee('Cash drawer')->assertDontSee('Test open');
        $this->postJson('/pos/complete', [
            'request_key' => (string) Str::uuid(), 'register_id' => $f['register'], 'cash_session_id' => $session,
            'lines' => [['item_variant_id' => $f['mouse'], 'quantity' => '1']],
            'tenders' => [['tender_id' => $f['card'], 'amount_minor' => 150000, 'external_reference' => 'AUTH-2']],
        ])->assertOk()->assertJsonPath('data.open_drawer', false)->assertJsonPath('data.tendered', true);
    }

    public function test_at10_completion_is_idempotent_and_recoverable(): void
    {
        $f = $this->shop();
        $session = $this->openSession($f['cashier'], $f['register']);
        $key = (string) Str::uuid();
        $sale = [
            'request_key' => $key, 'register_id' => $f['register'], 'cash_session_id' => $session,
            'lines' => [['item_variant_id' => $f['mouse'], 'quantity' => '1']],
            'tenders' => [['tender_id' => $f['cash'], 'amount_minor' => 150000, 'tendered_minor' => 200000]],
        ];
        $this->actingAs($f['cashier'])->getJson("/pos/completions/{$key}")->assertOk()->assertJsonPath('data.status', 'not_found');
        $first = $this->postJson('/pos/complete', $sale)->assertOk()->assertJsonPath('data.replayed', false)
            ->assertJsonPath('data.open_drawer', true)->json('data');
        $this->postJson('/pos/complete', $sale)->assertOk()->assertJsonPath('data.replayed', true)
            ->assertJsonMissingPath('data.open_drawer')
            ->assertJsonPath('data.invoice_id', $first['invoice_id'])->assertJsonPath('data.change_minor', 50000);
        $this->getJson("/pos/completions/{$key}")->assertOk()->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.invoice_number', $first['invoice_number']);
        $this->postJson('/pos/complete', array_replace($sale, ['lines' => [['item_variant_id' => $f['mouse'], 'quantity' => '2']]]))
            ->assertConflict()->assertJsonPath('code', 'pos_request_conflict');

        $this->assertSame(1, DB::table('sales_invoices')->count());
        $this->assertSame(1, DB::table('cash_movements')->where('category', 'pos_sale')->count());
        $this->assertSame(19 * 1000000, app(InventoryLedger::class)->balance($f['location'], $f['mouse']));
        // Another operator cannot read this operator's completion.
        $this->actingAs($f['cashier2'])->getJson("/pos/completions/{$key}")->assertOk()->assertJsonPath('data.status', 'not_found');
    }

    public function test_at10_receipt_print_reprint_and_scope(): void
    {
        $f = $this->shop();
        $session = $this->openSession($f['cashier'], $f['register']);
        $invoice = $this->cashSale($f, $session, $f['mouse'], '1', 150000)['invoice_id'];

        $this->actingAs($f['cashier'])->postJson("/pos/receipts/{$invoice}/prints")->assertCreated()
            ->assertJsonPath('data.kind', 'original')->assertJsonPath('data.copy_number', 1);
        $this->postJson("/pos/receipts/{$invoice}/prints")->assertConflict()->assertJsonPath('code', 'receipt_reprint_reason_required');
        $this->postJson("/pos/receipts/{$invoice}/prints", ['reason' => 'Printer jam'])->assertCreated()
            ->assertJsonPath('data.kind', 'reprint')->assertJsonPath('data.copy_number', 2);
        $this->assertDatabaseHas('operations_audit_events', ['action' => 'receipt_reprinted', 'subject_id' => $invoice]);

        $number = DB::table('sales_invoices')->where('id', $invoice)->value('number');
        $this->get("/pos/receipts/{$invoice}?print=1")->assertOk()->assertSee($number)->assertSee('Reprint — copy 2')->assertSee('LKR 1,500.00');
        // The form flow redirects to the printable receipt.
        $this->post("/pos/receipts/{$invoice}/prints", ['reason' => 'Customer copy'])
            ->assertRedirect("/pos/receipts/{$invoice}?print=1");

        // Staff of another register cannot open this receipt.
        $this->actingAs($f['cashier2'])->get("/pos/receipts/{$invoice}")->assertForbidden();
        $this->actingAs($f['cashier2'])->postJson("/pos/receipts/{$invoice}/prints", ['reason' => 'x'])->assertForbidden();
        $this->actingAs($f['manager'])->get("/pos/receipts/{$invoice}")->assertOk();
    }

    private function complete(array $f, array $data)
    {
        return $this->actingAs($f['cashier'])->postJson('/pos/complete', $data + ['request_key' => (string) Str::uuid()]);
    }
}
