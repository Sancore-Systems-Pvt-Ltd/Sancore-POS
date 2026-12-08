<?php

namespace Tests\Feature\Acceptance;

use App\Domain\Costing\Services\InventoryValuation;
use App\Domain\Pricing\Services\PricingCalculator;
use App\Domain\Purchasing\Actions\GoodsReceiptWriter;
use App\Domain\Purchasing\Actions\ReceiptPoster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Acceptance\Concerns\ComputerShopFixture;
use Tests\TestCase;

/**
 * AT-24 supplementary checks from RS 13.3 (the main numerical scenario is
 * ValuationAcceptanceTest::test_rs_13_3_numerical_scenario).
 */
final class NumericalScenarioAcceptanceTest extends TestCase
{
    use ComputerShopFixture;
    use RefreshDatabase;

    public function test_at24_fifo_costing_check_consumes_earliest_layers_first(): void
    {
        $f = $this->shop();
        $item = $this->shopItem($f['location'], 'FIFO-133', 'FIFO pieces', 150000, 100000, 'quantity', 0, $f['manager']);

        // Receive 5 at 1,000 and then 5 at 1,200.
        foreach ([[now()->subDays(2)->toDateString(), 100000], [now()->subDay()->toDateString(), 120000]] as [$date, $cost]) {
            $receipt = app(GoodsReceiptWriter::class)->create($f['inventory'], [
                'supplier_id' => $f['supplier'], 'destination_location_id' => $f['location'], 'receipt_date' => $date,
                'standalone_reason' => 'RS 13.3 costing check',
                'lines' => [['item_variant_id' => $item, 'sellable_quantity' => '5', 'unit_cost_minor' => $cost]],
            ]);
            app(ReceiptPoster::class)->post($f['inventory'], $receipt, (string) Str::uuid());
        }

        // Dispatch 6 through the counter.
        $session = $this->openSession($f['cashier'], $f['register']);
        $sale = $this->cashSale($f, $session, $item, '6', 900000);

        $soldCost = (int) DB::table('inventory_cost_allocations as allocation')
            ->join('sales_fulfillment_lines as line', 'line.id', '=', 'allocation.sales_fulfillment_line_id')
            ->join('sales_fulfillments as fulfillment', 'fulfillment.id', '=', 'line.sales_fulfillment_id')
            ->where('fulfillment.sales_invoice_id', $sale['invoice_id'])
            ->sum('allocation.cost_minor');
        $this->assertSame(620000, $soldCost);

        $remaining = app(InventoryValuation::class)->layers([$f['location']], now()->toDateString(), $item);
        $this->assertSame(480000, $remaining->sum('value_minor'));
    }

    public function test_at24_calculation_check_exclusive_and_inclusive_tax_agree(): void
    {
        DB::table('business_settings')->where('id', 1)->update([
            'currency' => 'LKR', 'max_discount_percent' => 20, 'rounding_increment_minor' => 1,
        ]);
        // Illustrative test-only rate; not a legal default.
        $profile = DB::table('tax_profiles')->insertGetId([
            'code' => 'TEST10', 'name' => 'Test 10%', 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('tax_rates')->insert([
            'tax_profile_id' => $profile, 'rate_ppm' => 100_000, 'effective_from' => '2026-01-01',
            'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $exclusive = $this->taxedVariant('CALC-EX', 150000, 'exclusive', $profile);
        $inclusive = $this->taxedVariant('CALC-IN', 313500, 'inclusive', $profile);
        $calculator = app(PricingCalculator::class);

        // Two items at 1,500 with a 5% discount: base 2,850, tax 285, payable 3,135.
        $sale = $calculator->calculate([
            'effective_date' => now()->toDateString(),
            'lines' => [['line_key' => 'ex', 'item_variant_id' => $exclusive, 'quantity' => '2']],
            'document_discount' => ['method' => 'percentage', 'percentage' => '5'],
            'allow_discount' => true,
        ]);
        $this->assertSame(300000, $sale['subtotal_minor']);
        $this->assertSame(15000, $sale['document_discount_minor']);
        $this->assertSame(28500, $sale['tax_minor']);
        $this->assertSame(313500, $sale['payable_minor']);

        // Treating 3,135 as tax inclusive recovers the same base and tax.
        $included = $calculator->calculate([
            'effective_date' => now()->toDateString(),
            'lines' => [['line_key' => 'in', 'item_variant_id' => $inclusive, 'quantity' => '1']],
        ]);
        $this->assertSame(28500, $included['tax_minor']);
        $this->assertSame(313500, $included['payable_minor']);
        $this->assertSame(285000, $included['payable_minor'] - $included['tax_minor']);
    }

    private function taxedVariant(string $sku, int $price, string $basis, int $profile): int
    {
        $item = DB::table('items')->insertGetId([
            'type' => 'goods', 'name' => $sku, 'category_id' => DB::table('categories')->value('id'),
            'unit_id' => DB::table('units')->value('id'), 'default_sales_price_minor' => $price,
            'default_tracking_mode' => 'quantity', 'returnable' => true, 'active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $variant = DB::table('item_variants')->insertGetId([
            'item_id' => $item, 'sku' => $sku, 'combination_key' => hash('sha256', $sku),
            'sales_price_minor' => $price, 'tracking_mode' => 'quantity', 'returnable' => true,
            'is_default' => true, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('price_entries')->insert([
            'price_list_id' => DB::table('pricing_settings')->where('id', 1)->value('default_price_list_id'),
            'item_variant_id' => $variant, 'unit_price_minor' => $price, 'tax_basis' => $basis,
            'tax_profile_id' => $profile, 'effective_from' => '2026-01-01', 'active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $variant;
    }
}
