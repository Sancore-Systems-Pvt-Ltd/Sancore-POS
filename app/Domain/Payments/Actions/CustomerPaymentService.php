<?php

namespace App\Domain\Payments\Actions;

use App\Domain\Costing\Services\PeriodGuard;
use App\Domain\Parties\Services\AccountLedger;
use App\Domain\Payments\Services\CustomerFunds;
use App\Domain\Sales\Services\AllocateSalesNumber;
use App\Domain\Sessions\Actions\CashSessionService;
use App\Models\User;
use App\Shared\Exceptions\BusinessRuleException;
use App\Shared\Services\OperationsAudit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CustomerPaymentService
{
    public function __construct(
        private readonly AccountLedger $ledger,
        private readonly AllocateSalesNumber $numbers,
        private readonly OperationsAudit $audit,
        private readonly CustomerFunds $funds,
        private readonly CashSessionService $sessions,
    ) {}

    public function record(User $actor, array $data): int
    {
        return DB::transaction(function () use ($actor, $data): int {
            $postingKey = $data['posting_key'] ?? (string) Str::uuid();
            $existing = DB::table('customer_payments')->where('posting_key', $postingKey)->first();
            if ($existing !== null) {
                return (int) $existing->id;
            }
            app(PeriodGuard::class)->assertOpen((string) ($data['effective_date'] ?? now()->toDateString()));
            $customer = DB::table('customers')->where('id', $data['customer_id'])->where('active', true)->lockForUpdate()->first();
            $tender = DB::table('tenders')->where('id', $data['tender_id'])->where('active', true)->lockForUpdate()->first();
            if ($customer === null || $tender === null || $tender->payment_account_id === null) {
                throw new BusinessRuleException('Choose an active customer and configured tender.', 'invalid_customer_payment');
            }
            $account = DB::table('payment_accounts')->where('id', $tender->payment_account_id)
                ->where('active', true)->lockForUpdate()->first();
            if ($account === null || (int) $data['amount_minor'] < 1) {
                throw new BusinessRuleException('Choose an active payment account and a positive amount.', 'invalid_payment_account');
            }
            if ($tender->reference_required && trim((string) ($data['external_reference'] ?? '')) === '') {
                throw new BusinessRuleException('This tender requires external payment evidence.', 'payment_reference_required');
            }
            $sessionId = $this->cashSession($tender->type, $data['register_id'] ?? null, $data['cash_session_id'] ?? null, $actor->id);
            $locationId = (int) ($data['location_id'] ?? 0);
            if ($locationId < 1 && ! empty($data['register_id'])) {
                $locationId = (int) DB::table('registers')->where('id', $data['register_id'])->value('location_id');
            }
            if ($locationId < 1 && ! empty($data['allocations'][0]['invoice_id'])) {
                $locationId = (int) DB::table('sales_invoices')->where('id', $data['allocations'][0]['invoice_id'])->value('location_id');
            }
            $number = ($this->numbers)($locationId, 'PAY');
            $paymentId = DB::table('customer_payments')->insertGetId([
                'posting_key' => $postingKey, 'number' => $number, 'customer_id' => $customer->id,
                'location_id' => $locationId > 0 ? $locationId : null, 'tender_id' => $tender->id, 'payment_account_id' => $account->id,
                'register_id' => $data['register_id'] ?? null, 'cash_session_id' => $sessionId,
                'currency' => $account->currency, 'amount_minor' => $data['amount_minor'],
                'external_reference' => trim((string) ($data['external_reference'] ?? '')) ?: null,
                'status' => 'recorded', 'receivable_entry_id' => null, 'recorded_by' => $actor->id,
                'recorded_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $entry = $this->ledger->recordReceivable($actor, (int) $customer->id, [
                'kind' => empty($data['allocations']) ? 'advance' : 'payment', 'direction' => 'credit',
                'document_number' => $number, 'source_type' => 'customer_payment', 'source_id' => $paymentId,
                'effective_date' => $data['effective_date'] ?? now()->toDateString(), 'currency' => $account->currency,
                'amount_minor' => $data['amount_minor'],
            ]);
            DB::table('customer_payments')->where('id', $paymentId)->update(['receivable_entry_id' => $entry]);

            foreach ($data['allocations'] ?? [] as $allocation) {
                $this->allocate($actor, $paymentId, (int) $allocation['invoice_id'], (int) $allocation['amount_minor'], $data['effective_date'] ?? now()->toDateString());
            }
            if ($tender->type === 'cash') {
                DB::table('cash_movements')->insert([
                    'cash_session_id' => $sessionId, 'direction' => 'in', 'category' => 'customer_payment',
                    'amount_minor' => $data['amount_minor'], 'source_type' => 'customer_payment', 'source_id' => $paymentId,
                    'reference' => $number, 'operator_id' => $actor->id, 'confirmed_at' => now(),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $this->audit->record($actor->id, 'PAY', 'customer_payment_recorded', 'customer_payment', $paymentId, [
                'number' => $number, 'amount_minor' => (int) $data['amount_minor'],
            ]);

            return $paymentId;
        }, 3);
    }

    /**
     * Applies part of a recorded receipt to an open invoice of the same customer (FR-PAY-03).
     * The amount may not exceed what is unallocated on the payment or outstanding on the invoice.
     */
    public function allocate(User $actor, int $paymentId, int $invoiceId, int $amountMinor, ?string $effectiveDate = null): int
    {
        return DB::transaction(function () use ($actor, $paymentId, $invoiceId, $amountMinor, $effectiveDate): int {
            app(PeriodGuard::class)->assertOpen($effectiveDate ?? now()->toDateString());
            $payment = DB::table('customer_payments')->where('id', $paymentId)->where('status', 'recorded')->lockForUpdate()->first();
            $invoice = DB::table('sales_invoices')->where('id', $invoiceId)->where('status', 'posted')->lockForUpdate()->first();
            if ($payment === null || $invoice === null || (int) $payment->customer_id !== (int) $invoice->customer_id || $amountMinor < 1) {
                throw new BusinessRuleException('The payment cannot be allocated to this invoice.', 'invalid_payment_allocation');
            }
            if ($amountMinor > $this->funds->paymentAvailable($paymentId)) {
                throw new BusinessRuleException('The amount is more than is left unallocated on this payment.', 'allocation_exceeds_payment');
            }
            if ($amountMinor > $this->funds->invoiceOutstanding($invoice)) {
                throw new BusinessRuleException("The amount is more than is outstanding on invoice {$invoice->number}.", 'allocation_exceeds_invoice');
            }
            $ledgerAllocation = $this->ledger->allocateReceivable(
                $actor, (int) $invoice->receivable_entry_id, (int) $payment->receivable_entry_id,
                $amountMinor, $effectiveDate ?? now()->toDateString(),
            );
            $id = DB::table('customer_payment_allocations')->insertGetId([
                'customer_payment_id' => $paymentId, 'sales_invoice_id' => $invoiceId,
                'receivable_allocation_id' => $ledgerAllocation, 'amount_minor' => $amountMinor, 'created_at' => now(),
            ]);
            $this->audit->record($actor->id, 'PAY', 'payment_allocated', 'customer_payment', $paymentId, [
                'allocation_id' => $id, 'invoice_id' => $invoiceId, 'invoice_number' => $invoice->number, 'amount_minor' => $amountMinor,
            ]);

            return $id;
        }, 3);
    }

    /**
     * Unapplies an allocation by a linked reversal: both the payment allocation and its ledger
     * allocation are marked reversed, the amount returns to the payment as an advance, and the
     * invoice becomes outstanding again. Nothing is deleted (FR-PAY-05).
     */
    public function unapply(User $actor, int $allocationId, string $reason): void
    {
        DB::transaction(function () use ($actor, $allocationId, $reason): void {
            $allocation = DB::table('customer_payment_allocations')->where('id', $allocationId)->lockForUpdate()->first();
            if ($allocation === null || $allocation->reversed_at !== null) {
                throw new BusinessRuleException('Only an active allocation can be unapplied.', 'allocation_not_active');
            }
            if (trim($reason) === '') {
                throw new BusinessRuleException('Give a reason for unapplying the payment.', 'unapply_reason_required');
            }
            $payment = DB::table('customer_payments')->where('id', $allocation->customer_payment_id)->lockForUpdate()->first();
            if ($payment === null || $payment->status !== 'recorded') {
                throw new BusinessRuleException('Allocations of a reversed payment cannot be changed.', 'payment_not_recorded');
            }
            DB::table('customer_payment_allocations')->where('id', $allocationId)->update([
                'reversed_at' => now(), 'reversed_by' => $actor->id, 'reversal_reason' => trim($reason),
            ]);
            DB::table('customer_receivable_allocations')->where('id', $allocation->receivable_allocation_id)->whereNull('reversed_at')->update([
                'reversed_at' => now(), 'reversed_by' => $actor->id, 'reversal_reason' => trim($reason),
            ]);
            $this->audit->record($actor->id, 'PAY', 'payment_unapplied', 'customer_payment', (int) $payment->id, [
                'allocation_id' => $allocationId, 'invoice_id' => (int) $allocation->sales_invoice_id,
                'amount_minor' => (int) $allocation->amount_minor, 'reason' => trim($reason),
            ]);
        }, 3);
    }

    public function reverse(User $actor, int $paymentId, string $reason): int
    {
        return DB::transaction(function () use ($actor, $paymentId, $reason): int {
            $payment = DB::table('customer_payments')->where('id', $paymentId)->lockForUpdate()->first();
            if ($payment === null || $payment->status !== 'recorded') {
                throw new BusinessRuleException('Only a recorded payment can be reversed.', 'payment_not_reversible');
            }
            if (trim($reason) === '') {
                throw new BusinessRuleException('Give a reason for the reversal.', 'reversal_reason_required');
            }
            $tenderType = DB::table('tenders')->where('id', $payment->tender_id)->value('type');
            $payoutSession = null;
            if ($tenderType === 'cash') {
                // Cash is paid back from the drawer the actor is using now, never from an earlier, possibly closed, session.
                $payoutSession = $this->sessions->openSessionFor($actor);
                if ($payoutSession === null) {
                    throw new BusinessRuleException('Open your cash session before reversing a cash payment; the cash is paid out from your drawer.', 'open_cash_session_required');
                }
                $payoutSession = DB::table('cash_sessions')->where('id', $payoutSession->id)->lockForUpdate()->first();
                if ((int) $payment->amount_minor > $this->sessions->expected((int) $payoutSession->id)) {
                    throw new BusinessRuleException('Your drawer does not hold enough cash for this reversal.', 'insufficient_drawer_cash');
                }
            }
            $ledgerAllocationIds = DB::table('customer_payment_allocations')->where('customer_payment_id', $paymentId)
                ->whereNull('reversed_at')->pluck('receivable_allocation_id');
            DB::table('customer_payment_allocations')->where('customer_payment_id', $paymentId)->whereNull('reversed_at')
                ->update(['reversed_at' => now(), 'reversed_by' => $actor->id, 'reversal_reason' => trim($reason)]);
            DB::table('customer_receivable_allocations')->whereIn('id', $ledgerAllocationIds)->whereNull('reversed_at')->update([
                'reversed_at' => now(), 'reversed_by' => $actor->id, 'reversal_reason' => trim($reason),
            ]);
            $locationId = (int) ($payment->location_id ?? ($payment->register_id
                ? DB::table('registers')->where('id', $payment->register_id)->value('location_id')
                : DB::table('locations')->where('active', true)->orderBy('id')->value('id')));
            $number = ($this->numbers)($locationId, 'PAYR');
            $reversalId = DB::table('customer_payments')->insertGetId([
                'posting_key' => (string) Str::uuid(), 'number' => $number, 'customer_id' => $payment->customer_id,
                'tender_id' => $payment->tender_id, 'payment_account_id' => $payment->payment_account_id,
                'location_id' => $payment->location_id,
                'register_id' => $payoutSession?->register_id ?? $payment->register_id, 'cash_session_id' => $payoutSession?->id,
                'currency' => $payment->currency, 'amount_minor' => $payment->amount_minor,
                'external_reference' => $payment->external_reference, 'status' => 'reversal',
                'recorded_by' => $actor->id, 'recorded_at' => now(), 'reversal_of_id' => $paymentId,
                'reversal_reason' => trim($reason), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $entry = $this->ledger->recordReceivable($actor, (int) $payment->customer_id, [
                'kind' => 'correction', 'direction' => 'debit', 'document_number' => $number,
                'source_type' => 'customer_payment_reversal', 'source_id' => $reversalId,
                'effective_date' => now()->toDateString(), 'currency' => $payment->currency,
                'amount_minor' => $payment->amount_minor,
            ]);
            DB::table('customer_payments')->where('id', $reversalId)->update(['receivable_entry_id' => $entry]);
            DB::table('customer_payments')->where('id', $paymentId)->update(['status' => 'reversed', 'updated_at' => now()]);
            if ($payoutSession !== null) {
                DB::table('cash_movements')->insert([
                    'cash_session_id' => $payoutSession->id, 'related_session_id' => $payment->cash_session_id,
                    'direction' => 'out', 'category' => 'payment_reversal',
                    'amount_minor' => $payment->amount_minor, 'source_type' => 'customer_payment_reversal', 'source_id' => $reversalId,
                    'reference' => $number, 'reason' => trim($reason), 'operator_id' => $actor->id,
                    'confirmed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $this->audit->record($actor->id, 'PAY', 'customer_payment_reversed', 'customer_payment', $paymentId, [
                'reversal_id' => $reversalId, 'reason' => trim($reason),
            ]);

            return $reversalId;
        }, 3);
    }

    private function cashSession(string $tenderType, ?int $registerId, ?int $sessionId, int $actorId): ?int
    {
        if ($tenderType !== 'cash') {
            return null;
        }
        $session = DB::table('cash_sessions')->where('id', $sessionId)->where('register_id', $registerId)
            ->where('cashier_id', $actorId)->where('status', 'open')->lockForUpdate()->first();
        if ($session === null) {
            throw new BusinessRuleException('An open assigned cash session is required.', 'open_cash_session_required');
        }

        return (int) $session->id;
    }
}
