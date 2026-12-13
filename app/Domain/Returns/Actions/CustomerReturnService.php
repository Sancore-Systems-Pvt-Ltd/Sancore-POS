<?php

namespace App\Domain\Returns\Actions;

use App\Domain\Costing\Services\FifoCosting;
use App\Domain\Identity\Enums\PermissionCode;
use App\Domain\Identity\Services\ApprovalService;
use App\Domain\Inventory\Services\InventoryLedger;
use App\Domain\Parties\Services\AccountLedger;
use App\Domain\Payments\Services\CustomerFunds;
use App\Domain\Pricing\Services\ExactMath;
use App\Domain\Sales\Services\AllocateSalesNumber;
use App\Domain\Sessions\Actions\CashSessionService;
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
        private readonly ApprovalService $approvals,
        private readonly CashSessionService $sessions,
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
            $seen = [];
            foreach ($lines as $submitted) {
                $line = DB::table('sales_invoice_lines')->where('id', $submitted['sales_invoice_line_id'])
                    ->where('sales_invoice_id', $invoiceId)->lockForUpdate()->first();
                if ($line === null || isset($seen[$line->id])) {
                    throw new BusinessRuleException('A return line does not belong to this invoice.', 'invalid_return_line');
                }
                $seen[$line->id] = true;
                $item = DB::table('item_variants')->where('id', $line->item_variant_id)->first();
                if (! $item?->returnable) {
                    throw new BusinessRuleException('This item is not returnable.', 'item_not_returnable');
                }
                $requested = ExactMath::parseQuantity((string) $submitted['quantity']);
                $eligibility = $this->lineEligibility((int) $line->id);
                if ($requested < 1 || $requested > $eligibility['returnable']) {
                    throw new BusinessRuleException('The return exceeds the remaining eligible quantity.', 'return_quantity_exceeded');
                }
                $serials = array_values(array_unique(array_map('intval', $submitted['serial_holding_ids'] ?? [])));
                if ($item->tracking_mode === 'serialized') {
                    if ($requested % ExactMath::QUANTITY_SCALE !== 0 || count($serials) !== intdiv($requested, ExactMath::QUANTITY_SCALE)
                        || array_diff($serials, $eligibility['serial_holding_ids']) !== []) {
                        throw new BusinessRuleException('Choose exactly the original dispatched serials that are still returnable.', 'invalid_return_serial');
                    }
                } elseif ($serials !== []) {
                    throw new BusinessRuleException('Serials are only accepted for serialized return lines.', 'unexpected_return_serial');
                }
                DB::table('customer_return_lines')->insert([
                    'customer_return_id' => $id, 'sales_invoice_line_id' => $line->id,
                    'expected_quantity' => ExactMath::formatQuantity($requested),
                    'serial_holding_ids' => $serials === [] ? null : json_encode($serials, JSON_THROW_ON_ERROR),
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

    public function void(User $actor, int $returnId, string $reason): void
    {
        DB::transaction(function () use ($actor, $returnId, $reason): void {
            $return = DB::table('customer_returns')->where('id', $returnId)->lockForUpdate()->first();
            if ($return === null || ! in_array($return->status, ['requested', 'approved'], true)
                || DB::table('credit_notes')->where('customer_return_id', $returnId)->exists()) {
                throw new BusinessRuleException('A fulfilled or credited return cannot be voided.', 'return_not_voidable');
            }
            DB::table('customer_returns')->where('id', $returnId)->update(['status' => 'cancelled', 'updated_at' => now()]);
            $this->audit->record($actor->id, 'RET', 'customer_return_voided', 'customer_return', $returnId, ['reason' => $reason]);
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
            if ($return === null) {
                throw new BusinessRuleException('Only an approved return can be received.', 'return_not_receivable');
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
                $accepted = $sellable + $damaged;
                $variant = DB::table('item_variants')->where('id', $invoiceLine->item_variant_id)->first();
                $requestedSerials = array_map('intval', json_decode($returnLine->serial_holding_ids ?? '[]', true, 512, JSON_THROW_ON_ERROR));
                $sellableSerials = array_values(array_unique(array_map('intval', $submitted['sellable_serial_holding_ids'] ?? [])));
                $damagedSerials = array_values(array_unique(array_map('intval', $submitted['damaged_serial_holding_ids'] ?? [])));
                $allSerials = array_merge($sellableSerials, $damagedSerials);
                if ($variant?->tracking_mode === 'serialized') {
                    if ($sellable % ExactMath::QUANTITY_SCALE !== 0 || $damaged % ExactMath::QUANTITY_SCALE !== 0
                        || count($sellableSerials) !== intdiv($sellable, ExactMath::QUANTITY_SCALE)
                        || count($damagedSerials) !== intdiv($damaged, ExactMath::QUANTITY_SCALE)
                        || count(array_unique($allSerials)) !== count($allSerials)
                        || array_diff($allSerials, $requestedSerials) !== []) {
                        throw new BusinessRuleException('Classify each accepted original serial as sellable or damaged.', 'return_serial_classification_mismatch');
                    }
                } elseif ($allSerials !== []) {
                    throw new BusinessRuleException('Serials are only accepted for serialized return lines.', 'unexpected_return_serial');
                }
                if ($sellable > 0) {
                    $this->inventory->receiveReturn($actor, (int) $returnLine->id, (int) $invoice->location_id, (int) $invoiceLine->item_variant_id, $sellable, 'sellable', $sellableSerials);
                    $this->costing->restoreReturn($actor, (int) $returnLine->id, (int) $invoiceLine->id, $sellable, 'sellable');
                }
                if ($damaged > 0) {
                    $this->inventory->receiveReturn($actor, (int) $returnLine->id, (int) $invoice->location_id, (int) $invoiceLine->item_variant_id, $damaged, 'damaged', $damagedSerials);
                    $this->costing->restoreReturn($actor, (int) $returnLine->id, (int) $invoiceLine->id, $damaged, 'damaged');
                }
                $previousLines = DB::table('customer_return_lines')->where('sales_invoice_line_id', $invoiceLine->id)
                    ->where('id', '!=', $returnLine->id)->whereNotNull('received_at')->get(['sellable_quantity', 'damaged_quantity', 'credited_minor']);
                $previousAccepted = $previousLines->sum(fn ($row): int => ExactMath::parseQuantity((string) $row->sellable_quantity)
                    + ExactMath::parseQuantity((string) $row->damaged_quantity));
                $previousCredited = (int) $previousLines->sum('credited_minor');
                $invoiceQuantity = ExactMath::parseQuantity((string) $invoiceLine->quantity);
                $cumulativeAccepted = $previousAccepted + $accepted;
                $cumulativeCredit = $cumulativeAccepted >= $invoiceQuantity
                    ? (int) $invoiceLine->total_minor
                    : ExactMath::multiplyDivideWithRemainder((int) $invoiceLine->total_minor, $cumulativeAccepted, $invoiceQuantity)[0];
                $lineCredit = max(0, $cumulativeCredit - $previousCredited);
                DB::table('customer_return_lines')->where('id', $returnLine->id)->update([
                    'sellable_quantity' => ExactMath::formatQuantity($sellable),
                    'damaged_quantity' => ExactMath::formatQuantity($damaged),
                    'rejected_quantity' => ExactMath::formatQuantity($rejected),
                    'credited_minor' => $lineCredit,
                    'sellable_serial_holding_ids' => $sellableSerials === [] ? null : json_encode($sellableSerials, JSON_THROW_ON_ERROR),
                    'damaged_serial_holding_ids' => $damagedSerials === [] ? null : json_encode($damagedSerials, JSON_THROW_ON_ERROR),
                    'received_by' => $actor->id, 'received_at' => now(),
                ]);
                $creditTotal += $lineCredit;
            }
            if ($creditTotal < 1) {
                throw new BusinessRuleException('No accepted value is available to credit.', 'return_credit_empty');
            }
            $previousInvoiceCredits = (int) DB::table('credit_notes')->where('sales_invoice_id', $invoice->id)->where('status', 'posted')->sum('amount_minor');
            if ($previousInvoiceCredits + $creditTotal > (int) $invoice->total_minor) {
                throw new BusinessRuleException('This credit would exceed the invoice total after earlier credits.', 'return_credit_exceeds_invoice');
            }
            $number = ($this->numbers)((int) $invoice->location_id, 'CRN');
            $creditId = DB::table('credit_notes')->insertGetId([
                'posting_key' => $postingKey, 'number' => $number, 'customer_return_id' => $returnId,
                'sales_invoice_id' => $invoice->id, 'customer_id' => $return->customer_id,
                'currency' => $invoice->currency, 'amount_minor' => $creditTotal, 'status' => 'posted',
                'reason' => $return->reason, 'posted_by' => $actor->id, 'posted_at' => now(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($return->customer_id !== null) {
                $creditEntry = $this->ledger->recordReceivable($actor, (int) $return->customer_id, [
                    'kind' => 'credit', 'direction' => 'credit', 'document_number' => $number,
                    'source_type' => 'credit_note', 'source_id' => $creditId, 'effective_date' => now()->toDateString(),
                    'currency' => $invoice->currency, 'amount_minor' => $creditTotal,
                ]);
                DB::table('credit_notes')->where('id', $creditId)->update(['receivable_entry_id' => $creditEntry]);
                $invoiceOutstanding = $invoice->receivable_entry_id === null ? 0 : $this->entryOutstanding((int) $invoice->receivable_entry_id, 'debit');
                $apply = min($creditTotal, $invoiceOutstanding);
                if ($apply > 0) {
                    $allocationId = $this->ledger->allocateReceivable($actor, (int) $invoice->receivable_entry_id, $creditEntry, $apply, now()->toDateString());
                    DB::table('credit_note_uses')->insert([
                        'credit_note_id' => $creditId, 'use_type' => 'invoice', 'source_id' => $allocationId,
                        'amount_minor' => $apply, 'created_at' => now(),
                    ]);
                }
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
            $cashSession = null;
            if ($status === 'confirmed' && $tender->type === 'cash') {
                $cashSession = $this->sessions->openSessionFor($actor);
                if ($cashSession === null) {
                    throw new BusinessRuleException('Open your cash session before confirming this cash refund.', 'open_cash_session_required');
                }
                $cashSession = DB::table('cash_sessions')->where('id', $cashSession->id)->lockForUpdate()->first();
                if ($amount > $this->sessions->expected((int) $cashSession->id)) {
                    throw new BusinessRuleException('Your drawer does not hold enough cash for this refund.', 'insufficient_drawer_cash');
                }
            }
            $refundId = DB::table('customer_refunds')->insertGetId([
                'posting_key' => $data['posting_key'], 'number' => ($this->numbers)((int) $invoice->location_id, 'RFD'),
                'credit_note_id' => $creditId, 'tender_id' => $tender->id, 'payment_account_id' => $account->id,
                'cash_session_id' => $cashSession?->id,
                'amount_minor' => $amount, 'status' => $status, 'reference' => $data['reference'] ?? null,
                'approval_id' => $data['approval_id'] ?? null, 'recorded_by' => $actor->id,
                'recorded_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($status === 'confirmed') {
                if ($credit->customer_id !== null) {
                    $debitEntry = $this->ledger->recordReceivable($actor, (int) $credit->customer_id, [
                        'kind' => 'refund', 'direction' => 'debit', 'document_number' => DB::table('customer_refunds')->where('id', $refundId)->value('number'),
                        'source_type' => 'customer_refund', 'source_id' => $refundId, 'effective_date' => now()->toDateString(),
                        'currency' => $credit->currency, 'amount_minor' => $amount,
                    ]);
                    $this->ledger->allocateReceivable($actor, $debitEntry, (int) $credit->receivable_entry_id, $amount, now()->toDateString());
                }
                DB::table('credit_note_uses')->insert([
                    'credit_note_id' => $creditId, 'use_type' => 'refund', 'source_id' => $refundId,
                    'amount_minor' => $amount, 'created_at' => now(),
                ]);
                if ($cashSession !== null) {
                    DB::table('cash_movements')->insert([
                        'cash_session_id' => $cashSession->id, 'direction' => 'out', 'category' => 'customer_refund',
                        'amount_minor' => $amount, 'source_type' => 'customer_refund', 'source_id' => $refundId,
                        'reference' => $data['reference'] ?? null, 'operator_id' => $actor->id,
                        'confirmed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }
            $this->audit->record($actor->id, 'RET', 'customer_refund_recorded', 'customer_refund', $refundId, ['status' => $status]);

            return $refundId;
        }, 3);
    }

    public function updateRefundStatus(User $actor, int $refundId, string $status): void
    {
        DB::transaction(function () use ($actor, $refundId, $status): void {
            $refund = DB::table('customer_refunds')->where('id', $refundId)->where('status', 'pending')->lockForUpdate()->first();
            if ($refund === null || ! in_array($status, ['confirmed', 'failed'], true)) {
                throw new BusinessRuleException('Only a pending refund can be confirmed or failed.', 'refund_not_pending');
            }
            if ($status === 'failed') {
                DB::table('customer_refunds')->where('id', $refundId)->update(['status' => 'failed', 'updated_at' => now()]);
                $this->audit->record($actor->id, 'RET', 'customer_refund_failed', 'customer_refund', $refundId);

                return;
            }
            $credit = DB::table('credit_notes')->where('id', $refund->credit_note_id)->where('status', 'posted')->lockForUpdate()->first();
            $tender = DB::table('tenders')->where('id', $refund->tender_id)->first();
            $used = (int) DB::table('credit_note_uses')->where('credit_note_id', $credit?->id)->whereNull('reversed_at')->sum('amount_minor');
            if ($credit === null || $tender === null || $used + (int) $refund->amount_minor > (int) $credit->amount_minor) {
                throw new BusinessRuleException('The credit is no longer available for this refund.', 'invalid_credit_refund');
            }
            $cashSession = null;
            if ($tender->type === 'cash') {
                $cashSession = $this->sessions->openSessionFor($actor);
                if ($cashSession === null || (int) $refund->amount_minor > $this->sessions->expected((int) $cashSession->id)) {
                    throw new BusinessRuleException('An open drawer with enough cash is required to confirm this refund.', 'open_cash_session_required');
                }
            }
            if ($credit->customer_id !== null) {
                $debitEntry = $this->ledger->recordReceivable($actor, (int) $credit->customer_id, [
                    'kind' => 'refund', 'direction' => 'debit', 'document_number' => $refund->number,
                    'source_type' => 'customer_refund', 'source_id' => $refundId, 'effective_date' => now()->toDateString(),
                    'currency' => $credit->currency, 'amount_minor' => $refund->amount_minor,
                ]);
                $this->ledger->allocateReceivable($actor, $debitEntry, (int) $credit->receivable_entry_id, (int) $refund->amount_minor, now()->toDateString());
            }
            DB::table('credit_note_uses')->insert([
                'credit_note_id' => $credit->id, 'use_type' => 'refund', 'source_id' => $refundId,
                'amount_minor' => $refund->amount_minor, 'created_at' => now(),
            ]);
            if ($cashSession !== null) {
                DB::table('cash_movements')->insert([
                    'cash_session_id' => $cashSession->id, 'direction' => 'out', 'category' => 'customer_refund',
                    'amount_minor' => $refund->amount_minor, 'source_type' => 'customer_refund', 'source_id' => $refundId,
                    'reference' => $refund->reference, 'operator_id' => $actor->id, 'confirmed_at' => now(),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            DB::table('customer_refunds')->where('id', $refundId)->update([
                'status' => 'confirmed', 'cash_session_id' => $cashSession?->id, 'updated_at' => now(),
            ]);
            $this->audit->record($actor->id, 'RET', 'customer_refund_confirmed', 'customer_refund', $refundId);
        }, 3);
    }

    /** Approved invoice credit with no physical return and therefore no stock movement (FR-RET-09). */
    public function financialCredit(User $actor, int $invoiceId, int $amountMinor, string $reason, int $approvalId, string $postingKey): int
    {
        return DB::transaction(function () use ($actor, $invoiceId, $amountMinor, $reason, $approvalId, $postingKey): int {
            $existing = DB::table('credit_notes')->where('posting_key', $postingKey)->first();
            if ($existing !== null) {
                return (int) $existing->id;
            }
            $invoice = DB::table('sales_invoices')->where('id', $invoiceId)->where('status', 'posted')->lockForUpdate()->first();
            $credited = (int) DB::table('credit_notes')->where('sales_invoice_id', $invoiceId)->where('status', 'posted')->sum('amount_minor');
            if ($invoice === null || $amountMinor < 1 || trim($reason) === '' || $credited + $amountMinor > (int) $invoice->total_minor) {
                throw new BusinessRuleException('The financial credit is invalid or exceeds the invoice total.', 'invalid_financial_credit');
            }
            if (! $this->approvals->check($actor, $approvalId, PermissionCode::CreditsPost, (int) $invoice->location_id, $invoice->register_id === null ? null : (int) $invoice->register_id, $amountMinor)) {
                throw new BusinessRuleException('An exact approved financial-credit exception is required.', 'financial_credit_approval_required');
            }
            $this->approvals->consume($actor, $approvalId, PermissionCode::CreditsPost, (int) $invoice->location_id, $invoice->register_id === null ? null : (int) $invoice->register_id, $amountMinor);
            $number = ($this->numbers)((int) $invoice->location_id, 'CRN');
            $creditId = DB::table('credit_notes')->insertGetId([
                'posting_key' => $postingKey, 'number' => $number, 'customer_return_id' => null,
                'sales_invoice_id' => $invoice->id, 'customer_id' => $invoice->customer_id,
                'currency' => $invoice->currency, 'amount_minor' => $amountMinor, 'status' => 'posted',
                'reason' => trim($reason), 'posted_by' => $actor->id, 'posted_at' => now(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($invoice->customer_id !== null) {
                $creditEntry = $this->ledger->recordReceivable($actor, (int) $invoice->customer_id, [
                    'kind' => 'credit', 'direction' => 'credit', 'document_number' => $number,
                    'source_type' => 'credit_note', 'source_id' => $creditId, 'effective_date' => now()->toDateString(),
                    'currency' => $invoice->currency, 'amount_minor' => $amountMinor,
                ]);
                DB::table('credit_notes')->where('id', $creditId)->update(['receivable_entry_id' => $creditEntry]);
                $outstanding = $invoice->receivable_entry_id === null ? 0 : $this->entryOutstanding((int) $invoice->receivable_entry_id, 'debit');
                if ($outstanding > 0) {
                    $apply = min($amountMinor, $outstanding);
                    $allocation = $this->ledger->allocateReceivable($actor, (int) $invoice->receivable_entry_id, $creditEntry, $apply, now()->toDateString());
                    DB::table('credit_note_uses')->insert([
                        'credit_note_id' => $creditId, 'use_type' => 'invoice', 'source_id' => $allocation,
                        'amount_minor' => $apply, 'created_at' => now(),
                    ]);
                }
            }
            $this->audit->record($actor->id, 'RET', 'financial_credit_posted', 'credit_note', $creditId, [
                'invoice_id' => $invoiceId, 'amount_minor' => $amountMinor, 'approval_id' => $approvalId, 'reason' => trim($reason),
            ]);

            return $creditId;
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

    /** Returnable physical quantity is dispatched less accepted and still-pending returns (BR-17). */
    public function invoiceEligibility(int $invoiceId): array
    {
        $invoice = DB::table('sales_invoices')->where('id', $invoiceId)->where('status', 'posted')->first();
        if ($invoice === null) {
            throw new BusinessRuleException('Choose a posted invoice.', 'invalid_return_invoice');
        }
        $window = (int) (DB::table('business_settings')->where('id', 1)->value('return_window_days') ?? 0);
        $windowEnds = $window > 0 ? CarbonImmutable::parse($invoice->invoice_date)->addDays($window)->toDateString() : null;
        $lines = DB::table('sales_invoice_lines as line')->join('item_variants as variant', 'variant.id', '=', 'line.item_variant_id')
            ->where('line.sales_invoice_id', $invoiceId)->orderBy('line.line_number')
            ->get(['line.*', 'variant.sku', 'variant.tracking_mode', 'variant.returnable'])
            ->map(function ($line) {
                $eligibility = $this->lineEligibility((int) $line->id);
                foreach ($eligibility as $key => $value) {
                    $line->{$key} = $value;
                }
                $line->serials = DB::table('stock_serial_holdings')->whereIn('id', $line->serial_holding_ids)
                    ->orderBy('serial')->get(['id', 'serial']);

                return $line;
            })->all();

        return ['invoice' => $invoice, 'lines' => $lines, 'return_window_ends' => $windowEnds];
    }

    private function lineEligibility(int $invoiceLineId): array
    {
        $fulfillmentLineIds = DB::table('sales_fulfillment_lines')->where('sales_invoice_line_id', $invoiceLineId)->pluck('id');
        $dispatched = DB::table('sales_fulfillment_lines')->whereIn('id', $fulfillmentLineIds)->get(['quantity'])
            ->sum(fn ($row): int => ExactMath::parseQuantity((string) $row->quantity));
        $committed = 0;
        $committedSerials = [];
        $returnLines = DB::table('customer_return_lines as line')->join('customer_returns as return', 'return.id', '=', 'line.customer_return_id')
            ->where('line.sales_invoice_line_id', $invoiceLineId)->where('return.status', '!=', 'cancelled')
            ->get(['return.status', 'line.expected_quantity', 'line.sellable_quantity', 'line.damaged_quantity',
                'line.serial_holding_ids', 'line.sellable_serial_holding_ids', 'line.damaged_serial_holding_ids']);
        foreach ($returnLines as $line) {
            if (in_array($line->status, ['requested', 'approved'], true)) {
                $committed += ExactMath::parseQuantity((string) $line->expected_quantity);
                $committedSerials = array_merge($committedSerials, json_decode($line->serial_holding_ids ?? '[]', true, 512, JSON_THROW_ON_ERROR));
            } else {
                $committed += ExactMath::parseQuantity((string) $line->sellable_quantity)
                    + ExactMath::parseQuantity((string) $line->damaged_quantity);
                $committedSerials = array_merge($committedSerials,
                    json_decode($line->sellable_serial_holding_ids ?? '[]', true, 512, JSON_THROW_ON_ERROR),
                    json_decode($line->damaged_serial_holding_ids ?? '[]', true, 512, JSON_THROW_ON_ERROR));
            }
        }
        $dispatchedSerials = DB::table('stock_serial_events')->where('event', 'dispatched')
            ->where('source_type', 'sales_fulfillment_line')->whereIn('source_id', $fulfillmentLineIds)
            ->pluck('stock_serial_holding_id')->map(fn ($id): int => (int) $id)->unique()->values()->all();

        return [
            'dispatched' => $dispatched,
            'committed' => $committed,
            'returnable' => max(0, $dispatched - $committed),
            'serial_holding_ids' => array_values(array_diff($dispatchedSerials, array_map('intval', $committedSerials))),
        ];
    }

    private function entryOutstanding(int $entryId, string $side): int
    {
        $entry = DB::table('customer_receivable_entries')->where('id', $entryId)->first();
        $column = $side === 'debit' ? 'debit_entry_id' : 'credit_entry_id';
        $allocated = (int) DB::table('customer_receivable_allocations')->where($column, $entryId)->whereNull('reversed_at')->sum('amount_minor');

        return max(0, (int) $entry->amount_minor - $allocated);
    }
}
