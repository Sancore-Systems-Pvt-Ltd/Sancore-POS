<?php

namespace App\Domain\Pricing\Services;

use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Support\Facades\DB;

final class PriceResolver
{
    /** @param list<int> $eligibleCustomerPriceListIds */
    public function resolve(int $variantId, string $effectiveDate, array $eligibleCustomerPriceListIds = []): object
    {
        $defaultListId = DB::table('pricing_settings')->where('id', 1)->value('default_price_list_id');
        $query = DB::table('price_entries as entry')
            ->join('price_lists as list', 'list.id', '=', 'entry.price_list_id')
            ->join('item_variants as variant', 'variant.id', '=', 'entry.item_variant_id')
            ->join('items as item', 'item.id', '=', 'variant.item_id')
            ->leftJoin('tax_profiles as tax_profile', 'tax_profile.id', '=', 'entry.tax_profile_id')
            ->where('entry.item_variant_id', $variantId)
            ->where('entry.active', true)
            ->where('list.active', true)
            ->where('variant.active', true)
            ->where('item.active', true)
            ->whereDate('entry.effective_from', '<=', $effectiveDate)
            ->where(fn ($builder) => $builder->whereNull('entry.effective_to')->orWhereDate('entry.effective_to', '>=', $effectiveDate))
            ->whereDate('list.effective_from', '<=', $effectiveDate)
            ->where(fn ($builder) => $builder->whereNull('list.effective_to')->orWhereDate('list.effective_to', '>=', $effectiveDate))
            ->where(function ($builder) use ($defaultListId, $eligibleCustomerPriceListIds) {
                $builder->where('list.id', $defaultListId);
                if ($eligibleCustomerPriceListIds !== []) {
                    $builder->orWhere(function ($customer) use ($eligibleCustomerPriceListIds) {
                        $customer->where('list.kind', 'customer')->whereIn('list.id', $eligibleCustomerPriceListIds);
                    });
                }
            })
            ->orderByRaw("CASE WHEN list.kind = 'customer' THEN 1 ELSE 0 END DESC")
            ->orderByDesc('list.priority')
            ->orderByDesc('entry.effective_from')
            ->orderByDesc('entry.id')
            ->first([
                'entry.id as price_entry_id', 'entry.unit_price_minor', 'entry.tax_basis',
                'entry.tax_profile_id', 'list.id as price_list_id', 'list.code as price_list_code',
                'list.name as price_list_name', 'list.kind as price_list_kind', 'list.priority', 'list.currency as price_list_currency',
                'variant.id as item_variant_id', 'variant.sku', 'variant.tax_code as variant_tax_code',
                'item.name as item_name', 'tax_profile.code as entry_tax_profile_code',
            ]);

        if ($query === null) {
            throw new BusinessRuleException('No effective retail price is configured for this item.', 'price_not_found');
        }

        return $query;
    }
}
