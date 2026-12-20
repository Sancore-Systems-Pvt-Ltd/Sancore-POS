<?php

namespace Tests\Feature\Catalogue;

use App\Domain\Catalogue\Services\Code128;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Feature\Acceptance\Concerns\ComputerShopFixture;
use Tests\TestCase;

/** Shelf stickers: SKU barcode, name, brand, model and price, for a roll or an A4 sheet. */
final class StickerTest extends TestCase
{
    use ComputerShopFixture;
    use RefreshDatabase;

    public function test_code128_encodes_text_and_digits_with_the_right_check_symbol(): void
    {
        $code = new Code128;
        // Code set B: start 104, P J J 1 2 3 C, check (879 mod 103 = 55), stop.
        $this->assertSame([104, 48, 42, 42, 17, 18, 19, 35, 55, 106], $code->symbols('PJJ123C'));
        // Even-length digits use code set C, two digits per symbol: check (105 + 12 + 68) mod 103 = 82.
        $this->assertSame([105, 12, 34, 82, 106], $code->symbols('1234'));

        $modules = $code->modules('MSE-WL');
        $this->assertSame(11 * 8 + 13, array_sum($modules), 'start + 6 characters + check = 8 symbols of 11 modules, stop of 13');
        $this->assertCount(6 * 8 + 7, $modules);
        $this->assertStringContainsString('aria-label="Barcode MSE-WL"', $code->svg('MSE-WL'));

        $this->expectException(InvalidArgumentException::class);
        $code->symbols('ÜNICODE');
    }

    public function test_stickers_show_name_brand_model_price_and_a_scannable_sku_barcode(): void
    {
        $f = $this->shop();
        $brand = DB::table('brands')->insertGetId(['name' => 'Logitech', 'normalized_name' => 'LOGITECH', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $item = (int) DB::table('item_variants')->where('id', $f['mouse'])->value('item_id');
        DB::table('items')->where('id', $item)->update(['brand_id' => $brand]);

        $this->actingAs($f['inventory'])->patchJson("/catalogue/items/{$item}/model", ['model' => '  M185  '])->assertOk()->assertJsonPath('data.model', 'M185');
        $this->assertDatabaseHas('catalogue_audit_events', ['action' => 'item_updated', 'subject_id' => $item]);
        $this->actingAs($f['manager'])->patchJson("/catalogue/items/{$item}/model", ['model' => 'X'])->assertForbidden();
        $this->actingAs($f['cashier'])->get("/catalogue/stickers?variant={$f['mouse']}")->assertForbidden();

        $this->actingAs($f['manager'])->get("/catalogue/stickers?variant={$f['mouse']}")->assertOk()
            ->assertSee('Wireless mouse')->assertSee('MSE-WL')->assertSee('Logitech · M185')->assertSee('Print 1 sticker');
        $this->get('/catalogue/stickers?q=M185')->assertOk()->assertSee('MSE-WL');

        $print = $this->get('/catalogue/stickers/print?size=38x25&lines[0][variant_id]='.$f['mouse'].'&lines[0][quantity]=3&lines[1][variant_id]='.$f['keyboard'].'&lines[1][quantity]=2')->assertOk();
        $html = $print->getContent();
        $this->assertSame(3, substr_count($html, 'aria-label="Sticker MSE-WL"'));
        $this->assertSame(2, substr_count($html, 'aria-label="Sticker KBD-USB"'));
        $this->assertSame(5, substr_count($html, '<svg'));
        $this->assertStringContainsString('size: 38mm 25mm', $html);
        $print->assertSee('LKR 1,500.00')->assertSee('LKR 4,500.00')->assertSee('Logitech · M185');

        // The barcode carries the SKU, which the counter scan resolves to the item at today's price.
        $session = $this->openSession($f['cashier'], $f['register']);
        $this->actingAs($f['cashier'])->getJson("/pos/items/lookup?register_id={$f['register']}&code=MSE-WL")->assertOk()
            ->assertJsonPath('data.0.sku', 'MSE-WL');
        $this->assertGreaterThan(0, $session);
    }

    public function test_a_goods_receipt_prefills_one_sticker_per_received_unit_and_sheets_are_capped(): void
    {
        $f = $this->shop();
        $expected = (int) DB::table('goods_receipt_lines')->where('goods_receipt_id', $f['receipt'])->get()
            ->sum(fn ($line) => (int) ceil((float) $line->sellable_quantity));
        $html = $this->actingAs($f['manager'])->get("/catalogue/stickers/print?size=a4-65&receipt={$f['receipt']}")->assertOk()->getContent();
        $this->assertSame($expected, substr_count($html, 'class="sticker"'));
        $this->assertStringContainsString('size: A4', $html);

        $this->get('/catalogue/stickers/print?lines[0][variant_id]='.$f['mouse'].'&lines[0][quantity]=1001')->assertSessionHasErrors('lines.0.quantity');
        $this->get('/catalogue/stickers/print?size=99x99&variant='.$f['mouse'])->assertSessionHasErrors('size');
        $this->get('/catalogue/stickers/print')->assertStatus(422);
        $this->actingAs($f['manager'])->get('/purchasing')->assertOk()->assertSee('Print stickers');
    }
}
