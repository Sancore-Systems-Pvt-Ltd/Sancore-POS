<?php

namespace Tests\Feature\Purchasing;

use App\Domain\Identity\Enums\RoleCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PurchaseReceivingTest extends TestCase
{
    use RefreshDatabase;

    public function test_order_can_be_issued_and_fulfilled_by_multiple_classified_receipts(): void
    {
        [$purchasing, $inventory, $location, $supplier, $variant] = $this->foundation();
        $order = $this->actingAs($purchasing)->postJson('/purchasing/orders', [
            'supplier_id' => $supplier, 'destination_location_id' => $location,
            'order_date' => '2026-12-03', 'expected_date' => '2026-12-10',
            'lines' => [['item_variant_id' => $variant, 'quantity' => '8', 'unit_rate_minor' => 500]],
        ])->assertCreated()->json('data.purchase_order_id');

        $this->patchJson("/purchasing/orders/{$order}", [
            'supplier_id' => $supplier, 'destination_location_id' => $location,
            'order_date' => '2026-12-03', 'expected_date' => '2026-12-10',
            'lines' => [['item_variant_id' => $variant, 'quantity' => '10', 'unit_rate_minor' => 500]],
        ])->assertOk();

        $this->assertDatabaseHas('purchase_orders', [
            'id' => $order, 'status' => 'draft', 'subtotal_minor' => 5000, 'total_minor' => 5000,
        ]);
        $this->postJson("/purchasing/orders/{$order}/issue")->assertOk()->assertJsonPath('data.number', 'PO-MAIN-000001');
        $line = DB::table('purchase_order_lines')->where('purchase_order_id', $order)->value('id');

        $first = $this->actingAs($inventory)->postJson('/purchasing/receipts', [
            'purchase_order_id' => $order, 'receipt_date' => '2026-12-04',
            'lines' => [[
                'purchase_order_line_id' => $line, 'sellable_quantity' => '4',
                'quarantined_quantity' => '0', 'damaged_quantity' => '0', 'rejected_quantity' => '1', 'shortage_quantity' => '0',
            ]],
        ])->assertCreated()->json('data.goods_receipt_id');
        $this->postJson("/purchasing/receipts/{$first}/post", ['posting_key' => 'post-first'])->assertOk();
        $this->postJson("/purchasing/receipts/{$first}/post", ['posting_key' => 'post-first'])->assertOk();
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseHas('purchase_orders', ['id' => $order, 'status' => 'partially_received']);

        $second = $this->postJson('/purchasing/receipts', [
            'purchase_order_id' => $order, 'receipt_date' => '2026-12-05',
            'lines' => [[
                'purchase_order_line_id' => $line, 'sellable_quantity' => '4',
                'quarantined_quantity' => '1', 'damaged_quantity' => '1', 'rejected_quantity' => '0', 'shortage_quantity' => '0',
            ]],
        ])->assertCreated()->json('data.goods_receipt_id');
        $this->postJson("/purchasing/receipts/{$second}/post", ['posting_key' => 'post-second'])->assertOk();

        $this->assertDatabaseHas('purchase_orders', ['id' => $order, 'status' => 'received']);
        $this->assertDatabaseHas('purchase_order_lines', ['id' => $line, 'received_quantity' => '10.000000']);
        $this->assertDatabaseHas('stock_movements', ['source_id' => $second, 'condition' => 'quarantined', 'quantity' => '1.000000']);
        $this->assertDatabaseHas('stock_movements', ['source_id' => $second, 'condition' => 'damaged', 'quantity' => '1.000000']);
        $this->assertDatabaseHas('inventory_cost_layers', ['goods_receipt_line_id' => DB::table('goods_receipt_lines')->where('goods_receipt_id', $second)->value('id'), 'provisional' => true]);
        $this->withoutVite()->get('/purchasing')->assertOk()->assertSee('Purchase orders and receiving')->assertSee('PO-MAIN-000001');
    }

    public function test_over_receipt_is_blocked_until_a_different_manager_approves_it(): void
    {
        [$purchasing, $inventory, $location, $supplier, $variant] = $this->foundation();
        $manager = $this->userWithRole(RoleCode::StoreManager);
        $order = $this->actingAs($purchasing)->postJson('/purchasing/orders', [
            'supplier_id' => $supplier, 'destination_location_id' => $location, 'order_date' => '2026-12-03',
            'lines' => [['item_variant_id' => $variant, 'quantity' => '2', 'unit_rate_minor' => 500]],
        ])->json('data.purchase_order_id');
        $this->postJson("/purchasing/orders/{$order}/issue")->assertOk();
        $orderLine = DB::table('purchase_order_lines')->where('purchase_order_id', $order)->value('id');
        $receipt = $this->actingAs($inventory)->postJson('/purchasing/receipts', [
            'purchase_order_id' => $order, 'receipt_date' => '2026-12-04',
            'lines' => [[
                'purchase_order_line_id' => $orderLine, 'sellable_quantity' => '3', 'overage_reason' => 'Supplier packed one extra',
            ]],
        ])->assertCreated()->json('data.goods_receipt_id');
        $receiptLine = DB::table('goods_receipt_lines')->where('goods_receipt_id', $receipt)->value('id');
        $this->postJson("/purchasing/receipts/{$receipt}/post", ['posting_key' => 'before-approval'])
            ->assertConflict()->assertJsonPath('code', 'over_receipt_approval_required');
        $this->postJson("/purchasing/receipt-lines/{$receiptLine}/approve-overage")
            ->assertForbidden();
        $this->actingAs($manager)->postJson("/purchasing/receipt-lines/{$receiptLine}/approve-overage")->assertOk();
        $this->actingAs($inventory)->postJson("/purchasing/receipts/{$receipt}/post", ['posting_key' => 'after-approval'])->assertOk();
        $this->assertDatabaseHas('receipt_overage_approvals', ['goods_receipt_line_id' => $receiptLine, 'status' => 'approved', 'approved_by' => $manager->id]);
    }

    public function test_serialized_receipt_posts_traceable_holdings_and_reversal_checks_cost_consumption(): void
    {
        [$purchasing, $inventory, $location, $supplier, $variant] = $this->foundation('serialized');
        $manager = $this->userWithRole(RoleCode::StoreManager);
        $receipt = $this->actingAs($inventory)->postJson('/purchasing/receipts', [
            'supplier_id' => $supplier, 'destination_location_id' => $location,
            'receipt_date' => '2026-12-03', 'standalone_reason' => 'Urgent replenishment before PO',
            'lines' => [[
                'item_variant_id' => $variant, 'unit_cost_minor' => 750, 'sellable_quantity' => '1', 'quarantined_quantity' => '1',
                'serials' => [['serial' => 'SN-001', 'condition' => 'sellable'], ['serial' => 'sn-002', 'condition' => 'quarantined']],
            ]],
        ])->assertCreated()->json('data.goods_receipt_id');
        $this->postJson("/purchasing/receipts/{$receipt}/post", ['posting_key' => 'serial-post'])->assertOk();
        $this->assertDatabaseHas('stock_serial_holdings', ['normalized_serial' => 'SN-001', 'active' => true, 'condition' => 'sellable']);
        $this->assertDatabaseHas('stock_serial_events', ['event' => 'received']);

        $line = DB::table('goods_receipt_lines')->where('goods_receipt_id', $receipt)->value('id');
        DB::table('inventory_cost_layers')->where('goods_receipt_line_id', $line)->update(['remaining_quantity' => '1.000000']);
        $this->actingAs($manager)->postJson("/purchasing/receipts/{$receipt}/reverse", [
            'reason' => 'Incorrect delivery', 'reversal_key' => 'reverse-blocked',
        ])->assertConflict()->assertJsonPath('code', 'receipt_cost_consumed');
        DB::table('inventory_cost_layers')->where('goods_receipt_line_id', $line)->update(['remaining_quantity' => '2.000000']);
        $this->postJson("/purchasing/receipts/{$receipt}/reverse", [
            'reason' => 'Incorrect delivery', 'reversal_key' => 'reverse-ok',
        ])->assertOk();
        $this->assertDatabaseHas('goods_receipts', ['id' => $receipt, 'status' => 'reversed']);
        $this->assertDatabaseHas('stock_serial_holdings', ['normalized_serial' => 'SN-001', 'active' => false, 'active_lookup_key' => null]);
        $this->assertDatabaseHas('stock_movements', ['source_type' => 'goods_receipt_reversal', 'condition' => 'sellable', 'quantity' => '-1.000000']);
    }

    public function test_purchase_order_attachments_are_private_and_downloadable_by_authorized_staff(): void
    {
        Storage::fake('local');
        [$purchasing, , $location, $supplier, $variant] = $this->foundation();
        $order = $this->actingAs($purchasing)->postJson('/purchasing/orders', [
            'supplier_id' => $supplier, 'destination_location_id' => $location, 'order_date' => '2026-12-03',
            'lines' => [['item_variant_id' => $variant, 'quantity' => '1', 'unit_rate_minor' => 500]],
        ])->json('data.purchase_order_id');

        $attachment = $this->post('/purchasing/orders/'.$order.'/attachments', [
            'attachment' => UploadedFile::fake()->create('supplier-quote.pdf', 100, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.attachment_id');
        $record = DB::table('purchase_order_attachments')->where('id', $attachment)->first();
        Storage::disk('local')->assertExists($record->path);
        $this->get("/purchasing/attachments/{$attachment}")->assertOk()
            ->assertHeader('content-disposition', 'attachment; filename=supplier-quote.pdf');
    }

    private function foundation(string $tracking = 'quantity'): array
    {
        DB::table('business_settings')->where('id', 1)->update(['currency' => 'LKR']);
        $location = DB::table('locations')->insertGetId([
            'code' => 'MAIN', 'name' => 'Main Warehouse', 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $supplier = DB::table('suppliers')->insertGetId([
            'code' => 'SUP-1', 'name' => 'Tea Supplier', 'payment_terms_days' => 30, 'active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $item = DB::table('items')->insertGetId([
            'type' => 'goods', 'name' => 'Test Tea', 'category_id' => DB::table('categories')->value('id'),
            'unit_id' => DB::table('units')->value('id'), 'default_sales_price_minor' => 1000,
            'default_purchase_price_minor' => 500, 'default_tax_code' => 'NO_TAX', 'default_tracking_mode' => $tracking,
            'returnable' => true, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $variant = DB::table('item_variants')->insertGetId([
            'item_id' => $item, 'sku' => 'PUR-'.Str::upper(Str::random(6)), 'combination_key' => hash('sha256', 'default'),
            'sales_price_minor' => 1000, 'purchase_price_minor' => 500, 'tax_code' => 'NO_TAX',
            'tracking_mode' => $tracking, 'returnable' => true, 'is_default' => true, 'active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$this->userWithRole(RoleCode::PurchasingOfficer), $this->userWithRole(RoleCode::InventoryOfficer), $location, $supplier, $variant];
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
}
