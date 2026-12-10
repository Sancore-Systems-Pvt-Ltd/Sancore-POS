<?php

namespace App\Domain\POS\Queries;

use App\Domain\Pricing\Services\ExactMath;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Item picker and live search for the counter (FR-POS-01). Only active goods are listed. Availability covers the
 * register's own location and is worked out with one grouped query per source for the returned page, so a search
 * stays cheap with a large catalogue (NFR-01).
 */
final class PosCatalogue
{
    public const MAX_LIMIT = 60;

    /** @return array{items: Collection<int, object>, has_more: bool} */
    public function search(object $register, string $term = '', ?int $categoryId = null, bool $inStockOnly = false, int $limit = 24): array
    {
        $limit = max(1, min(self::MAX_LIMIT, $limit));
        $term = trim($term);
        $locationId = (int) $register->location_id;

        $query = DB::table('item_variants as variant')->join('items as item', 'item.id', '=', 'variant.item_id')
            ->join('categories as category', 'category.id', '=', 'item.category_id')
            ->leftJoin('brands as brand', 'brand.id', '=', 'item.brand_id')
            ->where('variant.active', true)->where('item.active', true)->where('item.type', 'goods');

        if ($categoryId !== null) {
            $query->whereIn('item.category_id', $this->withDescendants($categoryId));
        }
        if ($term !== '') {
            $this->applyTerm($query, $term, $locationId);
        }

        $available = $this->availableExpression($locationId);
        if ($inStockOnly) {
            $query->whereRaw("({$available}) > 0");
        }

        $upper = mb_strtoupper($term, 'UTF-8');
        $rows = $query
            ->select(['variant.id', 'variant.sku', 'variant.tracking_mode', 'variant.sales_price_minor', 'item.name',
                'item.category_id', 'category.name as category_name', 'brand.name as brand_name'])
            ->selectRaw("({$available}) as available_quantity")
            // Exact code hits first, then names that start with the term, then the rest by name.
            ->when($term !== '', fn (Builder $builder) => $builder
                ->orderByRaw('CASE WHEN UPPER(variant.sku) = ? THEN 0 WHEN item.name LIKE ? THEN 1 ELSE 2 END', [$upper, $this->like($term).'%']))
            ->orderByRaw("CASE WHEN ({$available}) > 0 THEN 0 ELSE 1 END")
            ->orderBy('item.name')->orderBy('variant.sku')
            ->limit($limit + 1)->get();

        $hasMore = $rows->count() > $limit;
        $rows = $rows->take($limit)->values();
        $ids = $rows->pluck('id')->all();
        $identifiers = DB::table('item_identifiers')->whereIn('item_variant_id', $ids)->where('active', true)
            ->get(['item_variant_id', 'value'])->groupBy('item_variant_id');
        $serials = DB::table('stock_serial_holdings')->whereIn('item_variant_id', $ids)->where('active', true)
            ->where('condition', 'sellable')->where('location_id', $locationId)->orderBy('serial')
            ->get(['id', 'item_variant_id', 'location_id', 'serial'])->groupBy('item_variant_id');

        return ['has_more' => $hasMore, 'items' => $rows->map(function (object $row) use ($register, $identifiers, $serials): object {
            $quantity = (int) round(((float) $row->available_quantity) * ExactMath::QUANTITY_SCALE);

            return (object) [
                'id' => (int) $row->id, 'sku' => $row->sku, 'name' => $row->name, 'tracking_mode' => $row->tracking_mode,
                'sales_price_minor' => (int) $row->sales_price_minor, 'category_id' => (int) $row->category_id,
                'category_name' => $row->category_name, 'brand_name' => $row->brand_name,
                'identifiers' => ($identifiers[$row->id] ?? collect())->pluck('value')->all(),
                'availability' => [(string) $register->id => ExactMath::formatQuantity(max(0, $quantity))],
                'serials' => ($serials[$row->id] ?? collect())->map(fn ($serial): array => [
                    'id' => (int) $serial->id, 'location_id' => (int) $serial->location_id, 'serial' => $serial->serial,
                ])->values()->all(),
            ];
        })];
    }

