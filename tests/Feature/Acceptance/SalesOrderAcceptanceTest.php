<?php

namespace Tests\Feature\Acceptance;

use App\Domain\Inventory\Services\InventoryLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Acceptance\Concerns\ComputerShopFixture;
use Tests\TestCase;

/**
 * AT-11 (FR-SAL): draft edit with shipping address, confirm with shortage, partial invoice,
 * pack, dispatch with delivery evidence, cancel only the uninvoiced and undispatched quantity,
 * and payment status reported separately from fulfilment.
 */
final class SalesOrderAcceptanceTest extends TestCase
{
    use ComputerShopFixture;
    use RefreshDatabase;

    public function test_at11_order_lifecycle_with_shortage_partial_invoice_pack_dispatch_and_cancel(): void
    {
        Storage::fake('local');
        $f = $this->shop();
        $order = $this->actingAs($f['manager'])->postJson('/sales/orders', [
            'location_id' => $f['location'], 'customer_id' => $f['business'], 'order_date' => now()->toDateString(),
            'customer_reference' => 'LT-PO-4471', 'shipping_address_id' => $f['address'],
            'lines' => [['item_variant_id' => $f['mouse'], 'quantity' => '10']],
        ])->assertCreated()->json('data.sales_order_id');

        // Drafts are editable; the shipping address must belong to the customer.
        $update = [
            'location_id' => $f['location'], 'customer_id' => $f['business'], 'order_date' => now()->toDateString(),
            'customer_reference' => 'LT-PO-4471', 'shipping_address_id' => $f['address'], 'collect_on_delivery' => true,
            'lines' => [['item_variant_id' => $f['mouse'], 'quantity' => '25']],
        ];
        $this->putJson("/sales/orders/{$order}", array_replace($update, ['customer_id' => $f['individual']]))
            ->assertConflict()->assertJsonPath('code', 'invalid_shipping_address');
        $this->putJson("/sales/orders/{$order}", $update)->assertOk();
        $this->assertDatabaseHas('sales_orders', ['id' => $order, 'total_minor' => 3750000, 'collect_on_delivery' => true]);
        $this->assertStringContainsString('42 Galle Road', DB::table('sales_orders')->where('id', $order)->value('shipping_address_snapshot'));
        $this->actingAs($f['cashier'])->putJson("/sales/orders/{$order}", $update)->assertForbidden();

        // Confirm reserves the 20 available mice and reports a shortage of 5.
        $this->actingAs($f['manager'])->postJson("/sales/orders/{$order}/confirm")->assertOk()
            ->assertJsonPath('data.reservations.0.reserved', '20.000000')->assertJsonPath('data.reservations.0.shortage', '5.000000');
        $this->putJson("/sales/orders/{$order}", $update)->assertConflict()->assertJsonPath('code', 'sales_order_not_draft');
        $this->postJson("/sales/orders/{$order}/reserve")->assertOk()->assertJsonPath('data.lines.0.shortage', '5.000000');
        $line = (int) DB::table('sales_order_lines')->where('sales_order_id', $order)->value('id');

        // Partial invoice of 10, pack 5, then dispatch 10 against the invoice.
        $invoice = $this->postJson("/sales/orders/{$order}/invoice", [
            'posting_key' => (string) Str::uuid(), 'lines' => [['sales_order_line_id' => $line, 'quantity' => '10']],
        ])->assertCreated()->json('data.sales_invoice_id');
        $this->postJson("/sales/orders/{$order}/pack", ['lines' => [['sales_order_line_id' => $line, 'quantity' => '30']]])
            ->assertConflict()->assertJsonPath('code', 'pack_quantity_exceeded');
        $this->postJson("/sales/orders/{$order}/pack", ['package_reference' => 'CTN-1', 'lines' => [['sales_order_line_id' => $line, 'quantity' => '5']]])->assertOk();
        $this->assertDatabaseHas('sales_order_lines', ['id' => $line, 'packed_quantity' => '5.000000']);
        $this->postJson('/sales/dispatches', [
            'sales_order_id' => $order, 'sales_invoice_id' => $invoice, 'dispatch_date' => now()->toDateString(),
            'lines' => [['sales_order_line_id' => $line, 'quantity' => '11']],
        ])->assertConflict()->assertJsonPath('code', 'dispatch_quantity_exceeded');
        $fulfillment = $this->postJson('/sales/dispatches', [
            'sales_order_id' => $order, 'sales_invoice_id' => $invoice, 'dispatch_date' => now()->toDateString(),
            'recipient' => 'Lanka Traders stores', 'carrier_reference' => 'WP-KA-1234',
            'lines' => [['sales_order_line_id' => $line, 'quantity' => '10']],
        ])->assertCreated()->json('data.sales_fulfillment_id');
        $this->assertDatabaseHas('sales_order_lines', ['id' => $line, 'dispatched_quantity' => '10.000000', 'packed_quantity' => '0.000000']);
        $this->assertNotNull(DB::table('sales_fulfillment_lines')->where('sales_fulfillment_id', $fulfillment)->value('sales_invoice_line_id'));

        // Delivery evidence is private and location-scoped; delivery is recorded once.
        $this->post("/sales/fulfillments/{$fulfillment}/delivery", [
            'outcome' => 'delivered', 'received_by_name' => 'K. Silva', 'evidence' => UploadedFile::fake()->create('pod.pdf', 40, 'application/pdf'),
        ])->assertRedirect();
        $attachment = (int) DB::table('sales_fulfillment_attachments')->value('id');
        $this->assertDatabaseHas('sales_fulfillments', ['id' => $fulfillment, 'delivery_status' => 'delivered', 'received_by_name' => 'K. Silva']);
        $this->postJson("/sales/fulfillments/{$fulfillment}/delivery", ['outcome' => 'failed'])->assertConflict();
        $this->get("/sales/fulfillment-attachments/{$attachment}")->assertOk();
        $this->actingAs($f['auditor'])->get("/sales/fulfillment-attachments/{$attachment}")->assertForbidden();

        // Invoice 5 more, then cancel: only 25 - max(15 invoiced, 10 dispatched) = 10 is cancelled.
        $this->actingAs($f['manager'])->postJson("/sales/orders/{$order}/invoice", [
            'posting_key' => (string) Str::uuid(), 'lines' => [['sales_order_line_id' => $line, 'quantity' => '5']],
        ])->assertCreated();
        $this->postJson("/sales/orders/{$order}/cancel", ['reason' => 'Customer sourced the rest elsewhere'])->assertOk();
        $this->assertDatabaseHas('sales_order_lines', ['id' => $line, 'cancelled_quantity' => '10.000000']);
        $this->assertSame(5 * 1000000, app(InventoryLedger::class)->remainingReservation($line));
        $this->assertDatabaseHas('sales_orders', ['id' => $order, 'status' => 'partially_fulfilled']);

        // The invoiced-but-undispatched 5 can still ship; the order is then fulfilled but unpaid.
        $second = (int) DB::table('sales_invoices')->where('sales_order_id', $order)->max('id');
        $this->postJson('/sales/dispatches', [
            'sales_order_id' => $order, 'sales_invoice_id' => $second, 'dispatch_date' => now()->toDateString(),
            'lines' => [['sales_order_line_id' => $line, 'quantity' => '5']],
        ])->assertCreated();
        $this->assertDatabaseHas('sales_orders', ['id' => $order, 'status' => 'fulfilled']);
        $page = $this->get("/sales/orders/{$order}")->assertOk();
        $page->assertSee('Fulfilled')->assertSee('Unpaid')->assertSee('LT-PO-4471')->assertSee('42 Galle Road');
        $this->get('/sales?tab=invoices')->assertOk()->assertSee('Unpaid');
    }

