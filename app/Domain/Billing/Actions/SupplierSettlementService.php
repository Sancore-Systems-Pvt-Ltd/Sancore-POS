<?php

namespace App\Domain\Billing\Actions;

use App\Domain\Billing\Services\AllocateBillingNumber;
use App\Domain\Billing\Services\BillingAudit;
use App\Domain\Costing\Services\PeriodGuard;
use App\Domain\Parties\Services\AccountLedger;
use App\Models\User;
use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Support\Facades\DB;

final class SupplierSettlementService
{
    public function __construct(
        private readonly AllocateBillingNumber $numbers,
        private readonly BillingAudit $audit,
        private readonly AccountLedger $ledger,
    ) {}

    public function recordPayment(User $actor, array $data): int
    {
        app(PeriodGuard::class)->assertOpen((string) $data['payment_date']);

        return DB::transaction(function () use ($actor, $data): int {
            $supplier = $this->activeSupplier((int) $data['supplier_id']);
            $amount = (int) $data['amount_minor'];
            $allocations = $this->normalizeAllocations($data['allocations'] ?? []);
            $allocated = array_sum($allocations);
            if ($amount <= 0 || $allocated > $amount) {
                throw new BusinessRuleException('Payment allocations cannot exceed a positive payment amount.', 'invalid_supplier_payment_amount');
            }
            $currency = DB::table('business_settings')->where('id', 1)->value('currency') ?? 'LKR';
            $number = $this->numbers->allocate('PAY');
            $paymentEntry = null;
            if ($allocated > 0) {
                $paymentEntry = $this->ledger->recordPayable($actor, $supplier->id, [
                    'kind' => 'payment', 'direction' => 'debit', 'document_number' => $number,
                    'source_type' => 'supplier_payment', 'source_id' => null,
                    'effective_date' => $data['payment_date'], 'currency' => $currency, 'amount_minor' => $allocated,
                ]);
            }
            $advance = $amount - $allocated;
            $advanceEntry = null;
            if ($advance > 0) {
                $advanceEntry = $this->ledger->recordPayable($actor, $supplier->id, [
                    'kind' => 'advance', 'direction' => 'debit', 'document_number' => $number.'-ADV',
                    'source_type' => 'supplier_payment_advance', 'source_id' => null,
                    'effective_date' => $data['payment_date'], 'currency' => $currency, 'amount_minor' => $advance,
                ]);
            }
            $paymentId = DB::table('supplier_payments')->insertGetId([
                'number' => $number, 'supplier_id' => $supplier->id, 'payment_date' => $data['payment_date'],
                'method' => $data['method'], 'account' => $data['account'], 'reference' => $data['reference'] ?? null,
                'currency' => $currency, 'amount_minor' => $amount, 'allocated_minor' => $allocated,
                'advance_minor' => $advance, 'status' => 'posted', 'payment_entry_id' => $paymentEntry,
                'advance_entry_id' => $advanceEntry, 'created_by' => $actor->id, 'created_at' => now(),
            ]);
            if ($paymentEntry !== null) {
                DB::table('supplier_payable_entries')->where('id', $paymentEntry)->update(['source_id' => $paymentId]);
            }
            if ($advanceEntry !== null) {
                DB::table('supplier_payable_entries')->where('id', $advanceEntry)->update(['source_id' => $paymentId]);
            }
            foreach ($allocations as $billId => $allocationAmount) {
                $bill = $this->postedBillForSupplier((int) $billId, $supplier->id);
                $ledgerAllocation = $this->ledger->allocatePayable(
                    $actor, $paymentEntry, (int) $bill->payable_entry_id, $allocationAmount, $data['payment_date'],
                );
                DB::table('supplier_payment_allocations')->insert([
                    'supplier_payment_id' => $paymentId, 'supplier_bill_id' => $billId,
                    'payable_allocation_id' => $ledgerAllocation, 'amount_minor' => $allocationAmount,
                ]);
            }
            $this->audit->record($actor->id, 'supplier_payment_recorded', 'supplier_payment', $paymentId, [
                'amount_minor' => $amount, 'allocated_minor' => $allocated, 'advance_minor' => $advance,
            ]);

            return $paymentId;
        }, 3);
    }

