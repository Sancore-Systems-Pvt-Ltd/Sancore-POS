<?php

namespace Tests\Feature\Perf;

use App\Domain\Identity\Enums\RoleCode;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Acceptance\Concerns\ComputerShopFixture;
use Tests\TestCase;

/**
 * AT-21 capacity benchmark (NFR-01 to NFR-03). Opt-in only: it rebuilds a dedicated database whose name contains
 * "bench", loads 25,000 active SKUs, five registers and posted sales history, then times real requests through the
 * HTTP kernel (routing, middleware, authorization, validation and JSON) and writes p95 results to
 * storage/app/capacity-benchmark.json. It runs in one process, so it excludes network latency and concurrency.
 *
 *   $env:POS_CAPACITY_BENCHMARK = '1'; $env:DB_DATABASE = 'sancore_pos_bench'
 *   php artisan test --filter=CapacityBenchmarkTest
 *
 * Optional: POS_CAPACITY_SKUS (25000), POS_CAPACITY_HISTORY_SALES (200 sales of 50 lines), POS_CAPACITY_ITERATIONS (100),
 * POS_CAPACITY_RESEED=1 to rebuild the dataset.
 */
final class CapacityBenchmarkTest extends TestCase
{
    use ComputerShopFixture;

    private const LINES_PER_SALE = 50;

    private const WORDS = ['Ultra', 'Pro', 'Max', 'Lite', 'Plus', 'Wireless', 'Compact', 'Gaming', 'Office', 'Smart',
        'Portable', 'Silent', 'Rapid', 'Classic', 'Edge', 'Prime', 'Core', 'Nano', 'Turbo', 'Fusion'];

    private const BRANDS = ['Logitech', 'HP', 'Dell', 'Lenovo', 'ASUS', 'Samsung', 'Kingston', 'SanDisk', 'TP-Link', 'Epson',
        'Canon', 'Seagate', 'WD', 'Acer', 'MSI', 'Redragon', 'JBL', 'Creative', 'Intel', 'AMD'];

    private const PRODUCTS = ['Mouse', 'Keyboard', 'Monitor', 'SSD', 'Router', 'Switch', 'Cable', 'Charger', 'Headset', 'Speaker',
        'Webcam', 'Printer', 'Toner', 'Flash Drive', 'Memory Card', 'Laptop Bag', 'UPS', 'Adapter', 'Hub', 'Docking Station'];

