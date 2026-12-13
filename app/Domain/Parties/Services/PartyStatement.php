<?php

namespace App\Domain\Parties\Services;

use Illuminate\Support\Facades\DB;

final class PartyStatement
{
    public function receivable(int $customerId, string $asOf): array
    {
        return $this->build('customer', $customerId, $asOf);
    }

    public function payable(int $supplierId, string $asOf): array
    {
        return $this->build('supplier', $supplierId, $asOf);
    }

    private function build(string $type, int $accountId, string $asOf): array
    {
        $entriesTable = $type === 'customer' ? 'customer_receivable_entries' : 'supplier_payable_entries';
        $allocationsTable = $type === 'customer' ? 'customer_receivable_allocations' : 'supplier_payable_allocations';
        $accountColumn = $type.'_id';
        $entries = DB::table($entriesTable)->where($accountColumn, $accountId)
            ->whereDate('effective_date', '<=', $asOf)->orderBy('effective_date')->orderBy('id')->get();
        $entryIds = $entries->pluck('id');
        $debitAllocations = DB::table($allocationsTable)
            ->whereIn('debit_entry_id', $entryIds)->whereDate('effective_date', '<=', $asOf);
        $creditAllocations = DB::table($allocationsTable)
            ->whereIn('credit_entry_id', $entryIds)->whereDate('effective_date', '<=', $asOf);
        $debitAllocations->where(fn ($query) => $query->whereNull('reversed_at')
            ->orWhereDate('reversed_at', '>', $asOf));
        $creditAllocations->where(fn ($query) => $query->whereNull('reversed_at')
            ->orWhereDate('reversed_at', '>', $asOf));
        $allocatedByDebit = $entryIds->isEmpty() ? collect() : $debitAllocations
            ->select('debit_entry_id')->selectRaw('SUM(amount_minor) as total')->groupBy('debit_entry_id')->pluck('total', 'debit_entry_id');
        $allocatedByCredit = $entryIds->isEmpty() ? collect() : $creditAllocations
            ->select('credit_entry_id')->selectRaw('SUM(amount_minor) as total')->groupBy('credit_entry_id')->pluck('total', 'credit_entry_id');

        $rows = $entries->map(function ($entry) use ($allocatedByDebit, $allocatedByCredit): array {
            $allocated = $entry->direction === 'debit'
                ? (int) ($allocatedByDebit[$entry->id] ?? 0)
                : (int) ($allocatedByCredit[$entry->id] ?? 0);

            return [
                'id' => $entry->id, 'kind' => $entry->kind, 'direction' => $entry->direction,
                'document_number' => $entry->document_number, 'effective_date' => $entry->effective_date,
                'due_date' => $entry->due_date, 'currency' => $entry->currency,
                'amount_minor' => (int) $entry->amount_minor,
                'allocated_minor' => $allocated,
                'outstanding_minor' => (int) $entry->amount_minor - $allocated,
            ];
        })->all();

        $debits = collect($rows)->where('direction', 'debit')->sum('amount_minor');
        $credits = collect($rows)->where('direction', 'credit')->sum('amount_minor');
        $balance = $type === 'customer' ? $debits - $credits : $credits - $debits;
        $unusedCredits = collect($rows)
            ->where('direction', $type === 'customer' ? 'credit' : 'debit')
            ->sum('outstanding_minor');

        return [
            'account_type' => $type,
            'account_id' => $accountId,
            'as_of' => $asOf,
            'entries' => $rows,
            'balance_minor' => (int) $balance,
            'unused_credit_minor' => (int) $unusedCredits,
        ];
    }
}
