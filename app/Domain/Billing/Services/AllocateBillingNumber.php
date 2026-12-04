<?php

namespace App\Domain\Billing\Services;

use Illuminate\Support\Facades\DB;

final class AllocateBillingNumber
{
    public function allocate(string $type): string
    {
        $type = strtoupper($type);
        DB::table('supplier_billing_sequences')->insertOrIgnore([
            'document_type' => $type,
            'next_number' => 1,
        ]);
        $sequence = DB::table('supplier_billing_sequences')
            ->where('document_type', $type)->lockForUpdate()->first();
        DB::table('supplier_billing_sequences')->where('document_type', $type)
            ->update(['next_number' => $sequence->next_number + 1]);

        return $type.'-'.str_pad((string) $sequence->next_number, 6, '0', STR_PAD_LEFT);
    }
}