    public function recordCredit(User $actor, array $data): int
    {
        app(PeriodGuard::class)->assertOpen((string) $data['credit_date']);

        return DB::transaction(function () use ($actor, $data): int {
            $supplier = $this->activeSupplier((int) $data['supplier_id']);
            $amount = (int) $data['amount_minor'];
            if ($amount <= 0) {
                throw new BusinessRuleException('Vendor credit amount must be greater than zero.', 'invalid_vendor_credit_amount');
            }
            if (! empty($data['supplier_return_id'])) {
                $return = DB::table('supplier_returns')->where('id', $data['supplier_return_id'])->lockForUpdate()->first();
                if ($return === null || (int) $return->supplier_id !== (int) $supplier->id || $return->status !== 'dispatched') {
                    throw new BusinessRuleException('Vendor credits may reference only a dispatched return for this supplier.', 'invalid_vendor_credit_return');
                }
            }
            $currency = DB::table('business_settings')->where('id', 1)->value('currency') ?? 'LKR';
            $number = $this->numbers->allocate('VCR');
            $creditId = DB::table('vendor_credits')->insertGetId([
                'number' => $number, 'supplier_id' => $supplier->id,
                'supplier_return_id' => $data['supplier_return_id'] ?? null,
                'supplier_reference' => $data['supplier_reference'] ?? null,
                'credit_date' => $data['credit_date'], 'currency' => $currency,
                'amount_minor' => $amount, 'status' => 'open', 'payable_entry_id' => null,
                'created_by' => $actor->id, 'created_at' => now(),
            ]);
            $entryId = $this->ledger->recordPayable($actor, $supplier->id, [
                'kind' => 'credit', 'direction' => 'debit', 'document_number' => $number,
                'source_type' => 'vendor_credit', 'source_id' => $creditId,
                'effective_date' => $data['credit_date'], 'currency' => $currency, 'amount_minor' => $amount,
            ]);
            DB::table('vendor_credits')->where('id', $creditId)->update(['payable_entry_id' => $entryId]);
            $this->audit->record($actor->id, 'vendor_credit_recorded', 'vendor_credit', $creditId, [
                'amount_minor' => $amount, 'supplier_return_id' => $data['supplier_return_id'] ?? null,
            ]);

            return $creditId;
        }, 3);
    }

    public function applyAdvance(User $actor, int $paymentId, array $data): int
    {
        app(PeriodGuard::class)->assertOpen((string) $data['effective_date']);

        return DB::transaction(function () use ($actor, $paymentId, $data): int {
            $payment = DB::table('supplier_payments')->where('id', $paymentId)->lockForUpdate()->first();
            abort_if($payment === null, 404);
            if ($payment->status !== 'posted' || $payment->advance_entry_id === null) {
                throw new BusinessRuleException('This payment has no available supplier advance.', 'supplier_advance_unavailable');
            }
            $amount = (int) $data['amount_minor'];
            $used = (int) DB::table('supplier_payable_allocations')
                ->where('debit_entry_id', $payment->advance_entry_id)->whereNull('reversed_at')->sum('amount_minor');
            $remaining = (int) DB::table('supplier_payable_entries')->where('id', $payment->advance_entry_id)->value('amount_minor') - $used;
            if ($amount <= 0 || $amount > $remaining) {
                throw new BusinessRuleException('Advance allocation exceeds its remaining amount.', 'supplier_advance_exceeds_remaining');
            }
            $bill = $this->postedBillForSupplier((int) $data['supplier_bill_id'], (int) $payment->supplier_id);
            $ledgerAllocation = $this->ledger->allocatePayable(
                $actor, (int) $payment->advance_entry_id, (int) $bill->payable_entry_id, $amount, $data['effective_date'],
            );
            $allocationId = DB::table('supplier_payment_allocations')->insertGetId([
                'supplier_payment_id' => $paymentId, 'supplier_bill_id' => $bill->id,
                'payable_allocation_id' => $ledgerAllocation, 'amount_minor' => $amount,
            ]);
            DB::table('supplier_payments')->where('id', $paymentId)->update([
                'allocated_minor' => (int) $payment->allocated_minor + $amount,
                'advance_minor' => (int) $payment->advance_minor - $amount,
            ]);
            $this->audit->record($actor->id, 'supplier_advance_applied', 'supplier_payment', $paymentId, [
                'allocation_id' => $allocationId, 'supplier_bill_id' => $bill->id,
                'amount_minor' => $amount, 'remaining_advance_minor' => (int) $payment->advance_minor - $amount,
            ]);

            return $allocationId;
        }, 3);
    }

