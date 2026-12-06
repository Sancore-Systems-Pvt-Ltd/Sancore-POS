<?php

namespace App\Domain\Returns\Actions;

use App\Domain\Costing\Services\FifoCosting;
use App\Domain\Inventory\Services\InventoryLedger;
use App\Domain\Parties\Services\AccountLedger;
use App\Domain\Payments\Services\CustomerFunds;
use App\Domain\Pricing\Services\ExactMath;
use App\Domain\Sales\Services\AllocateSalesNumber;
use App\Models\User;
use App\Shared\Exceptions\BusinessRuleException;
use App\Shared\Services\OperationsAudit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class CustomerReturnService
{
    public function __construct(
        private readonly InventoryLedger $inventory,
        private readonly FifoCosting $costing,
        private readonly AccountLedger $ledger,
        private readonly AllocateSalesNumber $numbers,
        private readonly OperationsAudit $audit,
    ) {}

    public function request(User $actor, int $invoiceId, string $reason, array $lines): int
    {
        return DB::transaction(function () use ($actor, $invoiceId, $reason, $lines): int {
            $invoice = DB::table('sales_invoices')->where('id', $invoiceId)->where('status', 'posted')->lockForUpdate()->first();
            if ($invoice === null || trim($reason) === '') {
                throw new BusinessRuleException('Choose a posted invoice and a return reason.', 'invalid_return_request');
            }
            $window = (int) (DB::table('business_settings')->where('id', 1)->value('return_window_days') ?? 0);
            if ($window > 0 && CarbonImmutable::parse($invoice->invoice_date)->addDays($window)->isBefore(now()->startOfDay())) {
                throw new BusinessRuleException('The configured return window has expired.', 'return_window_expired');
            }
            $id = DB::table('customer_returns')->insertGetId([
                'number' => ($this->numbers)((int) $invoice->location_id, 'RET'), 'sales_invoice_id' => $invoiceId,
                'customer_id' => $invoice->customer_id, 'status' => 'requested', 'reason' => trim($reason),
                'requested_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($lines as $submitted) {
                $line = DB::table('sales_invoice_lines')->where('id', $submitted['sales_invoice_line_id'])
                    ->where('sales_invoice_id', $invoiceId)->lockForUpdate()->first();
                if ($line === null) {
                    throw new BusinessRuleException('A return line does not belong to this invoice.', 'invalid_return_line');
                }
                $item = DB::table('item_variants')->where('id', $line->item_variant_id)->first();
                if (! $item?->returnable) {
                    throw new BusinessRuleException('This item is not returnable.', 'item_not_returnable');
                }
                $requested = ExactMath::parseQuantity((string) $submitted['quantity']);
                $previous = (int) round(((float) DB::table('customer_return_lines as return_line')
                    ->join('customer_returns as customer_return', 'customer_return.id', '=', 'return_line.customer_return_id')
                    ->where('return_line.sales_invoice_line_id', $line->id)
                    ->whereNotIn('customer_return.status', ['cancelled'])->sum(DB::raw('return_line.sellable_quantity + return_line.damaged_quantity'))) * ExactMath::QUANTITY_SCALE);
                if ($requested < 1 || $previous + $requested > ExactMath::parseQuantity((string) $line->quantity)) {
                    throw new BusinessRuleException('The return exceeds the remaining eligible quantity.', 'return_quantity_exceeded');
                }
                DB::table('customer_return_lines')->insert([
                    'customer_return_id' => $id, 'sales_invoice_line_id' => $line->id,
                    'expected_quantity' => ExactMath::formatQuantity($requested),
                    'serial_holding_ids' => empty($submitted['serial_holding_ids']) ? null : json_encode($submitted['serial_holding_ids'], JSON_THROW_ON_ERROR),
                ]);
            }
            $this->audit->record($actor->id, 'RET', 'customer_return_requested', 'customer_return', $id);

            return $id;
        }, 3);
    }

    public function approve(User $actor, int $returnId): void
    {
        DB::transaction(function () use ($actor, $returnId): void {
            $return = DB::table('customer_returns')->where('id', $returnId)->where('status', 'requested')->lockForUpdate()->first();
            if ($return === null) {
                throw new BusinessRuleException('Only a requested return can be approved.', 'return_not_approvable');
            }
            DB::table('customer_returns')->where('id', $returnId)->update([
                'status' => 'approved', 'approved_by' => $actor->id, 'approved_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record($actor->id, 'RET', 'customer_return_approved', 'customer_return', $returnId);
        }, 3);
    }

    public function receiveAndCredit(User $actor, int $returnId, array $received, string $postingKey): int
    {
        return DB::transaction(function () use ($actor, $returnId, $received, $postingKey): int {
            $existing = DB::table('credit_notes')->where('posting_key', $postingKey)->first();
            if ($existing !== null) {
                return (int) $existing->id;
            }
            $return = DB::table('customer_returns')->where('id', $returnId)->where('status', 'approved')->lockForUpdate()->first();
            if ($return === null || $return->customer_id === null) {
                throw new BusinessRuleException('The approved return requires a named customer before crediting.', 'return_customer_required');
            }
            $invoice = DB::table('sales_invoices')->where('id', $return->sales_invoice_id)->lockForUpdate()->first();
            $creditTotal = 0;
            foreach ($received as $submitted) {
                $returnLine = DB::table('customer_return_lines')->where('id', $submitted['customer_return_line_id'])
                    ->where('customer_return_id', $returnId)->lockForUpdate()->first();
                $invoiceLine = $returnLine === null ? null : DB::table('sales_invoice_lines')->where('id', $returnLine->sales_invoice_line_id)->first();
                if ($returnLine === null || $invoiceLine === null) {
                    throw new BusinessRuleException('The received line does not belong to this return.', 'invalid_return_receipt_line');
                }
                $sellable = ExactMath::parseQuantity((string) ($submitted['sellable_quantity'] ?? '0'));
                $damaged = ExactMath::parseQuantity((string) ($submitted['damaged_quantity'] ?? '0'));
                $rejected = ExactMath::parseQuantity((string) ($submitted['rejected_quantity'] ?? '0'));
                $expected = ExactMath::parseQuantity((string) $returnLine->expected_quantity);
                if ($sellable + $damaged + $rejected !== $expected) {
                    throw new BusinessRuleException('Received return classifications must equal the expected quantity.', 'return_classification_mismatch');
                }
                $serials = $submitted['serial_holding_ids'] ?? [];
                $accepted = $sellable + $damaged;
                if ($sellable > 0) {
                    $this->inventory->receiveReturn($actor, (int) $returnLine->id, (int) $invoice->location_id, (int) $invoiceLine->item_variant_id, $sellable, 'sellable', $serials);
                }
                if ($damaged > 0) {
                    $this->inventory->receiveReturn($actor, (int) $returnLine->id, (int) $invoice->location_id, (int) $invoiceLine->item_variant_id, $damaged, 'quarantined', $sellable > 0 ? [] : $serials);
                }
                if ($accepted > 0) {
                    $this->costing->restoreReturn($actor, (int) $returnLine->id, (int) $invoiceLine->id, $accepted);
                }
                DB::table('customer_return_lines')->where('id', $returnLine->id)->update([
                    'sellable_quantity' => ExactMath::formatQuantity($sellable),
                    'damaged_quantity' => ExactMath::formatQuantity($damaged),
                    'rejected_quantity' => ExactMath::formatQuantity($rejected),
                    'serial_holding_ids' => $serials === [] ? null : json_encode($serials, JSON_THROW_ON_ERROR),
                ]);
                $invoiceQuantity = ExactMath::parseQuantity((string) $invoiceLine->quantity);
                $creditTotal += ExactMath::multiplyDivideHalfUp((int) $invoiceLine->total_minor, $accepted, $invoiceQuantity);
            }
            if ($creditTotal < 1) {
                throw new BusinessRuleException('No accepted value is available to credit.', 'return_credit_empty');
            }
            $number = ($this->numbers)((int) $invoice->location_id, 'CRN');
            $creditId = DB::table('credit_notes')->insertGetId([
                'posting_key' => $postingKey, 'number' => $number, 'customer_return_id' => $returnId,
                'sales_invoice_id' => $invoice->id, 'customer_id' => $return->customer_id,
                'currency' => $invoice->currency, 'amount_minor' => $creditTotal, 'status' => 'posted',
                'reason' => $return->reason, 'posted_by' => $actor->id, 'posted_at' => now(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $creditEntry = $this->ledger->recordReceivable($actor, (int) $return->customer_id, [
                'kind' => 'credit', 'direction' => 'credit', 'document_number' => $number,
                'source_type' => 'credit_note', 'source_id' => $creditId, 'effective_date' => now()->toDateString(),
                'currency' => $invoice->currency, 'amount_minor' => $creditTotal,
            ]);
            DB::table('credit_notes')->where('id', $creditId)->update(['receivable_entry_id' => $creditEntry]);
            $invoiceOutstanding = $this->entryOutstanding((int) $invoice->receivable_entry_id, 'debit');
            $apply = min($creditTotal, $invoiceOutstanding);
            if ($apply > 0) {
                $allocationId = $this->ledger->allocateReceivable($actor, (int) $invoice->receivable_entry_id, $creditEntry, $apply, now()->toDateString());
                DB::table('credit_note_uses')->insert([
                    'credit_note_id' => $creditId, 'use_type' => 'invoice', 'source_id' => $allocationId,
                    'amount_minor' => $apply, 'created_at' => now(),
                ]);
            }
            DB::table('customer_returns')->where('id', $returnId)->update(['status' => 'closed', 'updated_at' => now()]);
            $this->audit->record($actor->id, 'RET', 'credit_note_posted', 'credit_note', $creditId, ['amount_minor' => $creditTotal]);

            return $creditId;
        }, 3);
    }

    public function refund(User $actor, int $creditId, array $data): int
    {
        return DB::transaction(function () use ($actor, $creditId, $data): int {
            $credit = DB::table('credit_notes')->where('id', $creditId)->where('status', 'posted')->lockForUpdate()->first();
            $tender = DB::table('tenders')->where('id', $data['tender_id'])->where('active', true)->lockForUpdate()->first();
            $account = $tender?->payment_account_id ? DB::table('payment_accounts')->where('id', $tender->payment_account_id)->where('active', true)->first() : null;
            $used = (int) DB::table('credit_note_uses')->where('credit_note_id', $creditId)->whereNull('reversed_at')->sum('amount_minor');
            $amount = (int) $data['amount_minor'];
            if ($credit === null || $tender === null || $account === null || $amount < 1 || $used + $amount > (int) $credit->amount_minor) {
                throw new BusinessRuleException('The refund exceeds the available credit or uses an invalid account.', 'invalid_credit_refund');
            }
            if ($tender->reference_required && trim((string) ($data['reference'] ?? '')) === '') {
                throw new BusinessRuleException('This refund method requires external evidence.', 'refund_reference_required');
            }
            $status = $data['status'] ?? 'confirmed';
            if (! in_array($status, ['pending', 'confirmed', 'failed'], true)) {
                throw new BusinessRuleException('The refund state is invalid.', 'invalid_refund_state');
            }
            $invoice = DB::table('sales_invoices')->where('id', $credit->sales_invoice_id)->first();
            $refundId = DB::table('customer_refunds')->insertGetId([
                'posting_key' => $data['posting_key'], 'number' => ($this->numbers)((int) $invoice->location_id, 'RFD'),
                'credit_note_id' => $creditId, 'tender_id' => $tender->id, 'payment_account_id' => $account->id,
                'cash_session_id' => $tender->type === 'cash' ? $data['cash_session_id'] : null,
                'amount_minor' => $amount, 'status' => $status, 'reference' => $data['reference'] ?? null,
                'approval_id' => $data['approval_id'] ?? null, 'recorded_by' => $actor->id,
                'recorded_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($status === 'confirmed') {
                $debitEntry = $this->ledger->recordReceivable($actor, (int) $credit->customer_id, [
                    'kind' => 'refund', 'direction' => 'debit', 'document_number' => DB::table('customer_refunds')->where('id', $refundId)->value('number'),
                    'source_type' => 'customer_refund', 'source_id' => $refundId, 'effective_date' => now()->toDateString(),
                    'currency' => $credit->currency, 'amount_minor' => $amount,
                ]);
                $allocationId = $this->ledger->allocateReceivable($actor, $debitEntry, (int) $credit->receivable_entry_id, $amount, now()->toDateString());
                DB::table('credit_note_uses')->insert([
                    'credit_note_id' => $creditId, 'use_type' => 'refund', 'source_id' => $refundId,
                    'amount_minor' => $amount, 'created_at' => now(),
                ]);
                if ($tender->type === 'cash') {
                    $session = DB::table('cash_sessions')->where('id', $data['cash_session_id'])->where('status', 'open')->lockForUpdate()->first();
                    if ($session === null) {
                        throw new BusinessRuleException('An open cash session is required for a cash refund.', 'open_cash_session_required');
                    }
                    DB::table('cash_movements')->insert([
                        'cash_session_id' => $session->id, 'direction' => 'out', 'category' => 'customer_refund',
                        'amount_minor' => $amount, 'source_type' => 'customer_refund', 'source_id' => $refundId,
                        'reference' => $data['reference'] ?? null, 'operator_id' => $actor->id,
                        'confirmed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
                unset($allocationId);
            }
            $this->audit->record($actor->id, 'RET', 'customer_refund_recorded', 'customer_refund', $refundId, ['status' => $status]);

            return $refundId;
        }, 3);
    }

    public function linkExchange(User $actor, int $returnId, int $replacementInvoiceId): int
    {
        return DB::transaction(function () use ($actor, $returnId, $replacementInvoiceId): int {
            $return = DB::table('customer_returns')->where('id', $returnId)->lockForUpdate()->first();
            $replacement = DB::table('sales_invoices')->where('id', $replacementInvoiceId)->where('status', 'posted')->first();
            $credit = DB::table('credit_notes')->where('customer_return_id', $returnId)->first();
            if ($return === null || $replacement === null || $credit === null) {
                throw new BusinessRuleException('The exchange requires a completed return, credit, and replacement sale.', 'invalid_exchange');
            }
            if ($credit->customer_id !== null && (int) $credit->customer_id !== (int) $replacement->customer_id) {
                throw new BusinessRuleException('The replacement sale must be for the same customer as the return.', 'invalid_exchange');
            }
            if (DB::table('sales_exchanges')->where('customer_return_id', $returnId)->exists()) {
                throw new BusinessRuleException('This return is already linked to an exchange.', 'exchange_already_linked');
            }
            $id = DB::table('sales_exchanges')->insertGetId([
                'customer_return_id' => $returnId, 'replacement_invoice_id' => $replacementInvoiceId,
                'difference_minor' => (int) $replacement->total_minor - (int) $credit->amount_minor, 'created_at' => now(),
            ]);
            $this->audit->record($actor->id, 'RET', 'exchange_linked', 'sales_exchange', $id, [
                'customer_return_id' => $returnId, 'replacement_invoice_id' => $replacementInvoiceId,
            ]);

            return $id;
        }, 3);
    }

    /**
     * Applies available credit-note value to an invoice of the same customer (FR-RET-06).
     * Named-customer credits allocate against the invoice receivable; walk-in credits are
     * recorded as a use against the counter sale they settle.
     */
    public function applyCreditToInvoice(User $actor, int $creditId, int $invoiceId, int $amountMinor): int
    {
        return DB::transaction(function () use ($actor, $creditId, $invoiceId, $amountMinor): int {
            $credit = DB::table('credit_notes')->where('id', $creditId)->where('status', 'posted')->lockForUpdate()->first();
            $invoice = DB::table('sales_invoices')->where('id', $invoiceId)->where('status', 'posted')->lockForUpdate()->first();
            if ($credit === null || $invoice === null) {
                throw new BusinessRuleException('Choose a posted credit note and invoice.', 'invalid_credit_application');
            }
            if ((int) $credit->customer_id !== (int) $invoice->customer_id) {
                throw new BusinessRuleException('A credit note can only be used for the same customer.', 'credit_customer_mismatch');
            }
            if ($amountMinor < 1 || $amountMinor > app(CustomerFunds::class)->creditAvailable($creditId)) {
                throw new BusinessRuleException('The amount exceeds the credit still available.', 'credit_exceeds_available');
            }
            if ($invoice->receivable_entry_id !== null) {
                $sourceId = $this->ledger->allocateReceivable($actor, (int) $invoice->receivable_entry_id, (int) $credit->receivable_entry_id, $amountMinor, now()->toDateString());
                $useType = 'invoice';
            } else {
                $sourceId = (int) $invoice->id;
                $useType = 'sale';
            }
            $useId = DB::table('credit_note_uses')->insertGetId([
                'credit_note_id' => $creditId, 'use_type' => $useType, 'source_id' => $sourceId,
                'amount_minor' => $amountMinor, 'created_at' => now(),
            ]);
            $this->audit->record($actor->id, 'RET', 'credit_note_applied', 'credit_note', $creditId, [
                'sales_invoice_id' => $invoiceId, 'amount_minor' => $amountMinor, 'use_id' => $useId,
            ]);

            return $useId;
        }, 3);
    }

    private function entryOutstanding(int $entryId, string $side): int
    {
        $entry = DB::table('customer_receivable_entries')->where('id', $entryId)->first();
        $column = $side === 'debit' ? 'debit_entry_id' : 'credit_entry_id';
        $allocated = (int) DB::table('customer_receivable_allocations')->where($column, $entryId)->whereNull('reversed_at')->sum('amount_minor');

        return max(0, (int) $entry->amount_minor - $allocated);
    }
}
