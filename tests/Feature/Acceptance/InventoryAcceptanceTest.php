<?php

namespace Tests\Feature\Acceptance;

use App\Domain\Inventory\Services\InventoryLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Acceptance\Concerns\ComputerShopFixture;
use Tests\TestCase;

/** AT-15 (FR-INV-01 to FR-INV-10): balances, counts, serial trace and condition control. */
final class InventoryAcceptanceTest extends TestCase
{
    use ComputerShopFixture;
    use RefreshDatabase;

    public function test_at15_balance_page_separates_conditions_incoming_and_reorder_exceptions(): void
    {
        $f = $this->shop();
        DB::table('item_variants')->where('id', $f['mouse'])->update(['reorder_level' => 25]);
        $order = DB::table('purchase_orders')->insertGetId([
            'number' => 'PO-CMB-AT15', 'supplier_id' => $f['supplier'], 'destination_location_id' => $f['location'],
            'status' => 'issued', 'order_date' => now()->toDateString(), 'terms_days' => 30, 'currency' => 'LKR',
            'subtotal_minor' => 1500000, 'tax_minor' => 0, 'total_minor' => 1500000,
            'created_by' => $f['inventory']->id, 'issued_by' => $f['inventory']->id, 'issued_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('purchase_order_lines')->insert([
            'purchase_order_id' => $order, 'item_variant_id' => $f['keyboard'], 'line_number' => 1,
            'ordered_quantity' => '5.000000', 'received_quantity' => '0.000000', 'cancelled_quantity' => '0.000000',
            'unit_rate_minor' => 300000, 'tax_rate_ppm' => 0, 'subtotal_minor' => 1500000, 'tax_minor' => 0,
            'total_minor' => 1500000, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $page = $this->actingAs($f['inventory'])->get('/inventory?location_id='.$f['location'])->assertOk();
        $page->assertSeeInOrder(['On hand', 'Quarantined', 'Damaged', 'Reserved', 'Available', 'Incoming', 'Reorder level'])
            ->assertSee('MSE-WL')->assertSee('KBD-USB')->assertSee('5')->assertSee('reorder');
        $this->actingAs($f['cashier'])->get('/inventory')->assertForbidden();
    }

    public function test_at15_count_accounts_for_later_movement_posts_once_and_shows_before_after(): void
    {
        $f = $this->shop();
        $count = $this->actingAs($f['inventory'])->postJson('/inventory/counts', [
            'location_id' => $f['location'], 'item_variant_ids' => [$f['mouse']],
        ])->assertCreated()->json('data.stock_count_id');
        $line = (int) DB::table('stock_count_lines')->where('stock_count_id', $count)->value('id');
        $this->postJson('/inventory/condition-movements', [
            'posting_key' => (string) Str::uuid(), 'location_id' => $f['location'], 'item_variant_id' => $f['mouse'],
            'quantity' => '1', 'action' => 'quarantine', 'from_condition' => 'sellable', 'reason' => 'Awaiting inspection',
        ])->assertCreated();
        $this->putJson("/inventory/counts/{$count}", ['lines' => [[
            'stock_count_line_id' => $line, 'counted_quantity' => '18', 'reason' => 'One unit missing from shelf',
        ]]])->assertOk();
        $this->actingAs($f['manager'])->postJson("/inventory/counts/{$count}/approve")->assertOk();
        $this->assertDatabaseHas('stock_count_lines', [
            'id' => $line, 'book_quantity' => '20.000000', 'movement_after_snapshot' => '-1.000000', 'difference_quantity' => '-1.000000',
        ]);
        $postingKey = (string) Str::uuid();
        $this->postJson("/inventory/counts/{$count}/post", ['posting_key' => $postingKey])->assertOk();
        // A retry with the same posting key is safe; any other repeat is refused.
        $this->postJson("/inventory/counts/{$count}/post", ['posting_key' => $postingKey])->assertOk();
        $this->postJson("/inventory/counts/{$count}/post", ['posting_key' => (string) Str::uuid()])
            ->assertConflict()->assertJsonPath('code', 'stock_count_already_posted');
        $this->assertSame(1, DB::table('stock_adjustments')->where('stock_count_line_id', $line)->count());
        $this->assertDatabaseHas('stock_adjustments', ['stock_count_line_id' => $line, 'before_quantity' => '19.000000', 'after_quantity' => '18.000000']);
        $this->assertSame(18 * 1000000, app(InventoryLedger::class)->balance($f['location'], $f['mouse']));
        $this->get("/inventory/counts/{$count}")->assertOk()->assertSee('Later movement')->assertSee('Approved differences');
    }

    public function test_at15_serialized_count_condition_trace_writeoff_approval_and_negative_guards(): void
    {
        $f = $this->shop();
        $count = $this->actingAs($f['inventory'])->postJson('/inventory/counts', [
            'location_id' => $f['location'], 'item_variant_ids' => [$f['laptop']],
        ])->assertCreated()->json('data.stock_count_id');
        $line = (int) DB::table('stock_count_lines')->where('stock_count_id', $count)->value('id');
        $this->putJson("/inventory/counts/{$count}", ['lines' => [[
            'stock_count_line_id' => $line, 'counted_quantity' => '2', 'reason' => 'Serial missing during count',
        ]]])->assertOk();
        $this->actingAs($f['manager'])->postJson("/inventory/counts/{$count}/approve")
            ->assertConflict()->assertJsonPath('code', 'serialized_count_unresolved');
        $this->actingAs($f['inventory'])->putJson("/inventory/counts/{$count}", ['lines' => [[
            'stock_count_line_id' => $line, 'counted_quantity' => '2', 'reason' => 'Serial missing during count',
            'serial_resolution' => [(string) $f['serials']['LAP-SN-001']],
        ]]])->assertOk();
        $this->actingAs($f['manager'])->postJson("/inventory/counts/{$count}/approve")->assertOk();
        $this->postJson("/inventory/counts/{$count}/post")->assertOk();
        $this->assertDatabaseHas('stock_serial_holdings', ['id' => $f['serials']['LAP-SN-001'], 'active' => false]);
        $this->assertDatabaseHas('stock_serial_events', ['stock_serial_holding_id' => $f['serials']['LAP-SN-001'], 'event' => 'count_removed']);

        $change = $this->actingAs($f['manager'])->postJson('/inventory/condition-movements', [
            'posting_key' => (string) Str::uuid(), 'location_id' => $f['location'], 'item_variant_id' => $f['laptop'],
            'quantity' => '1', 'action' => 'quarantine', 'from_condition' => 'sellable', 'reason' => 'Battery inspection',
            'serial_holding_ids' => [$f['serials']['LAP-SN-002']],
        ])->assertCreated()->json('data.stock_condition_change_id');
        $this->assertDatabaseHas('stock_condition_changes', ['id' => $change, 'action' => 'quarantine']);
        $this->assertDatabaseHas('stock_serial_holdings', ['id' => $f['serials']['LAP-SN-002'], 'condition' => 'quarantined', 'active' => true]);
        $this->postJson('/inventory/condition-movements', [
            'posting_key' => (string) Str::uuid(), 'location_id' => $f['location'], 'item_variant_id' => $f['laptop'],
            'quantity' => '1', 'action' => 'write_off', 'from_condition' => 'sellable', 'reason' => 'Irreparable unit',
            'serial_holding_ids' => [$f['serials']['LAP-SN-003']],
        ])->assertConflict()->assertJsonPath('code', 'write_off_approval_required');
        $approval = $this->approve($f['manager'], $f['manager2'], 'inventory.adjustments.post', null, 20000000);
        $writeoff = $this->actingAs($f['manager'])->postJson('/inventory/condition-movements', [
            'posting_key' => (string) Str::uuid(), 'location_id' => $f['location'], 'item_variant_id' => $f['laptop'],
            'quantity' => '1', 'action' => 'write_off', 'from_condition' => 'sellable', 'reason' => 'Irreparable unit',
            'serial_holding_ids' => [$f['serials']['LAP-SN-003']], 'approval_id' => $approval,
        ])->assertCreated()->json('data.stock_condition_change_id');
        $this->assertDatabaseHas('stock_condition_changes', ['id' => $writeoff, 'action' => 'write_off', 'approval_id' => $approval]);
        $this->assertDatabaseHas('stock_serial_events', ['stock_serial_holding_id' => $f['serials']['LAP-SN-003'], 'event' => 'write_off', 'source_id' => $writeoff]);
        $this->postJson('/inventory/condition-movements', [
            'posting_key' => (string) Str::uuid(), 'location_id' => $f['location'], 'item_variant_id' => $f['mouse'],
            'quantity' => '21', 'action' => 'damage', 'from_condition' => 'sellable', 'reason' => 'Impossible move',
        ])->assertConflict()->assertJsonPath('code', 'invalid_condition_move');

        $this->get('/inventory/items/'.$f['laptop'].'?location_id='.$f['location'])->assertOk()->assertSee('Movement history')->assertSee('stock_condition_change');
        $this->get('/inventory/serials/'.$f['serials']['LAP-SN-002'])->assertOk()->assertSee('quarantine')->assertSee('Battery inspection', false);
        $movement = (int) DB::table('stock_movements')->where('source_type', 'stock_condition_change')->where('source_id', $change)->value('id');
        $this->get("/inventory/movements/{$movement}")->assertOk()->assertSee('Source document')->assertSee('quarantine');
    }
}