    /** Top-level categories that hold at least one sellable item, with the number of items under each. */
    public function categories(): Collection
    {
        $all = DB::table('categories')->where('active', true)->get(['id', 'parent_id', 'name']);
        $counts = DB::table('item_variants as variant')->join('items as item', 'item.id', '=', 'variant.item_id')
            ->where('variant.active', true)->where('item.active', true)->where('item.type', 'goods')
            ->groupBy('item.category_id')->selectRaw('item.category_id, COUNT(*) as total')->pluck('total', 'category_id');
        $parents = $all->pluck('parent_id', 'id');
        $root = function (int $id) use ($parents): int {
            for ($guard = 0; $parents[$id] ?? null; $guard++) {
                $id = (int) $parents[$id];
                if ($guard > 20) {
                    break;
                }
            }

            return $id;
        };
        $totals = [];
        foreach ($counts as $categoryId => $total) {
            $key = $root((int) $categoryId);
            $totals[$key] = ($totals[$key] ?? 0) + (int) $total;
        }

        return $all->whereNull('parent_id')->filter(fn ($category): bool => ($totals[$category->id] ?? 0) > 0)
            ->sortBy('name')->map(fn ($category): array => [
                'id' => (int) $category->id, 'name' => $category->name, 'item_count' => $totals[$category->id],
            ])->values();
    }

    /** Every word must match the SKU, name, brand or category; a whole code may also match a barcode or a serial here. */
    private function applyTerm(Builder $query, string $term, int $locationId): void
    {
        $code = mb_strtoupper($term, 'UTF-8');
        $query->where(function (Builder $match) use ($term, $code, $locationId): void {
            $match->where(function (Builder $words) use ($term): void {
                foreach (array_slice(preg_split('/\s+/u', $term) ?: [], 0, 6) as $word) {
                    $like = '%'.$this->like($word).'%';
                    $words->where(fn (Builder $any) => $any->where('variant.sku', 'like', $like)->orWhere('item.name', 'like', $like)
                        ->orWhere('brand.name', 'like', $like)->orWhere('category.name', 'like', $like));
                }
            })->orWhereExists(fn (Builder $exists) => $exists->from('item_identifiers as identifier')
                ->whereColumn('identifier.item_variant_id', 'variant.id')->where('identifier.active', true)
                ->where('identifier.normalized_value', $code))
                ->orWhereExists(fn (Builder $exists) => $exists->from('stock_serial_holdings as holding')
                    ->whereColumn('holding.item_variant_id', 'variant.id')->where('holding.active', true)
                    ->where('holding.location_id', $locationId)->where('holding.normalized_serial', $code));
        });
    }

    /** Sellable opening balance plus sellable movements less active reservations, for one location. */
    private function availableExpression(int $locationId): string
    {
        return 'COALESCE((SELECT SUM(o.available_quantity) FROM opening_stock o WHERE o.location_id = '.$locationId.' AND o.item_variant_id = variant.id), 0)'
            .' + COALESCE((SELECT SUM(m.quantity) FROM stock_movements m WHERE m.location_id = '.$locationId." AND m.item_variant_id = variant.id AND m.`condition` = 'sellable'), 0)"
            .' - COALESCE((SELECT SUM(GREATEST(r.quantity - r.consumed_quantity - r.released_quantity, 0)) FROM stock_reservations r WHERE r.location_id = '.$locationId." AND r.item_variant_id = variant.id AND r.status = 'active'), 0)";
    }

    /** @return list<int> */
    private function withDescendants(int $categoryId): array
    {
        $ids = [$categoryId];
        $frontier = [$categoryId];
        for ($depth = 0; $frontier !== [] && $depth < 20; $depth++) {
            $frontier = DB::table('categories')->whereIn('parent_id', $frontier)->pluck('id')->map(fn ($id): int => (int) $id)->all();
            $ids = [...$ids, ...$frontier];
        }

        return $ids;
    }

    private function like(string $value): string
    {
        return addcslashes($value, '\\%_');
    }
}
