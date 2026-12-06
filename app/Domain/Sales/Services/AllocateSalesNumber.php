<?php

namespace App\Domain\Sales\Services;

use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

final class AllocateSalesNumber
{
    public function __invoke(int $locationId, string $type): string
    {
        $type = strtoupper($type);
        if (! preg_match('/\A[A-Z][A-Z0-9]{0,11}\z/', $type)) {
            throw new InvalidArgumentException('Invalid sales document type.');
        }
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Allocate sales numbers inside a transaction.');
        }
        $location = DB::table('locations')->where('id', $locationId)->lockForUpdate()->first();
        if ($location === null || ! $location->active) {
            throw new BusinessRuleException('Select an active location.', 'inactive_location');
        }
        $key = ['location_id' => $locationId, 'document_type' => $type];
        $sequence = DB::table('sales_document_sequences')->where($key)->lockForUpdate()->first();
        $next = (int) ($sequence->next_number ?? 1);
        if ($sequence === null) {
            DB::table('sales_document_sequences')->insert($key + ['next_number' => 2]);
        } else {
            DB::table('sales_document_sequences')->where($key)->increment('next_number');
        }

        return sprintf('%s-%s-%06d', $type, strtoupper((string) $location->code), $next);
    }
}
