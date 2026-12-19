<?php

namespace Tests\Support;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * A fuller computer-shop catalogue for the local demo: a category tree, brands, and about forty items with barcodes,
 * a price and opening stock at the first active location. Safe to run again: existing SKUs, categories and brands
 * are reused, never duplicated. Run after DemoShopSeeder, for example:
 *   DB_DATABASE=sancore_pos_demo php artisan db:seed --class="Tests\Support\DemoCatalogueSeeder"
 */
final class DemoCatalogueSeeder extends Seeder
{
    /** Parent => children. Items attach to a child category. */
    private const CATEGORIES = [
        'Computers' => ['Laptops', 'Desktops', 'Mini PCs'],
        'Peripherals' => ['Mice', 'Keyboards', 'Webcams', 'Headsets & Speakers'],
        'Monitors' => ['Office monitors', 'Gaming monitors'],
        'Storage' => ['SSDs', 'External drives', 'Flash drives & cards'],
        'Networking' => ['Routers', 'Switches', 'Wi-Fi adapters'],
        'Printing' => ['Printers', 'Ink & toner', 'Paper'],
        'Power & cables' => ['UPS', 'Cables & adapters', 'Chargers'],
    ];

    /** [sku, name, category, brand, price LKR, cost LKR, opening quantity, barcode] */
    private const ITEMS = [
        ['LAP-HP-15', 'HP 15s Laptop Core i5 8GB 512GB', 'Laptops', 'HP', 214900, 189000, 6, '8851234500011'],
        ['LAP-LEN-IP3', 'Lenovo IdeaPad Slim 3 Ryzen 5 16GB', 'Laptops', 'Lenovo', 239500, 208000, 4, '8851234500028'],
        ['LAP-ASUS-VB', 'ASUS Vivobook 14 Core i3 8GB', 'Laptops', 'ASUS', 164900, 142000, 3, '8851234500035'],
        ['DSK-DELL-OPT', 'Dell OptiPlex 3000 Tower Core i5', 'Desktops', 'Dell', 198000, 171000, 2, '8851234500042'],
        ['DSK-HP-PRO', 'HP Pro Tower 400 G9 Core i7', 'Desktops', 'HP', 276500, 241000, 0, '8851234500059'],
        ['MPC-INTEL-NUC', 'Intel NUC 13 Pro Mini PC', 'Mini PCs', 'Intel', 182000, 158000, 2, '8851234500066'],
        ['MSE-LOG-M185', 'Logitech M185 Wireless Mouse', 'Mice', 'Logitech', 3950, 2900, 35, '5099206027290'],
        ['MSE-LOG-G102', 'Logitech G102 Lightsync Gaming Mouse', 'Mice', 'Logitech', 6900, 5200, 18, '5099206082862'],
        ['MSE-HP-X200', 'HP X200 Wireless Mouse', 'Mice', 'HP', 3200, 2300, 4, '8851234500073'],
        ['KBD-LOG-K120', 'Logitech K120 USB Keyboard', 'Keyboards', 'Logitech', 2950, 2100, 28, '5099206020529'],
        ['KBD-LOG-MK270', 'Logitech MK270 Wireless Keyboard & Mouse Combo', 'Keyboards', 'Logitech', 8900, 6800, 12, '5099206039286'],
        ['KBD-RDR-K552', 'Redragon K552 Mechanical Keyboard', 'Keyboards', 'Redragon', 12500, 9400, 7, '6950376700111'],
        ['CAM-LOG-C270', 'Logitech C270 HD Webcam', 'Webcams', 'Logitech', 9500, 7300, 9, '5099206064225'],
        ['AUD-JBL-T110', 'JBL Tune 110 Wired Earphones', 'Headsets & Speakers', 'JBL', 3450, 2400, 22, '6925281939846'],
        ['AUD-LOG-H390', 'Logitech H390 USB Headset', 'Headsets & Speakers', 'Logitech', 11900, 9100, 6, '5099206065802'],
        ['AUD-CRT-SPK', 'Creative Pebble 2.0 USB Speakers', 'Headsets & Speakers', 'Creative', 8200, 6100, 5, '5390660193524'],
        ['MON-DELL-24', 'Dell 24" FHD Monitor SE2422H', 'Office monitors', 'Dell', 48500, 41000, 8, '8851234500080'],
        ['MON-SAM-22', 'Samsung 22" LED Monitor LS22C310', 'Office monitors', 'Samsung', 36900, 31000, 5, '8806094800011'],
        ['MON-ASUS-27G', 'ASUS TUF 27" 165Hz Gaming Monitor', 'Gaming monitors', 'ASUS', 94500, 81000, 3, '4711081000123'],
        ['SSD-SAM-500', 'Samsung 980 NVMe SSD 500GB', 'SSDs', 'Samsung', 18900, 15200, 14, '8801643233525'],
        ['SSD-KIN-1TB', 'Kingston NV2 NVMe SSD 1TB', 'SSDs', 'Kingston', 24500, 20100, 10, '0740617329193'],
        ['SSD-WD-240', 'WD Green SATA SSD 240GB', 'SSDs', 'WD', 8900, 7000, 2, '0718037858234'],
        ['EXT-SEA-1TB', 'Seagate Expansion Portable 1TB', 'External drives', 'Seagate', 19800, 16500, 7, '0763649133420'],
        ['EXT-WD-2TB', 'WD Elements Portable 2TB', 'External drives', 'WD', 26500, 22200, 5, '0718037855448'],
        ['FLS-SAN-64', 'SanDisk Ultra Flair USB 3.0 64GB', 'Flash drives & cards', 'SanDisk', 2450, 1700, 50, '0619659136710'],
        ['FLS-KIN-32', 'Kingston DataTraveler Exodia 32GB', 'Flash drives & cards', 'Kingston', 1650, 1100, 60, '0740617309683'],
        ['MSD-SAN-128', 'SanDisk Ultra microSDXC 128GB', 'Flash drives & cards', 'SanDisk', 4200, 3100, 25, '0619659184179'],
        ['NET-TPL-C6', 'TP-Link Archer C6 AC1200 Router', 'Routers', 'TP-Link', 12900, 10100, 8, '6935364082000'],
        ['NET-TPL-AX23', 'TP-Link Archer AX23 Wi-Fi 6 Router', 'Routers', 'TP-Link', 21500, 17600, 4, '6935364099992'],
        ['NET-TPL-SG108', 'TP-Link TL-SG108 8-Port Gigabit Switch', 'Switches', 'TP-Link', 7900, 6000, 9, '6935364021740'],
        ['NET-TPL-WN725', 'TP-Link TL-WN725N Nano USB Wi-Fi', 'Wi-Fi adapters', 'TP-Link', 2350, 1650, 30, '6935364051624'],
        ['PRN-EPS-L3250', 'Epson EcoTank L3250 Wi-Fi Printer', 'Printers', 'Epson', 58900, 50500, 4, '8885007027500'],
        ['PRN-CAN-G3010', 'Canon PIXMA G3010 Ink Tank Printer', 'Printers', 'Canon', 54500, 46800, 3, '4549292119626'],
        ['INK-EPS-003BK', 'Epson 003 Black Ink Bottle', 'Ink & toner', 'Epson', 2150, 1500, 40, '8885007020259'],
        ['INK-CAN-GI790', 'Canon GI-790 Colour Ink Set', 'Ink & toner', 'Canon', 6800, 5100, 15, '4549292088724'],
        ['PPR-A4-80', 'A4 Copy Paper 80gsm (500 sheets)', 'Paper', 'Double A', 2650, 2100, 45, '8852002000016'],
        ['UPS-APC-650', 'APC Back-UPS 650VA', 'UPS', 'APC', 22500, 18700, 6, '0731304286479'],
        ['CBL-HDMI-2M', 'HDMI 2.0 Cable 2m', 'Cables & adapters', 'Ugreen', 1450, 850, 40, '6957303810231'],
        ['CBL-USBC-HUB', 'USB-C 6-in-1 Hub with HDMI', 'Cables & adapters', 'Ugreen', 7900, 5900, 11, '6957303878620'],
        ['CHG-LEN-65W', 'Lenovo 65W USB-C Laptop Charger', 'Chargers', 'Lenovo', 9800, 7400, 0, '8851234500097'],
    ];

