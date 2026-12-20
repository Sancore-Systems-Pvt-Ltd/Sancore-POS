<?php

namespace App\Domain\Catalogue\Queries;

use App\Domain\Catalogue\Services\Code128;
use App\Domain\Pricing\Services\ExactMath;
use App\Shared\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Shelf stickers: name, brand, model, variant, price and a Code 128 barcode of the SKU. The price
 * is printed as text only; the barcode carries the SKU, so a scan always charges today's price.
 */
final class StickerSheet
{
    /** Sticker sizes the print page lays out: label width × height in mm, and A4 sheet geometry. */
    public const SIZES = [
        '50x25' => ['label' => '50 × 25 mm roll', 'width' => 50, 'height' => 25, 'sheet' => false],
        '38x25' => ['label' => '38 × 25 mm roll', 'width' => 38, 'height' => 25, 'sheet' => false],
        'a4-65' => ['label' => 'A4 sheet, 65 per page (38.1 × 21.2 mm)', 'width' => 38.1, 'height' => 21.2, 'sheet' => true],
    ];

    public const MAX_STICKERS = 1000;

    public function __construct(private readonly Code128 $code128) {}

    /** Variants matching a name, model or SKU, for adding to the sheet. */
    public function search(string $term, int $limit = 15): Collection
    {
        $term = trim($term);
        if ($term === '') {
            return collect();
        }
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';

        return $this->base()
            ->where(fn ($query) => $query->where('variant.sku', 'like', $like)->orWhere('item.name', 'like', $like)->orWhere('item.model', 'like', $like)
                ->orWhereExists(fn ($exists) => $exists->from('item_identifiers as identifier')->whereColumn('identifier.item_variant_id', 'variant.id')
                    ->where('identifier.active', true)->where('identifier.normalized_value', mb_strtoupper($term, 'UTF-8'))))
            ->orderBy('item.name')->orderBy('variant.sku')->limit($limit)->get()
            ->map(fn (object $row): object => $this->present($row));
    }

    /**
     * @param  array<int, int>  $quantities  variant id => number of stickers
     * @return Collection<int, object> one entry per variant, in the order given, with its quantity
     */
    public function lines(array $quantities): Collection
    {
        $ids = array_keys($quantities);
        $rows = $this->base()->whereIn('variant.id', $ids)->get()->keyBy('variant_id');

        return collect($ids)->filter(fn (int $id): bool => $rows->has($id))
            ->map(fn (int $id): object => tap($this->present($rows->get($id)), fn (object $line) => $line->quantity = $quantities[$id]))
            ->values();
    }

    /** Sellable quantities from a posted goods receipt, rounded up to whole stickers. */
    public function fromReceipt(int $receiptId): array
    {
        $quantities = [];
        foreach (DB::table('goods_receipt_lines')->where('goods_receipt_id', $receiptId)->orderBy('line_number')->get(['item_variant_id', 'sellable_quantity']) as $line) {
            $scaled = ExactMath::parseQuantity((string) $line->sellable_quantity);
            $whole = intdiv($scaled + 999999, 1000000);
            if ($whole > 0) {
                $quantities[(int) $line->item_variant_id] = ($quantities[(int) $line->item_variant_id] ?? 0) + $whole;
            }
        }

        return $quantities;
    }

    private function base()
    {
        return DB::table('item_variants as variant')
            ->join('items as item', 'item.id', '=', 'variant.item_id')
            ->leftJoin('brands as brand', 'brand.id', '=', 'item.brand_id')
            ->where('variant.active', true)->where('item.active', true)
            ->select(['variant.id as variant_id', 'variant.sku', 'variant.sales_price_minor', 'item.name', 'item.model', 'brand.name as brand_name']);
    }

    private function present(object $row): object
    {
        $attributes = DB::table('item_variant_values as link')
            ->join('item_attribute_values as value', 'value.id', '=', 'link.item_attribute_value_id')
            ->where('link.item_variant_id', $row->variant_id)->orderBy('value.item_attribute_id')->pluck('value.value')->all();
        try {
            $barcode = $this->code128->svg($row->sku, $row->sku);
        } catch (InvalidArgumentException) {
            $barcode = null;
        }
        $currency = DB::table('business_settings')->where('id', 1)->value('currency') ?: 'LKR';

        return (object) [
            'variant_id' => (int) $row->variant_id,
            'sku' => $row->sku,
            'name' => $row->name,
            'model' => $row->model,
            'brand' => $row->brand_name,
            'variant' => implode(' / ', $attributes),
            'price_minor' => (int) $row->sales_price_minor,
            'price' => Money::format((int) $row->sales_price_minor, $currency),
            'barcode_svg' => $barcode,
            'quantity' => 1,
        ];
    }
}
