<?php

namespace App\Organization;

use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

final class AllocateDocumentNumber
{
    public function __invoke(int $registerId, string $documentType): string
    {
        $documentType = strtoupper($documentType);

        if (! preg_match('/\A[A-Z][A-Z0-9]{0,11}\z/', $documentType)) {
            throw new InvalidArgumentException('Invalid document type code.');
        }

        if (DB::transactionLevel() === 0) {
            throw new LogicException('Allocate document numbers inside the posting transaction.');
        }

        // Lock the parent before checking or creating the sequence row.
        $register = DB::table('registers')->where('id', $registerId)->lockForUpdate()->first();

        if ($register === null || ! $register->active) {
            throw new BusinessRuleException('Select an active register.');
        }

        $location = DB::table('locations')->where('id', $register->location_id)->sharedLock()->first();

        if ($location === null || ! $location->active) {
            throw new BusinessRuleException('Select a register at an active location.');
        }

        $key = ['register_id' => $registerId, 'document_type' => $documentType];
        $sequence = DB::table('document_sequences')->where($key);
        $current = $sequence->lockForUpdate()->first();
        $next = $current->next_number ?? $register->first_document_number;

        if ($current === null) {
            DB::table('document_sequences')->insert($key + ['next_number' => $next + 1]);
        } else {
            $sequence->increment('next_number');
        }

        $prefix = $register->number_prefix === null ? '' : $register->number_prefix.'-';

        return sprintf('%s%s-R%d-%06d', $prefix, $documentType, $registerId, $next);
    }
}
