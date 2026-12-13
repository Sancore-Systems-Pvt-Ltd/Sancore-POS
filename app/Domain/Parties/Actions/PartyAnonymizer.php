<?php

namespace App\Domain\Parties\Actions;

use App\Models\User;
use App\Shared\Exceptions\BusinessRuleException;
use App\Shared\Services\OperationsAudit;
use Illuminate\Support\Facades\DB;

final class PartyAnonymizer
{
    public function __construct(private readonly OperationsAudit $audit) {}

    public function anonymizeCustomer(User $actor, int $customerId, string $reason): void
    {
        DB::transaction(function () use ($actor, $customerId, $reason): void {
            $customer = DB::table('customers')->where('id', $customerId)->lockForUpdate()->first();
            if ($customer === null) {
                throw new BusinessRuleException('Customer not found.', 'customer_not_found');
            }

            $label = 'Anonymized Customer #'.$customer->party_id;
            DB::table('parties')->where('id', $customer->party_id)->update([
                'display_name' => $label,
                'normalized_name' => mb_strtolower($label),
                'active' => false,
                'updated_at' => now(),
            ]);
            DB::table('party_contacts')->where('party_id', $customer->party_id)->update([
                'label' => 'Redacted',
                'value' => 'Redacted',
                'normalized_value' => 'redacted',
                'active' => false,
            ]);
            DB::table('party_addresses')->where('party_id', $customer->party_id)->update([
                'label' => 'Redacted',
                'line_1' => 'Redacted',
                'city' => 'Redacted',
            ]);
            DB::table('customers')->where('id', $customerId)->update([
                'active' => false,
            ]);

            $retentionDays = DB::table('business_settings')->where('id', 1)->value('retention_days');
            $this->audit->record($actor->id, 'PAR', 'customer_anonymized', 'customer', $customerId, [
                'reason' => $reason,
                'retention_days' => $retentionDays === null ? null : (int) $retentionDays,
            ]);
        }, 3);
    }
}
