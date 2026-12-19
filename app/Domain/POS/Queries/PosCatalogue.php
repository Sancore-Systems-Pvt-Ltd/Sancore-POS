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

        // Pick the page of ids first (NFR-01 at 25,000 SKUs). Browsing ranks the whole catalogue by stock, so stock comes
        // from one grouped read for the location; a term matches few items, so per-item subqueries are cheaper there.
        // Category and brand are joined only for a term: joining them for a browse made MariaDB sort the whole
        // catalogue in a temporary table. For the same reason the joins run in the written order (STRAIGHT_JOIN), from
        // items outward, instead of MariaDB starting from the small categories table and probing items per category.
        $query = DB::table('items as item')->join('item_variants as variant', 'variant.item_id', '=', 'item.id')
            ->where('variant.active', true)->where('item.active', true)->where('item.type', 'goods');

        if ($categoryId !== null) {
            $query->whereIn('item.category_id', $this->withDescendants($categoryId));
        }
        if ($term !== '') {
            $query->join('categories as category', 'category.id', '=', 'item.category_id')
                ->leftJoin('brands as brand', 'brand.id', '=', 'item.brand_id');
            $this->applyTerm($query, $term, $locationId);
            $available = '('.$this->availableExpression($locationId).')';
        } else {
            $query->leftJoinSub($this->availabilityByVariant($locationId), 'stock', 'stock.item_variant_id', '=', 'variant.id');
            $available = 'COALESCE(stock.quantity, 0)';
        }
        if ($inStockOnly) {
            $query->whereRaw("{$available} > 0");
        }

        $upper = mb_strtoupper($term, 'UTF-8');
        $ids = $query->selectRaw('STRAIGHT_JOIN variant.id')
            // Exact code hits first, then names that start with the term, then the rest by name.
            ->when($term !== '', fn (Builder $builder) => $builder
                ->orderByRaw('CASE WHEN UPPER(variant.sku) = ? THEN 0 WHEN item.name LIKE ? THEN 1 ELSE 2 END', [$upper, $this->like($term).'%']))
            ->orderByRaw("CASE WHEN {$available} > 0 THEN 0 ELSE 1 END")
            ->orderBy('item.name')->orderBy('variant.sku')
            ->limit($limit + 1)->pluck('variant.id')->map(fn ($id): int => (int) $id)->all();

        $hasMore = count($ids) > $limit;
        $ids = array_slice($ids, 0, $limit);
        $position = array_flip($ids);
        $rows = $ids === [] ? collect() : $this->selectColumns($this->sellable()->whereIn('variant.id', $ids), $locationId)->get()
            ->sortBy(fn (object $row): int => $position[(int) $row->id])->values();

        return ['has_more' => $hasMore, 'items' => $this->present($register, $rows)];
    }

    /**
     * Exact scanner lookup (FR-POS-02): a sellable serial held at the register's location, otherwise every active item
     * whose SKU or active identifier equals the code. More than one item means the code is ambiguous.
     *
     * @return array{items: Collection<int, object>, serial_holding_id: int|null}
     */
    public function lookup(object $register, string $code): array
    {
        $code = mb_strtoupper(trim($code), 'UTF-8');
        $locationId = (int) $register->location_id;
        if ($code === '') {
            return ['items' => collect(), 'serial_holding_id' => null];
        }

        $serials = DB::table('stock_serial_holdings')->where('normalized_serial', $code)->where('location_id', $locationId)
            ->where('active', true)->where('condition', 'sellable')->limit(2)->get(['id', 'item_variant_id']);
        if ($serials->count() === 1) {
            $rows = $this->selectColumns($this->sellable()->where('variant.id', $serials[0]->item_variant_id), $locationId)->get();
            if ($rows->isNotEmpty()) {
                return ['items' => $this->present($register, $rows), 'serial_holding_id' => (int) $serials[0]->id];
            }
        }

        $query = $this->sellable()->where(fn (Builder $match) => $match->where('variant.sku', $code)
            ->orWhereExists(fn (Builder $exists) => $exists->from('item_identifiers as identifier')
                ->whereColumn('identifier.item_variant_id', 'variant.id')->where('identifier.active', true)
                ->where('identifier.normalized_value', $code)));
        $rows = $this->selectColumns($query, $locationId)->orderBy('item.name')->orderBy('variant.sku')->limit(12)->get();

        return ['items' => $this->present($register, $rows), 'serial_holding_id' => null];
    }

    /**
     * Current price, stock and serials for the given variants, e.g. to rebuild a recalled held cart.
     *
     * @param  list<int>  $ids
     * @return Collection<int, object>
     */
    public function byIds(object $register, array $ids): Collection
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            return collect();
        }

        return $this->present($register, $this->selectColumns($this->sellable()->whereIn('variant.id', $ids), (int) $register->location_id)->get());
    }

    private function sellable(): Builder
    {
        return DB::table('item_variants as variant')->join('items as item', 'item.id', '=', 'variant.item_id')
            ->join('categories as category', 'category.id', '=', 'item.category_id')
            ->leftJoin('brands as brand', 'brand.id', '=', 'item.brand_id')
            ->where('variant.active', true)->where('item.active', true)->where('item.type', 'goods');
    }

    private function selectColumns(Builder $query, int $locationId): Builder
    {
        return $query->select(['variant.id', 'variant.sku', 'variant.tracking_mode', 'variant.sales_price_minor', 'item.name',
            'item.category_id', 'category.name as category_name', 'brand.name as brand_name'])
            ->selectRaw('('.$this->availableExpression($locationId).') as available_quantity');
    }

    /**
     * Identifiers and serials are loaded with one query each for the whole page.
     *
     * @param  Collection<int, object>  $rows
     * @return Collection<int, object>
     */
    private function present(object $register, Collection $rows): Collection
    {
        $locationId = (int) $register->location_id;
        $ids = $rows->pluck('id')->all();
        $identifiers = DB::table('item_identifiers')->whereIn('item_variant_id', $ids)->where('active', true)
            ->get(['item_variant_id', 'value'])->groupBy('item_variant_id');
        $serials = DB::table('stock_serial_holdings')->whereIn('item_variant_id', $ids)->where('active', true)
            ->where('condition', 'sellable')->where('location_id', $locationId)->orderBy('serial')
            ->get(['id', 'item_variant_id', 'location_id', 'serial'])->groupBy('item_variant_id');

        return $rows->map(function (object $row) use ($register, $identifiers, $serials): object {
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
        })->values();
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

    /** Per-variant available quantity at one location, with the same rules as availableExpression(), in one grouped read. */
    private function availabilityByVariant(int $locationId): Builder
    {
        $opening = DB::table('opening_stock')->where('location_id', $locationId)->whereNotNull('item_variant_id')
            ->select('item_variant_id', 'available_quantity as quantity');
        $movements = DB::table('stock_movements')->where('location_id', $locationId)->where('condition', 'sellable')
            ->select('item_variant_id', 'quantity');
        $reservations = DB::table('stock_reservations')->where('location_id', $locationId)->where('status', 'active')
            ->select('item_variant_id')->selectRaw('-GREATEST(quantity - consumed_quantity - released_quantity, 0) as quantity');

        return DB::query()->fromSub($opening->unionAll($movements)->unionAll($reservations), 'entries')
            ->groupBy('entries.item_variant_id')->select('entries.item_variant_id')->selectRaw('SUM(entries.quantity) as quantity');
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
