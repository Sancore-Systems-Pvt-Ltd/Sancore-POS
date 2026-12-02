<?php

namespace App\Domain\Pricing\Actions;

use App\Domain\Pricing\Services\PricingAudit;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class MaintainDefaultPrice
{
    public function __construct(private readonly PricingAudit $audit) {}

    public function createForVariant(User $actor, int $variantId, int $unitPriceMinor, ?string $taxCode): int
    {
        $settings = DB::table('business_settings')->where('id', 1)->first();
        $taxProfileId = $taxCode === null ? null : DB::table('tax_profiles')->where('code', $taxCode)->value('id');
        $id = DB::table('price_entries')->insertGetId([
            'price_list_id' => DB::table('pricing_settings')->where('id', 1)->value('default_price_list_id'),
            'item_variant_id' => $variantId,
            'unit_price_minor' => $unitPriceMinor,
            'tax_basis' => in_array($settings?->tax_basis, ['inclusive', 'exclusive'], true) ? $settings->tax_basis : 'exclusive',
            'tax_profile_id' => $taxProfileId,
            'effective_from' => now()->toDateString(),
            'active' => true,
            'created_by' => $actor->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->audit->record($actor->id, 'default_price_created', 'price_entry', $id, [
            'item_variant_id' => $variantId, 'unit_price_minor' => $unitPriceMinor, 'tax_code' => $taxCode,
        ]);

        return $id;
    }

    public function syncCurrent(User $actor, int $variantId, int $unitPriceMinor, ?string $taxCode): void
    {
        $defaultListId = DB::table('pricing_settings')->where('id', 1)->value('default_price_list_id');
        $entry = DB::table('price_entries')->where('price_list_id', $defaultListId)
            ->where('item_variant_id', $variantId)->where('active', true)
            ->orderByDesc('effective_from')->orderByDesc('id')->lockForUpdate()->first();
        if ($entry === null) {
            $this->createForVariant($actor, $variantId, $unitPriceMinor, $taxCode);

            return;
        }
        $taxProfileId = $taxCode === null ? null : DB::table('tax_profiles')->where('code', $taxCode)->value('id');
        DB::table('price_entries')->where('id', $entry->id)->update([
            'unit_price_minor' => $unitPriceMinor, 'tax_profile_id' => $taxProfileId, 'updated_at' => now(),
        ]);
        $this->audit->record($actor->id, 'default_price_updated', 'price_entry', $entry->id, [
            'previous_unit_price_minor' => (int) $entry->unit_price_minor,
            'unit_price_minor' => $unitPriceMinor,
            'tax_code' => $taxCode,
        ]);
    }
}
