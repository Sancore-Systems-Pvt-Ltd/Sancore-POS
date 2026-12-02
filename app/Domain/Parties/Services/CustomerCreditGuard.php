<?php

namespace App\Domain\Parties\Services;

use App\Shared\Exceptions\BusinessRuleException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class CustomerCreditGuard
{
    public function __construct(private readonly PartyStatement $statements) {}

    public function authorize(int $customerId, int $newAmountMinor, string $date): array
    {
        $customer = DB::table('customers as customer')->join('parties as party', 'party.id', '=', 'customer.party_id')
            ->where('customer.id', $customerId)->lockForUpdate()
            ->first(['customer.id', 'customer.active as customer_active', 'party.active as party_active']);
        if ($customer === null) {
            throw new BusinessRuleException('A named customer is required for credit.', 'named_customer_required');
        }
        if (! $customer->customer_active || ! $customer->party_active) {
            throw new BusinessRuleException('Credit cannot be posted for an inactive customer.', 'inactive_customer_credit');
        }
        $policy = DB::table('customer_credit_policies')->where('customer_id', $customerId)
            ->where('effective_from', '<=', $date)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $date))
            ->orderByDesc('effective_from')->lockForUpdate()->first();
        if ($policy === null || ! $policy->eligible) {
            throw new BusinessRuleException('This customer is not eligible for credit.', 'customer_not_credit_eligible');
        }
        if ($policy->on_hold) {
            throw new BusinessRuleException('This customer account is on credit hold.', 'customer_credit_hold');
        }
        $balance = max(0, (int) $this->statements->receivable($customerId, $date)['balance_minor']);
        if ($balance + $newAmountMinor > (int) $policy->credit_limit_minor) {
            throw new BusinessRuleException('This sale would exceed the customer credit limit.', 'customer_credit_limit_exceeded');
        }

        return [
            'policy_id' => $policy->id,
            'due_date' => CarbonImmutable::parse($date)->addDays((int) $policy->due_period_days)->toDateString(),
            'available_minor' => (int) $policy->credit_limit_minor - $balance,
        ];
    }
}
