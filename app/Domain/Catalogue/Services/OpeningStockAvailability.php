<?php

namespace App\Domain\Catalogue\Services;

use App\Domain\Catalogue\Contracts\StockAvailability;
use Illuminate\Support\Facades\DB;

final class OpeningStockAvailability implements StockAvailability
{
    public function forVariants(array $variantIds): array
    {
        return DB::table('opening_stock')
            ->whereIn('item_variant_id', $variantIds)
            ->groupBy('item_variant_id')
            ->selectRaw('item_variant_id, SUM(available_quantity) as available_quantity')
            ->pluck('available_quantity', 'item_variant_id')
            ->map(fn ($quantity): string => number_format((float) $quantity, 6, '.', ''))
            ->all();
    }

    public function hasPostings(int $variantId): bool
    {
        return DB::table('opening_stock')->where('item_variant_id', $variantId)->exists();
    }
}
