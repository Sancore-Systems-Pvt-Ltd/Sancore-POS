<?php

namespace App\Domain\Parties\Services;

use App\Models\User;
use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Support\Facades\DB;

final class AccountLedger
{
    public function __construct(private readonly PartyAudit $audit) {}

    public function recordReceivable(User $actor, int $customerId, array $data): int
    {
        return $this->record('customer', $actor, $customerId, $data);
    }

    public function recordPayable(User $actor, int $supplierId, array $data): int
    {
        return $this->record('supplier', $actor, $supplierId, $data);
    }

    public function allocateReceivable(User $actor, int $debitEntryId, int $creditEntryId, int $amountMinor, string $date): int
    {
        return $this->allocate('customer', $actor, $debitEntryId, $creditEntryId, $amountMinor, $date);
    }

    public function allocatePayable(User $actor, int $debitEntryId, int $creditEntryId, int $amountMinor, string $date): int
    {
        return $this->allocate('supplier', $actor, $debitEntryId, $creditEntryId, $amountMinor, $date);
    }

    private function record(string $accountType, User $actor, int $accountId, array $data): int
    {
        $table = $accountType === 'customer' ? 'customer_receivable_entries' : 'supplier_payable_entries';
        $column = $accountType.'_id';
        $allowedKinds = $accountType === 'customer'
            ? ['invoice', 'payment', 'credit', 'advance', 'opening']
            : ['bill', 'payment', 'credit', 'advance', 'refund', 'correction', 'opening'];
        if (! in_array($data['kind'], $allowedKinds, true) || ! in_array($data['direction'], ['debit', 'credit'], true)) {
            throw new BusinessRuleException('The ledger entry type or direction is invalid.', 'invalid_ledger_entry');
        }
        if ((int) $data['amount_minor'] <= 0) {
            throw new BusinessRuleException('Ledger amounts must be greater than zero.', 'invalid_ledger_amount');
        }

        $id = DB::table($table)->insertGetId([
            $column => $accountId,
            'kind' => $data['kind'], 'direction' => $data['direction'],
            'document_number' => $data['document_number'],
            'source_type' => $data['source_type'] ?? null, 'source_id' => $data['source_id'] ?? null,
            'effective_date' => $data['effective_date'], 'due_date' => $data['due_date'] ?? null,
            'currency' => strtoupper($data['currency']), 'amount_minor' => $data['amount_minor'],
            'created_by' => $actor->id, 'created_at' => now(),
        ]);
        $this->audit->record($actor->id, $accountType.'_ledger_entry_created', $accountType, $accountId, [
            'entry_id' => $id, 'kind' => $data['kind'], 'direction' => $data['direction'],
            'amount_minor' => (int) $data['amount_minor'], 'currency' => strtoupper($data['currency']),
        ]);

        return $id;
    }

    private function allocate(string $accountType, User $actor, int $debitId, int $creditId, int $amount, string $date): int
    {
        if ($amount <= 0) {
            throw new BusinessRuleException('Allocation amount must be greater than zero.', 'invalid_allocation_amount');
        }
        $entryTable = $accountType === 'customer' ? 'customer_receivable_entries' : 'supplier_payable_entries';
        $allocationTable = $accountType === 'customer' ? 'customer_receivable_allocations' : 'supplier_payable_allocations';
        $accountColumn = $accountType.'_id';

        return DB::transaction(function () use ($actor, $debitId, $creditId, $amount, $date, $entryTable, $allocationTable, $accountColumn, $accountType): int {
            $entries = DB::table($entryTable)->whereIn('id', [$debitId, $creditId])->lockForUpdate()->get()->keyBy('id');
            $debit = $entries->get($debitId);
            $credit = $entries->get($creditId);
            if ($debit === null || $credit === null || $debit->direction !== 'debit' || $credit->direction !== 'credit') {
                throw new BusinessRuleException('Allocations require one debit and one credit entry.', 'invalid_allocation_entries');
            }
            if ($debit->{$accountColumn} !== $credit->{$accountColumn} || $debit->currency !== $credit->currency) {
                throw new BusinessRuleException('Entries from different accounts or currencies cannot be allocated.', 'cross_account_allocation');
            }
            $debitAllocations = DB::table($allocationTable)->where('debit_entry_id', $debitId);
            $creditAllocations = DB::table($allocationTable)->where('credit_entry_id', $creditId);
            if ($accountType === 'supplier') {
                $debitAllocations->whereNull('reversed_at');
                $creditAllocations->whereNull('reversed_at');
            }
            $debitUsed = (int) $debitAllocations->sum('amount_minor');
            $creditUsed = (int) $creditAllocations->sum('amount_minor');
            if ($amount > (int) $debit->amount_minor - $debitUsed || $amount > (int) $credit->amount_minor - $creditUsed) {
                throw new BusinessRuleException('Allocation exceeds the remaining entry amount.', 'allocation_exceeds_remaining');
            }
            $id = DB::table($allocationTable)->insertGetId([
                'debit_entry_id' => $debitId, 'credit_entry_id' => $creditId,
                'amount_minor' => $amount, 'effective_date' => $date,
                'created_by' => $actor->id, 'created_at' => now(),
            ]);
            $this->audit->record($actor->id, $accountType.'_allocation_created', $accountType, (int) $debit->{$accountColumn}, [
                'allocation_id' => $id, 'debit_entry_id' => $debitId, 'credit_entry_id' => $creditId, 'amount_minor' => $amount,
            ]);

            return $id;
        }, 3);
    }
}
