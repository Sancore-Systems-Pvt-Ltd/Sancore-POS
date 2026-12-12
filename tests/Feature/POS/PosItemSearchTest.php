<?php

namespace Tests\Feature\POS;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Acceptance\Concerns\ComputerShopFixture;
use Tests\Support\DemoCatalogueSeeder;
use Tests\TestCase;

/** FR-POS-01: the counter item picker and live search. */
final class PosItemSearchTest extends TestCase
{
    use ComputerShopFixture;
    use RefreshDatabase;

    public function test_picker_lists_items_with_stock_at_the_register_location(): void
    {
        $f = $this->shop();
        $response = $this->actingAs($f['cashier'])->getJson('/pos/items?register_id='.$f['register'])->assertOk();

        $items = collect($response->json('data'))->keyBy('sku');
        $this->assertSame(['KBD-USB', 'LAP-14', 'MSE-WL'], $items->keys()->sort()->values()->all());
        $this->assertSame('20.000000', $items['MSE-WL']['availability'][(string) $f['register']]);
        $this->assertSame(150000, $items['MSE-WL']['sales_price_minor']);
        $this->assertCount(3, $items['LAP-14']['serials']);
        $this->assertFalse($response->json('meta.has_more'));

        // A completed sale lowers what the picker shows.
        $session = $this->openSession($f['cashier'], $f['register']);
        $this->cashSale($f, $session, $f['mouse'], '2', 300000);
        $mouse = collect($this->actingAs($f['cashier'])->getJson('/pos/items?register_id='.$f['register'].'&q=MSE-WL')->json('data'))->first();
        $this->assertSame('18.000000', $mouse['availability'][(string) $f['register']]);
    }

    public function test_live_search_matches_words_codes_barcodes_and_serials(): void
    {
        $f = $this->shop();
        DB::table('item_identifiers')->insert([
            'item_variant_id' => $f['keyboard'], 'type' => 'barcode', 'value' => '4006381333931', 'normalized_value' => '4006381333931',
            'active_lookup_key' => 'barcode:4006381333931', 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $search = fn (string $term): array => collect($this->actingAs($f['cashier'])
            ->getJson('/pos/items?'.http_build_query(['register_id' => $f['register'], 'q' => $term]))->assertOk()->json('data'))
            ->pluck('sku')->all();

        $this->assertSame(['MSE-WL'], $search('wire'));
        $this->assertSame(['MSE-WL'], $search('mouse wireless'));
        $this->assertSame(['KBD-USB'], $search('kbd'));
        $this->assertSame(['KBD-USB'], $search('4006381333931'));
        $this->assertSame(['LAP-14'], $search('lap-sn-002'));
        $this->assertSame([], $search('printer'));
        $this->assertSame([], $search('100%_'));
    }

    public function test_category_filter_includes_subcategories_and_stock_filter_hides_empty_items(): void
    {
        $f = $this->shop();
        $this->seed(DemoCatalogueSeeder::class);
        $peripherals = (int) DB::table('categories')->where('name', 'Peripherals')->whereNull('parent_id')->value('id');
        $printing = (int) DB::table('categories')->where('name', 'Printing')->whereNull('parent_id')->value('id');

        $skus = fn (array $query): array => collect($this->actingAs($f['cashier'])
            ->getJson('/pos/items?'.http_build_query(['register_id' => $f['register'], 'limit' => 60] + $query))->assertOk()->json('data'))
            ->pluck('sku')->all();

        $underPeripherals = $skus(['category_id' => $peripherals]);
        $this->assertContains('MSE-WL', $underPeripherals);
        $this->assertContains('KBD-LOG-K120', $underPeripherals);
        $this->assertNotContains('PRN-EPS-L3250', $underPeripherals);
        $this->assertContains('PRN-EPS-L3250', $skus(['category_id' => $printing]));

        // Out-of-stock items are listed last, and hidden when only stocked items are asked for.
        $all = $skus([]);
        $this->assertGreaterThan(array_search('MSE-WL', $all, true), array_search('CHG-LEN-65W', $all, true));
        $this->assertNotContains('CHG-LEN-65W', $skus(['in_stock' => 1]));

        // The bootstrap offers the top-level categories that hold items, with counts.
        $this->actingAs($f['cashier'])->get('/pos')->assertOk()->assertSee('Peripherals');

        // Paging reports that more items exist.
        $this->assertTrue($this->actingAs($f['cashier'])->getJson('/pos/items?register_id='.$f['register'].'&limit=5')->json('meta.has_more'));
    }

    public function test_only_staff_of_the_register_can_browse_it(): void
    {
        $f = $this->shop();
        $this->actingAs($f['cashier'])->getJson('/pos/items?register_id='.$f['register2'])->assertNotFound();
        $this->actingAs($f['cashier'])->getJson('/pos/items')->assertUnprocessable();
        $this->actingAs($f['auditor'])->getJson('/pos/items?register_id='.$f['register'])->assertForbidden();
    }
}