    public function test_at11_final_partial_invoice_absorbs_rounding(): void
    {
        $f = $this->shop();
        $order = $this->actingAs($f['manager'])->postJson('/sales/orders', [
            'location_id' => $f['location'], 'customer_id' => $f['business'], 'order_date' => now()->toDateString(),
            'lines' => [['item_variant_id' => $f['keyboard'], 'quantity' => '3']],
        ])->assertCreated()->json('data.sales_order_id');
        $line = DB::table('sales_order_lines')->where('sales_order_id', $order)->first();
        // Give the frozen snapshot a tax amount that does not divide evenly by three.
        $snapshot = json_decode($line->pricing_snapshot, true);
        $snapshot['tax_minor'] = 100;
        $snapshot['total_minor'] += 100;
        DB::table('sales_order_lines')->where('id', $line->id)->update(['pricing_snapshot' => json_encode($snapshot)]);
        $this->postJson("/sales/orders/{$order}/confirm")->assertOk();

        $taxes = [];
        foreach (['1', '1', '1'] as $quantity) {
            $invoice = $this->postJson("/sales/orders/{$order}/invoice", [
                'posting_key' => (string) Str::uuid(), 'lines' => [['sales_order_line_id' => $line->id, 'quantity' => $quantity]],
            ])->assertCreated()->json('data.sales_invoice_id');
            $taxes[] = (int) DB::table('sales_invoice_lines')->where('sales_invoice_id', $invoice)->value('tax_minor');
        }
        $this->assertSame([33, 33, 34], $taxes);
        $this->assertSame(1350100, (int) DB::table('sales_invoices')->where('sales_order_id', $order)->sum('total_minor'));
        $this->postJson("/sales/orders/{$order}/invoice", [
            'posting_key' => (string) Str::uuid(), 'lines' => [['sales_order_line_id' => $line->id, 'quantity' => '1']],
        ])->assertConflict()->assertJsonPath('code', 'invoice_quantity_exceeded');
    }

    public function test_at11_location_scope_and_draft_cancellation(): void
    {
        $f = $this->shop();
        $branch = DB::table('locations')->insertGetId(['code' => 'KDY', 'name' => 'Kandy branch', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($f['manager'])->postJson('/sales/orders', [
            'location_id' => $branch, 'customer_id' => $f['business'], 'order_date' => now()->toDateString(),
            'lines' => [['item_variant_id' => $f['mouse'], 'quantity' => '1']],
        ])->assertForbidden();

        $order = $this->postJson('/sales/orders', [
            'location_id' => $f['location'], 'customer_id' => $f['individual'], 'order_date' => now()->toDateString(),
            'lines' => [['item_variant_id' => $f['mouse'], 'quantity' => '2']],
        ])->assertCreated()->json('data.sales_order_id');
        $this->postJson("/sales/orders/{$order}/cancel", ['reason' => 'Duplicate order'])->assertOk();
        $this->assertDatabaseHas('sales_orders', ['id' => $order, 'status' => 'cancelled']);
        $this->postJson("/sales/orders/{$order}/confirm")->assertConflict();

        // Form posts redirect with readable errors instead of a raw 409.
        $this->post('/sales/orders', ['location_id' => $f['location'], 'customer_id' => $f['business'], 'order_date' => now()->toDateString(), 'lines' => [['item_variant_id' => '', 'quantity' => '']]])
            ->assertSessionHasErrors('lines');
        $this->get('/sales/orders/create?customer_id='.$f['business'])->assertOk()->assertSee('Warehouse');
    }
}
