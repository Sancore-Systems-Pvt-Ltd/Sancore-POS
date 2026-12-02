<?php

namespace App\Domain\Parties\Actions;

use App\Domain\Parties\Services\ContactNormalizer;
use App\Domain\Parties\Services\DuplicateDetector;
use App\Domain\Parties\Services\PartyAudit;
use App\Models\User;
use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Support\Facades\DB;

final class PartyWriter
{
    public function __construct(
        private readonly ContactNormalizer $normalizer,
        private readonly DuplicateDetector $duplicates,
        private readonly PartyAudit $audit,
    ) {}

    public function create(User $actor, array $data): int
    {
        return DB::transaction(function () use ($actor, $data): int {
            $matches = $this->duplicates->candidates($data['display_name'], $data['contacts'] ?? []);
            if ($matches->isNotEmpty() && ! ($data['acknowledge_duplicates'] ?? false)) {
                throw new BusinessRuleException(
                    'A party with the same name or contact may already exist. Review the warning and acknowledge it to keep a separate record.',
                    'possible_duplicate_party',
                );
            }

            $id = DB::table('parties')->insertGetId([
                'type' => $data['type'],
                'display_name' => trim($data['display_name']),
                'legal_name' => isset($data['legal_name']) ? trim($data['legal_name']) : null,
                'normalized_name' => $this->normalizer->name($data['display_name']),
                'active' => true,
                'created_by' => $actor->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            foreach ($data['contacts'] ?? [] as $contact) {
                $this->insertContact($id, $contact);
            }
            foreach ($data['addresses'] ?? [] as $address) {
                $this->insertAddress($id, $address);
            }
            foreach ($matches as $match) {
                DB::table('party_duplicate_warnings')->insert([
                    'party_id' => $id,
                    'candidate_party_id' => $match->id,
                    'signals' => json_encode(array_values(array_filter([
                        $match->name_match ? 'name' : null,
                        $match->contact_match ? 'contact' : null,
                    ])), JSON_THROW_ON_ERROR),
                    'status' => 'acknowledged',
                    'reviewed_by' => $actor->id,
                    'reviewed_at' => now(),
                    'review_reason' => 'Created as a separate party after duplicate warning.',
                    'created_at' => now(),
                ]);
            }
            $this->audit->record($actor->id, 'party_created', 'party', $id, [
                'type' => $data['type'], 'duplicate_candidates' => $matches->pluck('id')->all(),
            ]);

            return $id;
        }, 3);
    }

    public function addCustomer(User $actor, int $partyId, array $data): int
    {
        return DB::transaction(function () use ($actor, $partyId, $data): int {
            $party = DB::table('parties')->where('id', $partyId)->lockForUpdate()->first();
            abort_if($party === null, 404);
            $id = DB::table('customers')->insertGetId([
                'party_id' => $partyId,
                'account_number' => strtoupper(trim($data['account_number'])),
                'terms_days' => $data['terms_days'] ?? 0,
                'active' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record($actor->id, 'customer_created', 'customer', $id, ['party_id' => $partyId]);

            return $id;
        }, 3);
    }

    public function addSupplier(User $actor, int $partyId, array $data): int
    {
        return DB::transaction(function () use ($actor, $partyId, $data): int {
            $party = DB::table('parties')->where('id', $partyId)->lockForUpdate()->first();
            abort_if($party === null, 404);
            $id = DB::table('suppliers')->insertGetId([
                'party_id' => $partyId,
                'code' => strtoupper(trim($data['code'])),
                'name' => $party->display_name,
                'payment_terms_days' => $data['payment_terms_days'] ?? 0,
                'tax_reference' => $data['tax_reference'] ?? null,
                'active' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record($actor->id, 'supplier_created', 'supplier', $id, ['party_id' => $partyId]);

            return $id;
        }, 3);
    }

    public function addContact(User $actor, int $partyId, array $data): int
    {
        abort_unless(DB::table('parties')->where('id', $partyId)->exists(), 404);
        $id = $this->insertContact($partyId, $data);
        $this->audit->record($actor->id, 'party_contact_created', 'party', $partyId, ['contact_id' => $id, 'type' => $data['type']]);

        return $id;
    }

    public function addAddress(User $actor, int $partyId, array $data): int
    {
        abort_unless(DB::table('parties')->where('id', $partyId)->exists(), 404);
        $id = $this->insertAddress($partyId, $data);
        $this->audit->record($actor->id, 'party_address_created', 'party', $partyId, ['address_id' => $id, 'type' => $data['type']]);

        return $id;
    }

    public function setStatus(User $actor, int $partyId, bool $active): void
    {
        DB::transaction(function () use ($actor, $partyId, $active): void {
            $party = DB::table('parties')->where('id', $partyId)->lockForUpdate()->first();
            abort_if($party === null, 404);
            DB::table('parties')->where('id', $partyId)->update([
                'active' => $active,
                'deactivated_at' => $active ? null : now(),
                'deactivated_by' => $active ? null : $actor->id,
                'updated_at' => now(),
            ]);
            if (! $active) {
                DB::table('customers')->where('party_id', $partyId)->update(['active' => false, 'updated_at' => now()]);
                DB::table('suppliers')->where('party_id', $partyId)->update(['active' => false, 'updated_at' => now()]);
            }
            $this->audit->record($actor->id, $active ? 'party_activated' : 'party_deactivated', 'party', $partyId);
        }, 3);
    }

    public function setCreditPolicy(User $actor, int $customerId, array $data): int
    {
        return DB::transaction(function () use ($actor, $customerId, $data): int {
            abort_unless(DB::table('customers')->where('id', $customerId)->lockForUpdate()->exists(), 404);
            $to = $data['effective_to'] ?? null;
            if ($to !== null && $to < $data['effective_from']) {
                throw new BusinessRuleException('Effective to must be on or after effective from.', 'invalid_effective_period');
            }
            $overlap = DB::table('customer_credit_policies')->where('customer_id', $customerId)
                ->where('effective_from', '<=', $to ?? '9999-12-31')
                ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $data['effective_from']))
                ->lockForUpdate()->exists();
            if ($overlap) {
                throw new BusinessRuleException('This credit policy overlaps an existing effective period.', 'credit_policy_period_overlap');
            }
            $id = DB::table('customer_credit_policies')->insertGetId([
                'customer_id' => $customerId,
                'eligible' => $data['eligible'] ?? false,
                'credit_limit_minor' => $data['credit_limit_minor'] ?? 0,
                'due_period_days' => $data['due_period_days'] ?? 0,
                'on_hold' => $data['on_hold'] ?? false,
                'hold_reason' => $data['hold_reason'] ?? null,
                'effective_from' => $data['effective_from'],
                'effective_to' => $to,
                'created_by' => $actor->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record($actor->id, 'customer_credit_policy_created', 'customer', $customerId, [
                'policy_id' => $id, 'eligible' => (bool) ($data['eligible'] ?? false),
                'credit_limit_minor' => (int) ($data['credit_limit_minor'] ?? 0), 'on_hold' => (bool) ($data['on_hold'] ?? false),
            ]);

            return $id;
        }, 3);
    }

    public function assignPriceList(User $actor, int $customerId, array $data): int
    {
        return DB::transaction(function () use ($actor, $customerId, $data): int {
            abort_unless(DB::table('customers')->where('id', $customerId)->exists(), 404);
            $list = DB::table('price_lists')->where('id', $data['price_list_id'])->where('kind', 'customer')->first();
            if ($list === null) {
                throw new BusinessRuleException('Only a customer price list can be assigned.', 'invalid_customer_price_list');
            }
            $to = $data['effective_to'] ?? null;
            $overlap = DB::table('customer_price_list_assignments')->where('customer_id', $customerId)
                ->where('price_list_id', $data['price_list_id'])->where('active', true)
                ->where('effective_from', '<=', $to ?? '9999-12-31')
                ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $data['effective_from']))->exists();
            if ($overlap) {
                throw new BusinessRuleException('This price-list assignment overlaps an existing period.', 'customer_price_list_period_overlap');
            }
            $id = DB::table('customer_price_list_assignments')->insertGetId([
                'customer_id' => $customerId, 'price_list_id' => $data['price_list_id'],
                'effective_from' => $data['effective_from'], 'effective_to' => $to, 'active' => true,
                'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record($actor->id, 'customer_price_list_assigned', 'customer', $customerId, ['assignment_id' => $id]);

            return $id;
        }, 3);
    }

    private function insertContact(int $partyId, array $contact): int
    {
        return DB::table('party_contacts')->insertGetId([
            'party_id' => $partyId, 'type' => $contact['type'], 'label' => $contact['label'] ?? null,
            'value' => trim($contact['value']),
            'normalized_value' => $this->normalizer->contact($contact['type'], $contact['value']),
            'primary' => $contact['primary'] ?? false, 'active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function insertAddress(int $partyId, array $address): int
    {
        return DB::table('party_addresses')->insertGetId([
            'party_id' => $partyId, 'type' => $address['type'], 'label' => $address['label'] ?? null,
            'line_1' => trim($address['line_1']), 'line_2' => $address['line_2'] ?? null,
            'city' => $address['city'] ?? null, 'region' => $address['region'] ?? null,
            'postal_code' => $address['postal_code'] ?? null,
            'country_code' => strtoupper($address['country_code'] ?? 'LK'),
            'primary' => $address['primary'] ?? false, 'active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