    public function run(): void
    {
        $location = (int) DB::table('locations')->where('active', true)->orderBy('id')->value('id');
        $poster = (int) DB::table('users')->orderBy('id')->value('id');
        $priceList = DB::table('pricing_settings')->where('id', 1)->value('default_price_list_id');
        $unit = (int) DB::table('units')->where('code', 'EA')->value('id') ?: (int) DB::table('units')->value('id');
        if (! $location || ! $poster || ! $unit) {
            $this->command?->warn('Run DemoShopSeeder first: a location, a user and a unit are needed.');

            return;
        }

        DB::transaction(function () use ($location, $poster, $priceList, $unit): void {
            $categories = [];
            foreach (self::CATEGORIES as $parent => $children) {
                $parentId = $this->category($parent, null);
                foreach ($children as $child) {
                    $categories[$child] = $this->category($child, $parentId);
                }
            }
            // Give the acceptance-test items a proper home too.
            foreach (['MSE-WL' => 'Mice', 'KBD-USB' => 'Keyboards', 'LAP-14' => 'Laptops'] as $sku => $category) {
                $itemId = DB::table('item_variants')->where('sku', $sku)->value('item_id');
                if ($itemId !== null) {
                    DB::table('items')->where('id', $itemId)->update(['category_id' => $categories[$category], 'updated_at' => now()]);
                }
            }

            foreach (self::ITEMS as [$sku, $name, $category, $brand, $price, $cost, $quantity, $barcode]) {
                if (DB::table('item_variants')->where('sku', $sku)->exists()) {
                    continue;
                }
                $priceMinor = $price * 100;
                $costMinor = $cost * 100;
                $itemId = DB::table('items')->insertGetId([
                    'type' => 'goods', 'name' => $name, 'category_id' => $categories[$category], 'brand_id' => $this->brand($brand),
                    'unit_id' => $unit, 'default_sales_price_minor' => $priceMinor, 'default_purchase_price_minor' => $costMinor,
                    'default_tax_code' => 'NO_TAX', 'default_tracking_mode' => 'quantity', 'default_reorder_level' => 3,
                    'returnable' => true, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $variant = DB::table('item_variants')->insertGetId([
                    'item_id' => $itemId, 'sku' => $sku, 'combination_key' => hash('sha256', $sku), 'sales_price_minor' => $priceMinor,
                    'purchase_price_minor' => $costMinor, 'tax_code' => 'NO_TAX', 'tracking_mode' => 'quantity', 'reorder_level' => 3,
                    'returnable' => true, 'is_default' => true, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
                ]);
                if (! DB::table('item_identifiers')->where('active_lookup_key', 'barcode:'.$barcode)->exists()) {
                    DB::table('item_identifiers')->insert([
                        'item_variant_id' => $variant, 'type' => 'barcode', 'value' => $barcode, 'normalized_value' => $barcode,
                        'active_lookup_key' => 'barcode:'.$barcode, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
                if ($priceList !== null) {
                    DB::table('price_entries')->insert([
                        'price_list_id' => $priceList, 'item_variant_id' => $variant, 'unit_price_minor' => $priceMinor,
                        'tax_basis' => 'exclusive', 'effective_from' => '2026-01-01', 'active' => true, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
                if ($quantity > 0) {
                    $opening = DB::table('opening_stock')->insertGetId([
                        'location_id' => $location, 'item_variant_id' => $variant, 'sku' => $sku, 'name' => $name,
                        'quantity' => $quantity, 'available_quantity' => $quantity, 'unit_cost_minor' => $costMinor,
                        'selling_price_minor' => $priceMinor, 'inventory_start_date' => '2026-01-01', 'currency' => 'LKR',
                        'valuation_method' => 'fifo', 'posted_by' => $poster, 'posted_at' => now(),
                    ]);
                    DB::table('inventory_opening_cost_layers')->insert([
                        'opening_stock_id' => $opening, 'location_id' => $location, 'item_variant_id' => $variant,
                        'received_quantity' => $quantity.'.000000', 'remaining_quantity' => $quantity.'.000000',
                        'unit_cost_minor' => $costMinor, 'effective_date' => '2026-01-01', 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }
        });
    }

    private function category(string $name, ?int $parentId): int
    {
        $normalized = mb_strtolower($name, 'UTF-8');
        $existing = DB::table('categories')->where('normalized_name', $normalized)
            ->when($parentId === null, fn ($query) => $query->whereNull('parent_id'), fn ($query) => $query->where('parent_id', $parentId))
            ->value('id');

        return (int) ($existing ?? DB::table('categories')->insertGetId([
            'parent_id' => $parentId, 'name' => $name, 'normalized_name' => $normalized,
            'root_name_key' => $parentId === null ? $normalized : null, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]));
    }

    private function brand(string $name): int
    {
        $normalized = mb_strtolower($name, 'UTF-8');

        return (int) (DB::table('brands')->where('normalized_name', $normalized)->value('id') ?? DB::table('brands')->insertGetId([
            'name' => $name, 'normalized_name' => $normalized, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]));
    }
}
