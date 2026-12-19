<?php

namespace App\Domain\Parties\Actions;

use App\Domain\Parties\Queries\CustomerDirectory;
use App\Models\User;
use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Support\Facades\DB;

/**
 * Registers a walk-in customer at the counter with just a name and a mobile number (email optional). A mobile number
 * identifies one customer: if it is already registered, the existing customer must be used instead.
 */
final class QuickCustomerRegistration
{
    public function __construct(
        private readonly PartyWriter $parties,
        private readonly CustomerDirectory $directory,
    ) {}

    /** @param array{name: string, phone: string, email?: string|null} $data */
    public function register(User $actor, array $data): object
    {
        $digits = (string) preg_replace('/\D/', '', $data['phone']);
        if (strlen($digits) < 7 || strlen($digits) > 15) {
            throw new BusinessRuleException('Enter a mobile number with 7 to 15 digits.', 'customer_phone_invalid');
        }

        return DB::transaction(function () use ($actor, $data): object {
            // Serialise registrations so two counters cannot register the same number at once.
            DB::table('business_settings')->where('id', 1)->lockForUpdate()->first();
            $existing = $this->directory->byPhone($data['phone']);
            if ($existing !== null) {
                throw new BusinessRuleException(
                    "This mobile number is already registered to {$existing->display_name} ({$existing->account_number}). Select that customer instead.",
                    'customer_phone_exists',
                );
            }

            $contacts = [['type' => 'phone', 'label' => 'Mobile', 'value' => trim($data['phone']), 'primary' => true]];
            if (trim((string) ($data['email'] ?? '')) !== '') {
                $contacts[] = ['type' => 'email', 'label' => 'Email', 'value' => trim((string) $data['email']), 'primary' => true];
            }
            // Different people often share a name, so a name match alone is not a reason to refuse.
            $partyId = $this->parties->create($actor, [
                'type' => 'individual', 'display_name' => trim($data['name']), 'contacts' => $contacts, 'acknowledge_duplicates' => true,
            ]);
            $customerId = $this->parties->addCustomer($actor, $partyId, ['account_number' => $this->nextAccountNumber()]);

            return $this->directory->find($customerId);
        }, 3);
    }

    private function nextAccountNumber(): string
    {
        $next = (int) DB::table('customers')->max('id') + 1;
        do {
            $number = 'C-'.str_pad((string) $next, 6, '0', STR_PAD_LEFT);
            $next++;
        } while (DB::table('customers')->where('account_number', $number)->exists());

        return $number;
    }
}
