<?php

namespace App\Domain\Purchasing\Services;

use Illuminate\Support\Facades\DB;

final class AllocatePurchasingNumber
{
    public function allocate(int $locationId, string $documentType): string
    {
        $location = DB::table('locations')->where('id', $locationId)->lockForUpdate()->first();
        if ($location === null) {
            throw new \InvalidArgumentException('The purchasing location does not exist.');
        }

        DB::table('purchasing_document_sequences')->insertOrIgnore([
            'location_id' => $locationId,
            'document_type' => $documentType,
            'next_number' => 1,
        ]);
        $sequence = DB::table('purchasing_document_sequences')
            ->where('location_id', $locationId)
            ->where('document_type', $documentType)
            ->lockForUpdate()
            ->first();
        $number = (int) $sequence->next_number;
        DB::table('purchasing_document_sequences')
            ->where('location_id', $locationId)
            ->where('document_type', $documentType)
            ->update(['next_number' => $number + 1]);

        return sprintf('%s-%s-%06d', strtoupper($documentType), strtoupper($location->code), $number);
    }
}
