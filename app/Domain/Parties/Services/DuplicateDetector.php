<?php

namespace App\Domain\Parties\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class DuplicateDetector
{
    public function __construct(private readonly ContactNormalizer $normalizer) {}

    /** @return Collection<int, object> */
    public function candidates(string $displayName, array $contacts, ?int $exceptPartyId = null): Collection
    {
        $normalizedName = $this->normalizer->name($displayName);
        $normalizedContacts = collect($contacts)
            ->filter(fn (array $contact): bool => isset($contact['type'], $contact['value']))
            ->map(fn (array $contact): string => $this->normalizer->contact($contact['type'], $contact['value']))
            ->filter()->unique()->values();

        $query = DB::table('parties as party')
            ->leftJoin('party_contacts as contact', 'contact.party_id', '=', 'party.id')
            ->where(function ($query) use ($normalizedName, $normalizedContacts): void {
                $query->where('party.normalized_name', $normalizedName);
                if ($normalizedContacts->isNotEmpty()) {
                    $query->orWhereIn('contact.normalized_value', $normalizedContacts);
                }
            });
        if ($exceptPartyId !== null) {
            $query->where('party.id', '<>', $exceptPartyId);
        }

        return $query->select('party.id', 'party.display_name')
            ->selectRaw('MAX(CASE WHEN party.normalized_name = ? THEN 1 ELSE 0 END) as name_match', [$normalizedName])
            ->selectRaw('MAX(CASE WHEN contact.normalized_value IN ('.($normalizedContacts->isEmpty() ? "''" : implode(',', array_fill(0, $normalizedContacts->count(), '?'))).') THEN 1 ELSE 0 END) as contact_match', $normalizedContacts->all())
            ->groupBy('party.id', 'party.display_name')->orderBy('party.id')->get();
    }
}
