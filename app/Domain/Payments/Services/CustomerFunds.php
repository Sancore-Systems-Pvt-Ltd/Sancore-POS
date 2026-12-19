<?php

namespace App\Domain\Payments\Services;

use App\Domain\Parties\Services\PartyStatement;
use Illuminate\Support\Facades\DB;

/**
 * Derived balances for customer receipts, credits and invoices (BR-06, BR-08).
 * Every figure is recalculated from posted entries and non-reversed allocations; nothing is cached.
 */
final class CustomerFunds
{
    public function __construct(private readonly PartyStatement $statements) {}

    /** Unallocated amount of a recorded customer receipt (an advance once nothing is left to allocate). */
    public function paymentAvailable(int $paymentId): int
    {
        $payment = DB::table('customer_payments')->where('id', $paymentId)->first();
        if ($payment === null || $payment->status !== 'recorded') {
            return 0;
        }
        $allocated = (int) DB::table('customer_payment_allocations')->where('customer_payment_id', $paymentId)
            ->whereNull('reversed_at')->sum('amount_minor');

        return max(0, (int) $payment->amount_minor - $allocated);
    }

    /** Posted credit amount less invoice applications and confirmed refunds that are not reversed. */
    public function creditAvailable(int $creditId): int
    {
        $credit = DB::table('credit_notes')->where('id', $creditId)->first();
        if ($credit === null || $credit->status !== 'posted') {
            return 0;
        }
        $used = (int) DB::table('credit_note_uses')->where('credit_note_id', $creditId)->whereNull('reversed_at')->sum('amount_minor');

        return max(0, (int) $credit->amount_minor - $used);
    }

    /** Remaining amount owed on a posted invoice. Walk-in counter sales are settled at posting. */
    public function invoiceOutstanding(object|int $invoice): int
    {
        $invoice = is_int($invoice) ? DB::table('sales_invoices')->where('id', $invoice)->first() : $invoice;
        if ($invoice === null || $invoice->receivable_entry_id === null) {
            return 0;
        }
        $allocated = (int) DB::table('customer_receivable_allocations')->where('debit_entry_id', $invoice->receivable_entry_id)
            ->whereNull('reversed_at')->sum('amount_minor');

        return max(0, (int) $invoice->total_minor - $allocated);
    }

    /** Paid, partially paid, unpaid or overdue — independent of fulfilment status (FR-SAL-08). */
    public function paymentStatus(object $invoice, ?string $today = null): string
    {
        if (($invoice->status ?? 'posted') === 'voided') {
            return 'voided';
        }
        $outstanding = $this->invoiceOutstanding($invoice);
        if ($outstanding === 0) {
            return 'paid';
        }
        if ($invoice->due_date !== null && $invoice->due_date < ($today ?? now()->toDateString())) {
            return 'overdue';
        }

        return $outstanding < (int) $invoice->total_minor ? 'partially_paid' : 'unpaid';
    }

    /** What a named customer can use at the counter: credit headroom, advances and credit notes. */
    public function forCustomer(int $customerId, ?string $date = null): array
    {
        $date ??= now()->toDateString();
        $policy = DB::table('customer_credit_policies')->where('customer_id', $customerId)
            ->where('effective_from', '<=', $date)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $date))
            ->orderByDesc('effective_from')->first();
        $balance = max(0, (int) $this->statements->receivable($customerId, $date)['balance_minor']);
        $advances = DB::table('customer_payments')->where('customer_id', $customerId)->where('status', 'recorded')
            ->orderBy('id')->get(['id', 'number', 'amount_minor', 'recorded_at'])
            ->map(fn ($payment) => ['id' => (int) $payment->id, 'number' => $payment->number,
                'amount_minor' => (int) $payment->amount_minor, 'available_minor' => $this->paymentAvailable((int) $payment->id)])
            ->filter(fn (array $payment) => $payment['available_minor'] > 0)->values()->all();
        $credits = DB::table('credit_notes')->where('customer_id', $customerId)->where('status', 'posted')
            ->orderBy('id')->get(['id', 'number', 'amount_minor'])
            ->map(fn ($credit) => ['id' => (int) $credit->id, 'number' => $credit->number,
                'amount_minor' => (int) $credit->amount_minor, 'available_minor' => $this->creditAvailable((int) $credit->id)])
            ->filter(fn (array $credit) => $credit['available_minor'] > 0)->values()->all();

        return [
            'credit' => [
                'eligible' => (bool) ($policy?->eligible ?? false),
                'on_hold' => (bool) ($policy?->on_hold ?? false),
                'limit_minor' => (int) ($policy?->credit_limit_minor ?? 0),
                'balance_minor' => $balance,
                'available_minor' => $policy !== null && $policy->eligible && ! $policy->on_hold
                    ? max(0, (int) $policy->credit_limit_minor - $balance) : 0,
            ],
            'advances' => $advances,
            'credit_notes' => $credits,
        ];
    }
}
