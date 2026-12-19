<?php

namespace Tests\Feature\Perf;

use App\Domain\Inventory\Services\InventoryLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Acceptance\Concerns\ComputerShopFixture;
use Tests\TestCase;

/** NFR-03: the grouped balance read used by the stock summary and dashboard matches the per-item ledger exactly. */
final class InventoryBalancesTest extends TestCase
{
    use ComputerShopFixture;
    use RefreshDatabase;

    public function test_grouped_balances_match_per_item_balances_and_reservations(): void
    {
        $f = $this->shop();
        $session = $this->openSession($f['cashier'], $f['register']);
        $this->cashSale($f, $session, $f['mouse'], '2', 300000);
        DB::table('stock_movements')->insert([
            'location_id' => $f['location'], 'item_variant_id' => $f['keyboard'], 'quantity' => '-1.250000', 'condition' => 'sellable',
            'movement_kind' => 'adjustment', 'source_type' => 'test', 'source_id' => 1, 'source_line_id' => 1,
            'effective_date' => now()->toDateString(), 'created_at' => now(),
        ] + $this->movementDefaults());
        DB::table('stock_movements')->insert([
            'location_id' => $f['location'], 'item_variant_id' => $f['keyboard'], 'quantity' => '1.250000', 'condition' => 'quarantined',
            'movement_kind' => 'adjustment', 'source_type' => 'test', 'source_id' => 1, 'source_line_id' => 2,
            'effective_date' => now()->toDateString(), 'created_at' => now(),
        ] + $this->movementDefaults());

        $ledger = app(InventoryLedger::class);
        $balances = $ledger->balances([$f['location']]);
        $variants = DB::table('item_variants')->pluck('id');
        foreach ($variants as $variant) {
            $expected = [
                'sellable' => $ledger->balance($f['location'], $variant, 'sellable'),
                'quarantined' => $ledger->balance($f['location'], $variant, 'quarantined'),
                'damaged' => $ledger->balance($f['location'], $variant, 'damaged'),
                'reserved' => $ledger->reserved($f['location'], $variant),
            ];
            $actual = $balances[$f['location'].':'.$variant] ?? ['sellable' => 0, 'quarantined' => 0, 'damaged' => 0, 'reserved' => 0];
            $this->assertSame($expected, $actual, "variant {$variant}");
        }
        $this->assertSame(18 * 1000000, $balances[$f['location'].':'.$f['mouse']]['sellable']);
        $this->assertSame(1250000, $balances[$f['location'].':'.$f['keyboard']]['quarantined']);
        $this->assertSame([$f['location'].':'.$f['mouse']], array_keys($ledger->balances([$f['location']], [$f['mouse']])));
    }

    /** Columns the movement table requires beyond those set above, read from the schema. */
    private function movementDefaults(): array
    {
        $template = (array) DB::table('stock_movements')->orderBy('id')->first();
        unset($template['id']);
        foreach (['location_id', 'item_variant_id', 'quantity', 'condition', 'movement_kind', 'source_type', 'source_id', 'source_line_id', 'effective_date', 'created_at'] as $set) {
            unset($template[$set]);
        }

        return $template;
    }
}
