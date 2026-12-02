<?php

namespace App\Domain\Pricing\Services;

use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Support\Facades\DB;

final class TaxResolver
{
    public function resolve(?int $taxProfileId, ?string $fallbackCode, string $effectiveDate, ?string $exemptionCode): object
    {
        $exemption = null;
        if ($exemptionCode !== null) {
            $exemption = DB::table('tax_exemptions')->where('code', $exemptionCode)->where('active', true)->first();
            if ($exemption === null) {
                throw new BusinessRuleException('Choose an active tax exemption.', 'invalid_tax_exemption');
            }
        }

        $profile = DB::table('tax_profiles')
            ->when($taxProfileId !== null, fn ($query) => $query->where('id', $taxProfileId))
            ->when($taxProfileId === null && $fallbackCode !== null, fn ($query) => $query->where('code', $fallbackCode))
            ->where('active', true)
            ->first();
        if ($profile === null) {
            return (object) [
                'profile_id' => null, 'profile_code' => null, 'profile_name' => null,
                'rate_ppm' => 0, 'exemption_code' => $exemption?->code,
            ];
        }

        $rate = DB::table('tax_rates')
            ->where('tax_profile_id', $profile->id)
            ->where('active', true)
            ->whereDate('effective_from', '<=', $effectiveDate)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhereDate('effective_to', '>=', $effectiveDate))
            ->orderByDesc('effective_from')->orderByDesc('id')->first();
        if ($rate === null) {
            throw new BusinessRuleException("No effective tax rate is configured for {$profile->code}.", 'tax_rate_not_found');
        }

        return (object) [
            'profile_id' => $profile->id,
            'profile_code' => $profile->code,
            'profile_name' => $profile->name,
            'rate_ppm' => (int) $rate->rate_ppm,
            'exemption_code' => $exemption?->code,
        ];
    }
}
