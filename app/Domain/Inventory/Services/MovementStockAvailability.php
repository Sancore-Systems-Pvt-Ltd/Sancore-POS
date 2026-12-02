<?php

namespace App\Domain\Inventory\Services;

use App\Domain\Catalogue\Contracts\StockAvailability;
use Illuminate\Support\Facades\DB;

final class MovementStockAvailability implements StockAvailability
{
    public function forVariants(array $variantIds): array
    {
        $opening = DB::table('opening_stock')->whereIn('item_variant_id', $variantIds)
            ->groupBy('item_variant_id')->selectRaw('item_variant_id, SUM(available_quantity) as quantity')
            ->pluck('quantity', 'item_variant_id');
        $movements = DB::table('stock_movements')->whereIn('item_variant_id', $variantIds)
            ->where('condition', 'sellable')->groupBy('item_variant_id')
            ->selectRaw('item_variant_id, SUM(quantity) as quantity')->pluck('quantity', 'item_variant_id');

        return collect($variantIds)->mapWithKeys(function (int $id) use ($opening, $movements): array {
            $quantity = (float) ($opening[$id] ?? 0) + (float) ($movements[$id] ?? 0);

            return [$id => number_format($quantity, 6, '.', '')];
        })->all();
    }

    public function hasPostings(int $variantId): bool
    {
        return DB::table('opening_stock')->where('item_variant_id', $variantId)->exists()
            || DB::table('stock_movements')->where('item_variant_id', $variantId)->exists();
    }
}
