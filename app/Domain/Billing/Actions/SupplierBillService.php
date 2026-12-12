<?php

namespace App\Domain\Billing\Actions;

use App\Domain\Billing\Services\AllocateBillingNumber;
use App\Domain\Billing\Services\BillingAudit;
use App\Domain\Costing\Services\PeriodGuard;
use App\Domain\Parties\Services\AccountLedger;
use App\Domain\Pricing\Services\ExactMath;
use App\Models\User;
use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Support\Facades\DB;

final class SupplierBillService
{
    public function __construct(
        private readonly AllocateBillingNumber $numbers,
        private readonly BillingAudit $audit,
        private readonly AccountLedger $ledger,
    ) {}

    public function record(User $actor, array $data): int
    {
        return DB::transaction(function () use ($actor, $data): int {
            $supplier = DB::table('suppliers')->where('id', $data['supplier_id'])->lockForUpdate()->first();
            if ($supplier === null || ! $supplier->active) {
                throw new BusinessRuleException('Choose an active supplier.', 'inactive_supplier');
            }
            if ($data['due_date'] < $data['bill_date']) {
                throw new BusinessRuleException('The due date cannot be before the bill date.', 'invalid_bill_due_date');
            }
            if (($data['lines'] ?? []) === []) {
                throw new BusinessRuleException('A supplier bill needs at least one line.', 'supplier_bill_lines_required');
            }

            $normalizedInvoice = mb_strtoupper(preg_replace('/\s+/', '', trim($data['supplier_invoice_number'])));
            $duplicate = DB::table('supplier_bills')
                ->where('supplier_id', $supplier->id)
                ->where('normalized_invoice_number', $normalizedInvoice)
                ->whereNot('status', 'reversed')->orderBy('id')->first();
            $currency = DB::table('business_settings')->where('id', 1)->value('currency') ?? 'LKR';
            $billId = DB::table('supplier_bills')->insertGetId([
                'supplier_id' => $supplier->id,
                'supplier_invoice_number' => trim($data['supplier_invoice_number']),
                'normalized_invoice_number' => $normalizedInvoice,
                'bill_date' => $data['bill_date'], 'due_date' => $data['due_date'],
                'status' => 'draft', 'currency' => $currency, 'notes' => $data['notes'] ?? null,
                'duplicate_of_id' => $duplicate?->id,
                'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
            ]);

            $totals = ['subtotal_minor' => 0, 'tax_minor' => 0, 'adjustment_minor' => 0, 'total_minor' => 0];
            $hasMismatch = false;
            foreach (array_values($data['lines']) as $position => $line) {
                $lineType = $line['line_type'];
                if ($lineType === 'item' && empty($line['item_variant_id'])) {
                    throw new BusinessRuleException('Item bill lines require an item variant.', 'bill_item_required');
                }
                if ($lineType === 'expense' && empty($line['expense_account'])) {
                    throw new BusinessRuleException('Expense bill lines require an expense account.', 'bill_expense_account_required');
                }
                $quantity = ExactMath::parseQuantity($line['quantity']);
                if ($quantity < 1) {
                    throw new BusinessRuleException('Bill line quantity must be greater than zero.', 'invalid_bill_quantity');
                }
                $unitRate = (int) $line['unit_rate_minor'];
                $subtotal = ExactMath::multiplyDivideHalfUp($quantity, $unitRate, ExactMath::QUANTITY_SCALE);
                $tax = (int) ($line['tax_minor'] ?? 0);
                $adjustment = (int) ($line['adjustment_minor'] ?? 0);
                $total = $subtotal + $tax + $adjustment;
                if ($total < 0) {
                    throw new BusinessRuleException('A bill line total cannot be negative.', 'negative_bill_line_total');
                }

                $match = $this->matchLine($supplier->id, $line, $quantity, $unitRate);
                $hasMismatch = $hasMismatch || $match['status'] === 'mismatch';
                DB::table('supplier_bill_lines')->insert([
                    'supplier_bill_id' => $billId, 'line_number' => $position + 1,
                    'line_type' => $lineType, 'item_variant_id' => $line['item_variant_id'] ?? null,
                    'expense_account' => $line['expense_account'] ?? null,
                    'description' => $line['description'],
                    'quantity' => ExactMath::formatQuantity($quantity), 'unit_rate_minor' => $unitRate,
                    'subtotal_minor' => $subtotal, 'tax_minor' => $tax, 'adjustment_minor' => $adjustment,
                    'total_minor' => $total, 'purchase_order_line_id' => $line['purchase_order_line_id'] ?? null,
                    'goods_receipt_line_id' => $line['goods_receipt_line_id'] ?? null,
                    'match_status' => $match['status'], 'match_details' => json_encode($match['details'], JSON_THROW_ON_ERROR),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                foreach (array_keys($totals) as $key) {
                    $totals[$key] += match ($key) {
                        'subtotal_minor' => $subtotal, 'tax_minor' => $tax,
                        'adjustment_minor' => $adjustment, default => $total,
                    };
                }
            }
            if ($totals['total_minor'] <= 0) {
                throw new BusinessRuleException('A supplier bill total must be greater than zero.', 'invalid_bill_total');
            }
            DB::table('supplier_bills')->where('id', $billId)->update($totals + ['updated_at' => now()]);
            $this->audit->record($actor->id, 'supplier_bill_recorded', 'supplier_bill', $billId, [
                'duplicate_of_id' => $duplicate?->id, 'has_mismatch' => $hasMismatch,
            ] + $totals);

            return $billId;
        }, 3);
    }

    public function resolve(User $actor, int $billId, string $kind, string $reason): void
    {
        DB::transaction(function () use ($actor, $billId, $kind, $reason): void {
            $bill = DB::table('supplier_bills')->where('id', $billId)->lockForUpdate()->first();
            abort_if($bill === null, 404);
            if ($bill->status !== 'draft') {
                throw new BusinessRuleException('Only a draft bill can be resolved.', 'supplier_bill_not_draft');
            }
            if ($kind === 'duplicate') {
                if ($bill->duplicate_of_id === null) {
                    throw new BusinessRuleException('This bill has no duplicate warning.', 'no_duplicate_warning');
                }
                DB::table('supplier_bills')->where('id', $billId)->update([
                    'duplicate_resolution' => $reason, 'duplicate_resolved_by' => $actor->id,
                    'duplicate_resolved_at' => now(), 'updated_at' => now(),
                ]);
            } elseif ($kind === 'mismatch') {
                if (! DB::table('supplier_bill_lines')->where('supplier_bill_id', $billId)->where('match_status', 'mismatch')->exists()) {
                    throw new BusinessRuleException('This bill has no receipt or price mismatch.', 'no_bill_mismatch');
                }
                DB::table('supplier_bills')->where('id', $billId)->update([
                    'mismatch_resolution' => $reason, 'mismatch_resolved_by' => $actor->id,
                    'mismatch_resolved_at' => now(), 'updated_at' => now(),
                ]);
            } else {
                throw new BusinessRuleException('Unknown bill resolution type.', 'invalid_bill_resolution');
            }
            $this->audit->record($actor->id, 'supplier_bill_'.$kind.'_resolved', 'supplier_bill', $billId, ['reason' => $reason]);
        }, 3);
    }

    public function post(User $actor, int $billId): string
    {
        return DB::transaction(function () use ($actor, $billId): string {
            $bill = DB::table('supplier_bills')->where('id', $billId)->lockForUpdate()->first();
            abort_if($bill === null, 404);
            if ($bill->status === 'posted') {
                return $bill->number;
            }
            if ($bill->status !== 'draft') {
                throw new BusinessRuleException('Only a draft supplier bill can be posted.', 'supplier_bill_not_draft');
            }
            app(PeriodGuard::class)->assertOpen((string) $bill->bill_date);
            if ($bill->duplicate_of_id !== null && $bill->duplicate_resolved_at === null) {
                throw new BusinessRuleException('Resolve the duplicate supplier invoice warning before posting.', 'duplicate_bill_resolution_required');
            }
            if (DB::table('supplier_bill_lines')->where('supplier_bill_id', $billId)->where('match_status', 'mismatch')->exists()
                && $bill->mismatch_resolved_at === null) {
                throw new BusinessRuleException('Resolve bill-to-order or receipt mismatches before posting.', 'bill_mismatch_resolution_required');
            }

            $number = $this->numbers->allocate('BIL');
            $entryId = $this->ledger->recordPayable($actor, (int) $bill->supplier_id, [
                'kind' => 'bill', 'direction' => 'credit', 'document_number' => $number,
                'source_type' => 'supplier_bill', 'source_id' => $billId,
                'effective_date' => $bill->bill_date, 'due_date' => $bill->due_date,
                'currency' => $bill->currency, 'amount_minor' => (int) $bill->total_minor,
            ]);
            DB::table('supplier_bills')->where('id', $billId)->update([
                'number' => $number, 'status' => 'posted', 'payable_entry_id' => $entryId,
                'posted_by' => $actor->id, 'posted_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record($actor->id, 'supplier_bill_posted', 'supplier_bill', $billId, [
                'number' => $number, 'payable_entry_id' => $entryId, 'total_minor' => (int) $bill->total_minor,
                'stock_movements_created' => 0,
            ]);

            return $number;
        }, 3);
    }

    private function matchLine(int $supplierId, array $line, int $quantity, int $unitRate): array
    {
        if (($line['line_type'] ?? null) !== 'item') {
            return ['status' => 'not_applicable', 'details' => []];
        }
        $orderLine = empty($line['purchase_order_line_id']) ? null : DB::table('purchase_order_lines as line')
            ->join('purchase_orders as po', 'po.id', '=', 'line.purchase_order_id')
            ->where('line.id', $line['purchase_order_line_id'])->first(['line.*', 'po.supplier_id']);
        $receiptLine = empty($line['goods_receipt_line_id']) ? null : DB::table('goods_receipt_lines as line')
            ->join('goods_receipts as receipt', 'receipt.id', '=', 'line.goods_receipt_id')
            ->where('line.id', $line['goods_receipt_line_id'])->first(['line.*', 'receipt.supplier_id', 'receipt.status']);
        if ($orderLine === null && $receiptLine === null) {
            return ['status' => 'unmatched', 'details' => []];
        }
        if (($orderLine !== null && (int) $orderLine->supplier_id !== $supplierId)
            || ($receiptLine !== null && ((int) $receiptLine->supplier_id !== $supplierId || $receiptLine->status !== 'posted'))) {
            throw new BusinessRuleException('Bill matches must belong to this supplier and posted receipt.', 'invalid_bill_match');
        }
        if ($orderLine !== null && (int) $orderLine->item_variant_id !== (int) $line['item_variant_id']) {
            throw new BusinessRuleException('The bill item does not match its purchase order line.', 'bill_order_item_mismatch');
        }
        if ($receiptLine !== null && (int) $receiptLine->item_variant_id !== (int) $line['item_variant_id']) {
            throw new BusinessRuleException('The bill item does not match its goods receipt line.', 'bill_receipt_item_mismatch');
        }
        if ($orderLine !== null && $receiptLine !== null
            && (int) $receiptLine->purchase_order_line_id !== (int) $orderLine->id) {
            throw new BusinessRuleException('The selected goods receipt line does not belong to the selected order line.', 'bill_order_receipt_mismatch');
        }

        $received = $receiptLine === null ? null : ExactMath::parseQuantity($receiptLine->sellable_quantity)
            + ExactMath::parseQuantity($receiptLine->quarantined_quantity)
            + ExactMath::parseQuantity($receiptLine->damaged_quantity);
        $previouslyBilled = $receiptLine === null ? 0 : $this->scaledQuantity((string) DB::table('supplier_bill_lines as line')
            ->join('supplier_bills as bill', 'bill.id', '=', 'line.supplier_bill_id')
            ->where('line.goods_receipt_line_id', $receiptLine->id)
            ->whereNot('bill.status', 'reversed')->sum('line.quantity'));
        $expectedRate = $orderLine?->unit_rate_minor ?? $receiptLine?->unit_cost_minor;
        $details = [
            'billed_quantity' => ExactMath::formatQuantity($quantity),
            'received_quantity' => $received === null ? null : ExactMath::formatQuantity($received),
            'previously_billed_quantity' => ExactMath::formatQuantity($previouslyBilled),
            'billed_unit_rate_minor' => $unitRate,
            'expected_unit_rate_minor' => $expectedRate === null ? null : (int) $expectedRate,
        ];
        $mismatch = ($received !== null && $quantity + $previouslyBilled > $received)
            || ($expectedRate !== null && $unitRate !== (int) $expectedRate);

        return ['status' => $mismatch ? 'mismatch' : 'matched', 'details' => $details];
    }

    private function scaledQuantity(string $quantity): int
    {
        return ExactMath::parseQuantity($quantity === '' ? '0' : $quantity);
    }
}
