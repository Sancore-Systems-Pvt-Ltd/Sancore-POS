<?php

namespace App\Domain\Pricing\Actions;

use App\Domain\Pricing\Services\ExactMath;
use App\Domain\Pricing\Services\PricingAudit;
use App\Models\User;
use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

final class PricingWriter
{
    public function __construct(private readonly PricingAudit $audit) {}

    public function createPriceList(User $actor, array $data): int
    {
        return DB::transaction(function () use ($actor, $data): int {
            if ($data['kind'] === 'default' && DB::table('price_lists')->where('kind', 'default')->exists()) {
                throw new BusinessRuleException('The system already has a default retail price list.', 'default_price_list_exists');
            }
            $this->assertDateRange($data['effective_from'], $data['effective_to'] ?? null);
            $id = DB::table('price_lists')->insertGetId([
                'code' => strtoupper(trim($data['code'])),
                'name' => trim($data['name']),
                'kind' => $data['kind'],
                'priority' => $data['priority'],
                'currency' => strtoupper($data['currency']),
                'effective_from' => $data['effective_from'],
                'effective_to' => $data['effective_to'] ?? null,
                'active' => $data['active'] ?? true,
                'created_by' => $actor->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->audit->record($actor->id, 'price_list_created', 'price_list', $id, Arr::except($data, []));

            return $id;
        }, 3);
    }

    public function updatePriceList(User $actor, int $id, array $data): void
    {
        DB::transaction(function () use ($actor, $id, $data): void {
            $list = DB::table('price_lists')->where('id', $id)->lockForUpdate()->first();
            abort_if($list === null, 404);
            $next = array_merge((array) $list, Arr::only($data, [
                'name', 'priority', 'effective_from', 'effective_to', 'active',
            ]));
            $this->assertDateRange($next['effective_from'], $next['effective_to']);
            DB::table('price_lists')->where('id', $id)->update(Arr::only($next, [
                'name', 'priority', 'effective_from', 'effective_to', 'active',
            ]) + ['updated_at' => now()]);
            $this->audit->record($actor->id, 'price_list_updated', 'price_list', $id, [
                'before' => Arr::only((array) $list, array_keys($data)),
                'after' => Arr::only($next, array_keys($data)),
            ]);
        }, 3);
    }

    public function createPriceEntry(User $actor, array $data): int
    {
        return DB::transaction(function () use ($actor, $data): int {
            $this->assertDateRange($data['effective_from'], $data['effective_to'] ?? null);
            $this->assertNoEntryOverlap(
                (int) $data['price_list_id'], (int) $data['item_variant_id'],
                $data['effective_from'], $data['effective_to'] ?? null,
            );
            $id = DB::table('price_entries')->insertGetId([
                'price_list_id' => $data['price_list_id'],
                'item_variant_id' => $data['item_variant_id'],
                'unit_price_minor' => $data['unit_price_minor'],
                'tax_basis' => $data['tax_basis'],
                'tax_profile_id' => $data['tax_profile_id'] ?? null,
                'effective_from' => $data['effective_from'],
                'effective_to' => $data['effective_to'] ?? null,
                'active' => $data['active'] ?? true,
                'created_by' => $actor->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->audit->record($actor->id, 'price_entry_created', 'price_entry', $id, [
                'price_list_id' => (int) $data['price_list_id'],
                'item_variant_id' => (int) $data['item_variant_id'],
                'unit_price_minor' => (int) $data['unit_price_minor'],
                'effective_from' => $data['effective_from'],
                'effective_to' => $data['effective_to'] ?? null,
            ]);

            return $id;
        }, 3);
    }

    public function updatePriceEntry(User $actor, int $id, array $data): void
    {
        DB::transaction(function () use ($actor, $id, $data): void {
            $entry = DB::table('price_entries')->where('id', $id)->lockForUpdate()->first();
            abort_if($entry === null, 404);
            $next = array_merge((array) $entry, Arr::only($data, [
                'unit_price_minor', 'tax_basis', 'tax_profile_id', 'effective_from', 'effective_to', 'active',
            ]));
            $this->assertDateRange($next['effective_from'], $next['effective_to']);
            if ($next['active']) {
                $this->assertNoEntryOverlap(
                    (int) $entry->price_list_id, (int) $entry->item_variant_id,
                    $next['effective_from'], $next['effective_to'], $id,
                );
            }
            DB::table('price_entries')->where('id', $id)->update(Arr::only($next, [
                'unit_price_minor', 'tax_basis', 'tax_profile_id', 'effective_from', 'effective_to', 'active',
            ]) + ['updated_at' => now()]);
            $this->audit->record($actor->id, 'price_entry_updated', 'price_entry', $id, [
                'before' => Arr::only((array) $entry, array_keys($data)),
                'after' => Arr::only($next, array_keys($data)),
            ]);
        }, 3);
    }

    public function createTaxProfile(User $actor, array $data): int
    {
        return DB::transaction(function () use ($actor, $data): int {
            $id = DB::table('tax_profiles')->insertGetId([
                'code' => strtoupper(trim($data['code'])),
                'name' => trim($data['name']),
                'active' => $data['active'] ?? true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record($actor->id, 'tax_profile_created', 'tax_profile', $id, $data);

            return $id;
        }, 3);
    }

    public function updateTaxProfile(User $actor, int $id, array $data): void
    {
        DB::transaction(function () use ($actor, $id, $data): void {
            $profile = DB::table('tax_profiles')->where('id', $id)->lockForUpdate()->first();
            abort_if($profile === null, 404);
            if (array_key_exists('active', $data) && ! $data['active']) {
                $inUse = DB::table('price_entries')->where('tax_profile_id', $id)->where('active', true)->exists()
                    || DB::table('item_variants')->where('tax_code', $profile->code)->where('active', true)->exists();
                if ($inUse) {
                    throw new BusinessRuleException('This tax profile is still assigned to active prices or items.', 'tax_profile_in_use');
                }
            }
            $changes = Arr::only($data, ['name', 'active']);
            DB::table('tax_profiles')->where('id', $id)->update($changes + ['updated_at' => now()]);
            $this->audit->record($actor->id, 'tax_profile_updated', 'tax_profile', $id, [
                'before' => Arr::only((array) $profile, array_keys($changes)), 'after' => $changes,
            ]);
        }, 3);
    }

    public function createTaxRate(User $actor, int $profileId, array $data): int
    {
        return DB::transaction(function () use ($actor, $profileId, $data): int {
            $this->assertDateRange($data['effective_from'], $data['effective_to'] ?? null);
            $ratePpm = array_key_exists('rate_ppm', $data)
                ? (int) $data['rate_ppm']
                : ExactMath::percentageToRate((string) $data['rate_percent']);
            $overlap = DB::table('tax_rates')->where('tax_profile_id', $profileId)->where('active', true)
                ->where('effective_from', '<=', $data['effective_to'] ?? '9999-12-31')
                ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $data['effective_from']))
                ->lockForUpdate()->exists();
            if ($overlap) {
                throw new BusinessRuleException('This tax rate overlaps an existing effective period.', 'tax_rate_period_overlap');
            }
            $id = DB::table('tax_rates')->insertGetId([
                'tax_profile_id' => $profileId,
                'rate_ppm' => $ratePpm,
                'effective_from' => $data['effective_from'],
                'effective_to' => $data['effective_to'] ?? null,
                'active' => $data['active'] ?? true,
                'created_by' => $actor->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record($actor->id, 'tax_rate_created', 'tax_rate', $id, [
                'tax_profile_id' => $profileId, 'rate_ppm' => $ratePpm,
                'effective_from' => $data['effective_from'], 'effective_to' => $data['effective_to'] ?? null,
            ]);

            return $id;
        }, 3);
    }

    public function updateTaxRate(User $actor, int $id, array $data): void
    {
        DB::transaction(function () use ($actor, $id, $data): void {
            $rate = DB::table('tax_rates')->where('id', $id)->lockForUpdate()->first();
            abort_if($rate === null, 404);
            $next = array_merge((array) $rate, Arr::only($data, ['effective_from', 'effective_to', 'active']));
            if (array_key_exists('rate_percent', $data)) {
                $next['rate_ppm'] = ExactMath::percentageToRate((string) $data['rate_percent']);
            }
            $this->assertDateRange($next['effective_from'], $next['effective_to']);
            if ($next['active']) {
                $overlap = DB::table('tax_rates')->where('tax_profile_id', $rate->tax_profile_id)
                    ->where('active', true)->where('id', '<>', $id)
                    ->where('effective_from', '<=', $next['effective_to'] ?? '9999-12-31')
                    ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $next['effective_from']))
                    ->lockForUpdate()->exists();
                if ($overlap) {
                    throw new BusinessRuleException('This tax rate overlaps an existing effective period.', 'tax_rate_period_overlap');
                }
            }
            $changes = Arr::only($next, ['rate_ppm', 'effective_from', 'effective_to', 'active']);
            DB::table('tax_rates')->where('id', $id)->update($changes + ['updated_at' => now()]);
            $this->audit->record($actor->id, 'tax_rate_updated', 'tax_rate', $id, [
                'before' => Arr::only((array) $rate, array_keys($changes)), 'after' => $changes,
            ]);
        }, 3);
    }

    public function createTaxExemption(User $actor, array $data): int
    {
        $id = DB::table('tax_exemptions')->insertGetId([
            'code' => strtoupper(trim($data['code'])), 'name' => trim($data['name']),
            'reason' => trim($data['reason']), 'active' => $data['active'] ?? true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->audit->record($actor->id, 'tax_exemption_created', 'tax_exemption', $id, $data);

        return $id;
    }

    public function updateTaxExemption(User $actor, int $id, array $data): void
    {
        $existing = DB::table('tax_exemptions')->where('id', $id)->first();
        abort_if($existing === null, 404);
        $changes = Arr::only($data, ['name', 'reason', 'active']);
        DB::table('tax_exemptions')->where('id', $id)->update($changes + ['updated_at' => now()]);
        $this->audit->record($actor->id, 'tax_exemption_updated', 'tax_exemption', $id, [
            'before' => Arr::only((array) $existing, array_keys($changes)), 'after' => $changes,
        ]);
    }

    public function createCharge(User $actor, array $data): int
    {
        $ratePpm = $data['method'] === 'percentage'
            ? ExactMath::percentageToRate((string) $data['rate_percent'])
            : null;
        $amount = $data['method'] === 'amount' ? (int) $data['amount_minor'] : null;
        $id = DB::table('charge_definitions')->insertGetId([
            'code' => strtoupper(trim($data['code'])), 'name' => trim($data['name']),
            'scope' => $data['scope'], 'method' => $data['method'],
            'rate_ppm' => $ratePpm, 'amount_minor' => $amount,
            'taxable' => $data['taxable'] ?? false, 'active' => $data['active'] ?? true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->audit->record($actor->id, 'charge_created', 'charge_definition', $id, [
            'code' => strtoupper(trim($data['code'])), 'scope' => $data['scope'],
            'method' => $data['method'], 'rate_ppm' => $ratePpm, 'amount_minor' => $amount,
        ]);

        return $id;
    }

    public function updateCharge(User $actor, int $id, array $data): void
    {
        $existing = DB::table('charge_definitions')->where('id', $id)->first();
        abort_if($existing === null, 404);
        $next = array_merge((array) $existing, Arr::only($data, ['name', 'scope', 'method', 'taxable', 'active']));
        if (($next['method'] ?? null) === 'percentage' && array_key_exists('rate_percent', $data)) {
            $next['rate_ppm'] = ExactMath::percentageToRate((string) $data['rate_percent']);
            $next['amount_minor'] = null;
        } elseif (($next['method'] ?? null) === 'amount' && array_key_exists('amount_minor', $data)) {
            $next['amount_minor'] = (int) $data['amount_minor'];
            $next['rate_ppm'] = null;
        }
        $changes = Arr::only($next, ['name', 'scope', 'method', 'rate_ppm', 'amount_minor', 'taxable', 'active']);
        DB::table('charge_definitions')->where('id', $id)->update($changes + ['updated_at' => now()]);
        $this->audit->record($actor->id, 'charge_updated', 'charge_definition', $id, [
            'before' => Arr::only((array) $existing, array_keys($changes)), 'after' => $changes,
        ]);
    }

    private function assertNoEntryOverlap(
        int $listId, int $variantId, string $from, ?string $to, ?int $exceptId = null,
    ): void {
        $overlap = DB::table('price_entries')
            ->where('price_list_id', $listId)->where('item_variant_id', $variantId)->where('active', true)
            ->where('effective_from', '<=', $to ?? '9999-12-31')
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $from))
            ->when($exceptId !== null, fn ($query) => $query->where('id', '<>', $exceptId))
            ->lockForUpdate()->exists();
        if ($overlap) {
            throw new BusinessRuleException('This price overlaps an existing effective period for the item and list.', 'price_period_overlap');
        }
    }

    private function assertDateRange(string $from, ?string $to): void
    {
        if ($to !== null && $to < $from) {
            throw new BusinessRuleException('The effective end date cannot be before the start date.', 'invalid_effective_period');
        }
    }
}