    public function test_at21_capacity_benchmark(): void
    {
        if (getenv('POS_CAPACITY_BENCHMARK') !== '1') {
            $this->markTestSkipped('Set POS_CAPACITY_BENCHMARK=1 and a *bench* DB_DATABASE to run the AT-21 capacity benchmark.');
        }
        $database = (string) DB::connection()->getDatabaseName();
        $this->assertStringContainsString('bench', $database, 'The capacity benchmark rebuilds its database; use a dedicated *bench* schema.');

        $skus = (int) (getenv('POS_CAPACITY_SKUS') ?: 25000);
        $historySales = (int) (getenv('POS_CAPACITY_HISTORY_SALES') ?: 200);
        $iterations = (int) (getenv('POS_CAPACITY_ITERATIONS') ?: 100);
        $seedSeconds = null;
        if (getenv('POS_CAPACITY_RESEED') === '1' || ! Schema::hasTable('pos_capacity_benchmark') || DB::table('pos_capacity_benchmark')->doesntExist()) {
            $started = hrtime(true);
            $this->seedDataset($skus, $historySales);
            $seedSeconds = round((hrtime(true) - $started) / 1e9, 1);
        }
        $f = json_decode((string) DB::table('pos_capacity_benchmark')->value('fixture'), true, flags: JSON_THROW_ON_ERROR);
        $cashier = User::findOrFail($f['cashier']);
        $admin = User::findOrFail($f['admin']);
        $session = (int) $f['session'];
        $variants = DB::table('item_variants')->where('sku', 'like', 'CAP-%')->pluck('id')->all();
        $barcodes = DB::table('item_identifiers')->whereIn('item_variant_id', array_slice($variants, 0, 5000))->pluck('value')->all();
        mt_srand(21);

        $results = [];
        $results['pos_page_load'] = $this->measure($iterations, fn () => $this->actingAs($cashier)->withoutVite()->get('/pos')->assertOk());
        $results['item_lookup_scan'] = $this->measure($iterations, fn () => $this->actingAs($cashier)
            ->getJson('/pos/items/lookup?'.http_build_query(['register_id' => $f['register'], 'code' => $barcodes[array_rand($barcodes)]]))
            ->assertOk()->assertJsonCount(1, 'data'));
        $results['item_search_live'] = $this->measure($iterations, fn () => $this->actingAs($cashier)
            ->getJson('/pos/items?'.http_build_query(['register_id' => $f['register'], 'q' => self::WORDS[array_rand(self::WORDS)].' '.self::PRODUCTS[array_rand(self::PRODUCTS)], 'limit' => 8]))
            ->assertOk());
        $results['item_picker_grid'] = $this->measure($iterations, fn () => $this->actingAs($cashier)
            ->getJson('/pos/items?'.http_build_query(['register_id' => $f['register'], 'limit' => 24]))->assertOk());
        $results['sale_post_50_lines'] = $this->measure($iterations, fn () => $this->postSale($cashier, $f, $session, $variants));

        $month = ['from' => now()->startOfMonth()->toDateString(), 'to' => now()->toDateString()];
        $results['dashboard'] = $this->measure($iterations, fn () => $this->actingAs($admin)->withoutVite()->get('/')->assertOk());
        foreach ([
            'report_sales_summary_month' => '/reports/sales?'.http_build_query($month),
            'report_sales_analysis_month' => '/reports/analysis/sales?'.http_build_query($month),
            'report_invoice_register' => '/reports/invoices?'.http_build_query(['as_of' => $month['to']]),
            'report_gross_profit_month' => '/reports/gross-profit?'.http_build_query($month),
            'report_stock_summary' => '/reports/stock',
            'report_fifo_valuation' => '/reports/inventory?'.http_build_query(['as_of' => $month['to']]),
        ] as $name => $path) {
            $results[$name] = $this->measure(max(10, intdiv($iterations, 5)), fn () => $this->actingAs($admin)->getJson($path)->assertOk());
        }

        $report = [
            'generated_at' => now()->toIso8601String(),
            'commit' => trim((string) @shell_exec('git rev-parse --short HEAD')),
            'database' => $database, 'db_version' => DB::selectOne('select version() as v')->v,
            'php' => PHP_VERSION, 'os' => php_uname('s').' '.php_uname('r'),
            'dataset' => [
                'active_skus' => DB::table('item_variants')->where('active', true)->count(),
                'registers' => DB::table('registers')->where('active', true)->count(),
                'posted_invoices' => DB::table('sales_invoices')->count(),
                'invoice_lines' => DB::table('sales_invoice_lines')->count(),
                'stock_movements' => DB::table('stock_movements')->count(),
                'seed_seconds' => $seedSeconds,
            ],
            'iterations' => $iterations,
            'targets_ms' => ['item_lookup' => 1000, 'sale_post_50_lines' => 2000, 'dashboard_and_reports' => 5000],
            'results_ms' => $results,
        ];
        file_put_contents(storage_path('app/capacity-benchmark.json'), json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        fwrite(STDOUT, PHP_EOL.json_encode($report, JSON_PRETTY_PRINT).PHP_EOL);

        $this->assertLessThan(1000, $results['item_lookup_scan']['p95'], 'NFR-01 item lookup p95');
        $this->assertLessThan(1000, $results['item_search_live']['p95'], 'NFR-01 item search p95');
        $this->assertLessThan(2000, $results['sale_post_50_lines']['p95'], 'NFR-02 50-line sale p95');
        foreach ($results as $name => $result) {
            if ($name === 'dashboard' || str_starts_with($name, 'report_')) {
                $this->assertLessThan(5000, $result['p95'], "NFR-03 {$name} p95");
            }
        }
    }

    /** @return array{runs: int, p50: float, p95: float, max: float} */
    private function measure(int $runs, callable $call): array
    {
        for ($i = 0; $i < 3; $i++) {
            $call();
        }
        $times = [];
        for ($i = 0; $i < $runs; $i++) {
            $started = hrtime(true);
            $call();
            $times[] = (hrtime(true) - $started) / 1e6;
        }
        sort($times);
        $at = fn (float $q): float => round($times[(int) max(0, ceil($q * $runs) - 1)], 1);

        return ['runs' => $runs, 'p50' => $at(0.50), 'p95' => $at(0.95), 'max' => round(end($times), 1)];
    }

    private function postSale(User $cashier, array $f, int $session, array $variants): void
    {
        $picked = array_map(fn ($key) => $variants[$key], (array) array_rand($variants, self::LINES_PER_SALE));
        $prices = DB::table('item_variants')->whereIn('id', $picked)->pluck('sales_price_minor', 'id');
        $lines = [];
        $total = 0;
        foreach ($picked as $variant) {
            $quantity = mt_rand(1, 3);
            $lines[] = ['item_variant_id' => $variant, 'quantity' => (string) $quantity];
            $total += $quantity * (int) $prices[$variant];
        }
        $this->actingAs($cashier)->postJson('/pos/complete', [
            'request_key' => (string) Str::uuid(), 'register_id' => $f['register'], 'cash_session_id' => $session,
            'lines' => $lines, 'tenders' => [['tender_id' => $f['cash'], 'amount_minor' => $total, 'tendered_minor' => $total]],
        ])->assertOk();
    }

    private function seedDataset(int $skus, int $historySales): void
    {
        Artisan::call('migrate:fresh', ['--force' => true]);
        $shop = $this->shop();
        $location = (int) $shop['location'];

        // Five registers (RS 11.4): the fixture has two.
        foreach ([3, 4, 5] as $number) {
            $register = DB::table('registers')->insertGetId(['location_id' => $location, 'code' => "R{$number}", 'name' => "Front counter {$number}",
                'active' => true, 'created_at' => now(), 'updated_at' => now()]);
            $cashier = $this->shopUser(RoleCode::Cashier);
            DB::table('location_staff')->insert(['location_id' => $location, 'user_id' => $cashier->id]);
            DB::table('register_staff')->insert(['register_id' => $register, 'location_id' => $location, 'user_id' => $cashier->id]);
        }

        $parent = DB::table('categories')->insertGetId(['name' => 'Capacity', 'normalized_name' => 'capacity', 'root_name_key' => 'capacity',
            'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $categories = [];
        foreach (self::PRODUCTS as $product) {
            $categories[] = DB::table('categories')->insertGetId(['parent_id' => $parent, 'name' => $product.'s',
                'normalized_name' => mb_strtolower($product.'s'), 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        $brands = [];
        foreach (self::BRANDS as $brand) {
            $brands[] = DB::table('brands')->where('normalized_name', mb_strtolower($brand))->value('id')
                ?? DB::table('brands')->insertGetId(['name' => $brand, 'normalized_name' => mb_strtolower($brand), 'active' => true,
                    'created_at' => now(), 'updated_at' => now()]);
        }
        $unit = DB::table('units')->value('id');
        $priceList = DB::table('pricing_settings')->where('id', 1)->value('default_price_list_id');
        $poster = $shop['manager']->id;
        $now = now();

        mt_srand(2026);
        $remaining = max(0, $skus - DB::table('item_variants')->where('active', true)->count());
        for ($offset = 0; $offset < $remaining; $offset += 1000) {
            $count = min(1000, $remaining - $offset);
            $items = [];
            $meta = [];
            for ($i = 0; $i < $count; $i++) {
                $n = $offset + $i + 1;
                $p = mt_rand(0, count(self::PRODUCTS) - 1);
                $b = mt_rand(0, count(self::BRANDS) - 1);
                $name = self::BRANDS[$b].' '.self::WORDS[mt_rand(0, count(self::WORDS) - 1)].' '.self::PRODUCTS[$p].' '.sprintf('%05d', $n);
                $price = mt_rand(5, 5000) * 100;
                $meta[] = ['sku' => sprintf('CAP-%05d', $n), 'name' => $name, 'price' => $price, 'cost' => intdiv($price * 7, 10)];
                $items[] = ['type' => 'goods', 'name' => $name, 'category_id' => $categories[$p], 'brand_id' => $brands[$b], 'unit_id' => $unit,
                    'default_sales_price_minor' => $price, 'default_purchase_price_minor' => intdiv($price * 7, 10), 'default_tax_code' => 'NO_TAX',
                    'default_tracking_mode' => 'quantity', 'default_reorder_level' => 5, 'returnable' => true, 'active' => true,
                    'created_at' => $now, 'updated_at' => $now];
            }
            DB::table('items')->insert($items);
            $itemIds = DB::table('items')->whereIn('name', array_column($meta, 'name'))->pluck('id', 'name');
            DB::table('item_variants')->insert(array_map(fn ($m) => ['item_id' => $itemIds[$m['name']], 'sku' => $m['sku'],
                'combination_key' => hash('sha256', $m['sku']), 'sales_price_minor' => $m['price'], 'purchase_price_minor' => $m['cost'],
                'tax_code' => 'NO_TAX', 'tracking_mode' => 'quantity', 'reorder_level' => 5, 'returnable' => true, 'is_default' => true,
                'active' => true, 'created_at' => $now, 'updated_at' => $now], $meta));
            $variantIds = DB::table('item_variants')->whereIn('sku', array_column($meta, 'sku'))->pluck('id', 'sku');
            DB::table('price_entries')->insert(array_map(fn ($m) => ['price_list_id' => $priceList, 'item_variant_id' => $variantIds[$m['sku']],
                'unit_price_minor' => $m['price'], 'tax_basis' => 'exclusive', 'effective_from' => '2026-01-01', 'active' => true,
                'created_at' => $now, 'updated_at' => $now], $meta));
            DB::table('item_identifiers')->insert(array_map(fn ($m) => ['item_variant_id' => $variantIds[$m['sku']], 'type' => 'barcode',
                'value' => '479'.substr($m['sku'], 4).'0000', 'normalized_value' => '479'.substr($m['sku'], 4).'0000',
                'active_lookup_key' => 'barcode:479'.substr($m['sku'], 4).'0000', 'active' => true, 'created_at' => $now, 'updated_at' => $now], $meta));
            DB::table('opening_stock')->insert(array_map(fn ($m) => ['location_id' => $location, 'item_variant_id' => $variantIds[$m['sku']],
                'sku' => $m['sku'], 'name' => $m['name'], 'quantity' => 100000, 'available_quantity' => 100000, 'unit_cost_minor' => $m['cost'],
                'selling_price_minor' => $m['price'], 'inventory_start_date' => '2026-01-01', 'currency' => 'LKR', 'valuation_method' => 'fifo',
                'posted_by' => $poster, 'posted_at' => $now], $meta));
            $openings = DB::table('opening_stock')->whereIn('sku', array_column($meta, 'sku'))->get(['id', 'item_variant_id', 'unit_cost_minor']);
            DB::table('inventory_opening_cost_layers')->insert($openings->map(fn ($o) => ['opening_stock_id' => $o->id, 'location_id' => $location,
                'item_variant_id' => $o->item_variant_id, 'received_quantity' => '100000.000000', 'remaining_quantity' => '100000.000000',
                'unit_cost_minor' => $o->unit_cost_minor, 'effective_date' => '2026-01-01', 'created_at' => $now, 'updated_at' => $now])->all());
        }

        $session = $this->openSession($shop['cashier'], $shop['register'], 500000);
        $variants = DB::table('item_variants')->where('sku', 'like', 'CAP-%')->pluck('id')->all();
        $fixture = ['cashier' => $shop['cashier']->id, 'admin' => $this->shopUser(RoleCode::Administrator)->id, 'register' => $shop['register'],
            'cash' => $shop['cash'], 'session' => $session];
        for ($sale = 0; $sale < $historySales; $sale++) {
            $this->postSale($shop['cashier'], $fixture, $session, $variants);
        }

        DB::statement('CREATE TABLE IF NOT EXISTS pos_capacity_benchmark (fixture TEXT NOT NULL)');
        DB::table('pos_capacity_benchmark')->delete();
        DB::table('pos_capacity_benchmark')->insert(['fixture' => json_encode($fixture, JSON_THROW_ON_ERROR)]);
    }
}