    public function applyCredit(User $actor, int $creditId, array $data): int
    {
        app(PeriodGuard::class)->assertOpen((string) $data['effective_date']);

        return DB::transaction(function () use ($actor, $creditId, $data): int {
            $credit = DB::table('vendor_credits')->where('id', $creditId)->lockForUpdate()->first();
            abort_if($credit === null, 404);
            if ($credit->status === 'reversed') {
                throw new BusinessRuleException('A reversed vendor credit cannot be used.', 'vendor_credit_reversed');
            }
            $bill = $this->postedBillForSupplier((int) $data['supplier_bill_id'], (int) $credit->supplier_id);
            $amount = (int) $data['amount_minor'];
            if ($amount <= 0 || $amount > $this->remainingCredit($credit)) {
                throw new BusinessRuleException('Vendor credit use exceeds its remaining amount.', 'vendor_credit_exceeds_remaining');
            }
            $allocationId = $this->ledger->allocatePayable(
                $actor, (int) $credit->payable_entry_id, (int) $bill->payable_entry_id, $amount, $data['effective_date'],
            );
            $useId = DB::table('vendor_credit_uses')->insertGetId([
                'vendor_credit_id' => $creditId, 'supplier_bill_id' => $bill->id,
                'payable_allocation_id' => $allocationId, 'amount_minor' => $amount,
            ]);
            $this->refreshCreditStatus($creditId);
            $this->audit->record($actor->id, 'vendor_credit_applied', 'vendor_credit', $creditId, [
                'use_id' => $useId, 'supplier_bill_id' => $bill->id, 'amount_minor' => $amount,
            ]);

            return $useId;
        }, 3);
    }

    public function refundCredit(User $actor, int $creditId, array $data): int
    {
        app(PeriodGuard::class)->assertOpen((string) $data['refund_date']);

        return DB::transaction(function () use ($actor, $creditId, $data): int {
            $credit = DB::table('vendor_credits')->where('id', $creditId)->lockForUpdate()->first();
            abort_if($credit === null, 404);
            $amount = (int) $data['amount_minor'];
            if ($credit->status === 'reversed' || $amount <= 0 || $amount > $this->remainingCredit($credit)) {
                throw new BusinessRuleException('Vendor refund exceeds the credit remaining amount.', 'vendor_refund_exceeds_remaining');
            }
            $refundId = DB::table('vendor_credit_refunds')->insertGetId([
                'vendor_credit_id' => $creditId, 'refund_date' => $data['refund_date'],
                'method' => $data['method'], 'account' => $data['account'], 'reference' => $data['reference'],
                'amount_minor' => $amount, 'payable_entry_id' => null,
                'created_by' => $actor->id, 'created_at' => now(),
            ]);
            $entryId = $this->ledger->recordPayable($actor, (int) $credit->supplier_id, [
                'kind' => 'refund', 'direction' => 'credit', 'document_number' => $credit->number.'-REF',
                'source_type' => 'vendor_credit_refund', 'source_id' => $refundId,
                'effective_date' => $data['refund_date'], 'currency' => $credit->currency, 'amount_minor' => $amount,
            ]);
            $this->ledger->allocatePayable($actor, (int) $credit->payable_entry_id, $entryId, $amount, $data['refund_date']);
            DB::table('vendor_credit_refunds')->where('id', $refundId)->update(['payable_entry_id' => $entryId]);
            $this->refreshCreditStatus($creditId);
            $this->audit->record($actor->id, 'vendor_credit_refunded', 'vendor_credit', $creditId, [
                'refund_id' => $refundId, 'amount_minor' => $amount,
            ]);

            return $refundId;
        }, 3);
    }

    public function reverse(User $actor, string $sourceType, int $sourceId, string $reason): int
    {
        return DB::transaction(function () use ($actor, $sourceType, $sourceId, $reason): int {
            if ($sourceType === 'payment') {
                $source = DB::table('supplier_payments')->where('id', $sourceId)->lockForUpdate()->first();
                abort_if($source === null, 404);
                if ($source->status === 'reversed') {
                    return (int) DB::table('supplier_billing_corrections')->where('source_type', 'payment')->where('source_id', $sourceId)->value('id');
                }
                $allocationIds = DB::table('supplier_payment_allocations')->where('supplier_payment_id', $sourceId)
                    ->whereNull('reversed_at')->pluck('payable_allocation_id');
                $supplierId = (int) $source->supplier_id;
                $currency = $source->currency;
                $date = $source->payment_date;
                $amount = (int) $source->amount_minor;
                $document = $source->number;
            } elseif ($sourceType === 'credit') {
                $source = DB::table('vendor_credits')->where('id', $sourceId)->lockForUpdate()->first();
                abort_if($source === null, 404);
                if ($source->status === 'reversed') {
                    return (int) DB::table('supplier_billing_corrections')->where('source_type', 'credit')->where('source_id', $sourceId)->value('id');
                }
                if (DB::table('vendor_credit_refunds')->where('vendor_credit_id', $sourceId)->exists()) {
                    throw new BusinessRuleException('A refunded vendor credit requires refund correction before reversal.', 'refunded_credit_reversal_blocked');
                }
                $allocationIds = DB::table('vendor_credit_uses')->where('vendor_credit_id', $sourceId)
                    ->whereNull('reversed_at')->pluck('payable_allocation_id');
                $supplierId = (int) $source->supplier_id;
                $currency = $source->currency;
                $date = $source->credit_date;
                $amount = (int) $source->amount_minor;
                $document = $source->number;
            } else {
                throw new BusinessRuleException('Only supplier payments and vendor credits can be reversed.', 'invalid_billing_correction_source');
            }

            $correctionNumber = $this->numbers->allocate('COR');
            $entryId = $this->ledger->recordPayable($actor, $supplierId, [
                'kind' => 'correction', 'direction' => 'credit', 'document_number' => $correctionNumber,
                'source_type' => 'supplier_billing_correction', 'source_id' => null,
                'effective_date' => now()->toDateString(), 'currency' => $currency, 'amount_minor' => $amount,
            ]);
            $correctionId = DB::table('supplier_billing_corrections')->insertGetId([
                'number' => $correctionNumber, 'source_type' => $sourceType, 'source_id' => $sourceId,
                'reason' => $reason, 'payable_entry_id' => $entryId, 'created_by' => $actor->id, 'created_at' => now(),
            ]);
            DB::table('supplier_payable_entries')->where('id', $entryId)->update(['source_id' => $correctionId]);
            DB::table('supplier_payable_allocations')->whereIn('id', $allocationIds)->update([
                'reversed_at' => now(), 'reversed_by_correction_id' => $correctionId,
            ]);
            if ($sourceType === 'payment') {
                DB::table('supplier_payment_allocations')->where('supplier_payment_id', $sourceId)->update(['reversed_at' => now()]);
                DB::table('supplier_payments')->where('id', $sourceId)->update(['status' => 'reversed']);
            } else {
                DB::table('vendor_credit_uses')->where('vendor_credit_id', $sourceId)->update(['reversed_at' => now()]);
                DB::table('vendor_credits')->where('id', $sourceId)->update(['status' => 'reversed']);
            }
            $this->audit->record($actor->id, $sourceType.'_reversed', $sourceType, $sourceId, [
                'correction_id' => $correctionId, 'correction_number' => $correctionNumber,
                'reason' => $reason, 'original_document' => $document, 'original_date' => $date,
            ]);

            return $correctionId;
        }, 3);
    }

    private function activeSupplier(int $supplierId): object
    {
        $supplier = DB::table('suppliers')->where('id', $supplierId)->lockForUpdate()->first();
        if ($supplier === null || ! $supplier->active) {
            throw new BusinessRuleException('Choose an active supplier.', 'inactive_supplier');
        }

        return $supplier;
    }

    private function postedBillForSupplier(int $billId, int $supplierId): object
    {
        $bill = DB::table('supplier_bills')->where('id', $billId)->lockForUpdate()->first();
        if ($bill === null || (int) $bill->supplier_id !== $supplierId || $bill->status !== 'posted') {
            throw new BusinessRuleException('Allocations require a posted bill for the same supplier.', 'invalid_supplier_bill_allocation');
        }

        return $bill;
    }

    private function normalizeAllocations(array $allocations): array
    {
        $normalized = [];
        foreach ($allocations as $allocation) {
            $billId = (int) $allocation['supplier_bill_id'];
            $amount = (int) $allocation['amount_minor'];
            if ($billId < 1 || $amount <= 0 || isset($normalized[$billId])) {
                throw new BusinessRuleException('Payment allocations must use distinct bills and positive amounts.', 'invalid_payment_allocation');
            }
            $normalized[$billId] = $amount;
        }

        return $normalized;
    }

    private function remainingCredit(object $credit): int
    {
        $used = (int) DB::table('supplier_payable_allocations')
            ->where('debit_entry_id', $credit->payable_entry_id)->whereNull('reversed_at')->sum('amount_minor');

        return (int) $credit->amount_minor - $used;
    }

    private function refreshCreditStatus(int $creditId): void
    {
        $credit = DB::table('vendor_credits')->where('id', $creditId)->first();
        DB::table('vendor_credits')->where('id', $creditId)
            ->update(['status' => $this->remainingCredit($credit) === 0 ? 'used' : 'partially_used']);
    }
}
