<?php

namespace App\Domain\Billing\Actions;

use App\Domain\Billing\Services\AllocateBillingNumber;
use App\Domain\Billing\Services\BillingAudit;
use App\Domain\Pricing\Services\ExactMath;
use App\Models\User;
use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Support\Facades\DB;

final class SupplierReturnService
{
    public function __construct(
        private readonly AllocateBillingNumber $numbers,
        private readonly BillingAudit $audit,
    ) {}

    public function record(User $actor, array $data): int
    {
        return DB::transaction(function () use ($actor, $data): int {
            $supplier = DB::table('suppliers')->where('id', $data['supplier_id'])->lockForUpdate()->first();
            $location = DB::table('locations')->where('id', $data['location_id'])->lockForUpdate()->first();
            if ($supplier === null || ! $supplier->active || $location === null || ! $location->active) {
                throw new BusinessRuleException('Returns require an active supplier and location.', 'invalid_supplier_return_party');
            }
            if (($data['lines'] ?? []) === []) {
                throw new BusinessRuleException('A supplier return needs at least one line.', 'supplier_return_lines_required');
            }
            $returnId = DB::table('supplier_returns')->insertGetId([
                'number' => $this->numbers->allocate('RET'), 'supplier_id' => $supplier->id,
                'location_id' => $location->id, 'return_date' => $data['return_date'],
                'dispatch_reference' => $data['dispatch_reference'], 'reason' => $data['reason'],
                'status' => 'draft', 'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach (array_values($data['lines']) as $position => $line) {
                $quantity = ExactMath::parseQuantity($line['quantity']);
                if ($quantity < 1) {
                    throw new BusinessRuleException('Return quantities must be greater than zero.', 'invalid_supplier_return_quantity');
                }
                if (! empty($line['goods_receipt_line_id'])) {
                    $receiptLine = DB::table('goods_receipt_lines as line')
                        ->join('goods_receipts as receipt', 'receipt.id', '=', 'line.goods_receipt_id')
                        ->where('line.id', $line['goods_receipt_line_id'])->lockForUpdate()
                        ->first(['line.*', 'receipt.supplier_id', 'receipt.destination_location_id', 'receipt.status']);
                    if ($receiptLine === null || $receiptLine->status !== 'posted'
                        || (int) $receiptLine->supplier_id !== (int) $supplier->id
                        || (int) $receiptLine->destination_location_id !== (int) $location->id
                        || (int) $receiptLine->item_variant_id !== (int) $line['item_variant_id']) {
                        throw new BusinessRuleException('Return lines must match a posted receipt for this supplier and location.', 'invalid_supplier_return_receipt');
                    }
                    $receivedField = match ($line['condition']) {
                        'sellable' => 'sellable_quantity', 'quarantined' => 'quarantined_quantity',
                        'damaged' => 'damaged_quantity', default => null,
                    };
                    if ($receivedField === null || $quantity > ExactMath::parseQuantity($receiptLine->{$receivedField})) {
                        throw new BusinessRuleException('Return quantity exceeds the receipt quantity in that condition.', 'supplier_return_exceeds_receipt');
                    }
                }
                DB::table('supplier_return_lines')->insert([
                    'supplier_return_id' => $returnId, 'goods_receipt_line_id' => $line['goods_receipt_line_id'] ?? null,
                    'item_variant_id' => $line['item_variant_id'], 'line_number' => $position + 1,
                    'quantity' => ExactMath::formatQuantity($quantity), 'condition' => $line['condition'],
                    'notes' => $line['notes'] ?? null,
                ]);
            }
            $this->audit->record($actor->id, 'supplier_return_recorded', 'supplier_return', $returnId);

            return $returnId;
        }, 3);
    }

    public function dispatch(User $actor, int $returnId): string
    {
        return DB::transaction(function () use ($actor, $returnId): string {
            $return = DB::table('supplier_returns')->where('id', $returnId)->lockForUpdate()->first();
            abort_if($return === null, 404);
            if ($return->status === 'dispatched') {
                return $return->number;
            }
            if ($return->status !== 'draft') {
                throw new BusinessRuleException('Only a draft supplier return can be dispatched.', 'supplier_return_not_draft');
            }
            $lines = DB::table('supplier_return_lines')->where('supplier_return_id', $returnId)->lockForUpdate()->get();
            foreach ($lines as $line) {
                $quantity = ExactMath::parseQuantity($line->quantity);
                if ($quantity > $this->availableQuantity((int) $return->location_id, (int) $line->item_variant_id, $line->condition)) {
                    throw new BusinessRuleException('Insufficient stock in the selected condition for this supplier return.', 'supplier_return_stock_unavailable');
                }
                if ($line->goods_receipt_line_id !== null) {
                    $alreadyReturned = DB::table('supplier_return_lines as lines')
                        ->join('supplier_returns as returns', 'returns.id', '=', 'lines.supplier_return_id')
                        ->where('lines.goods_receipt_line_id', $line->goods_receipt_line_id)
                        ->where('lines.condition', $line->condition)
                        ->where('returns.status', 'dispatched')->sum('lines.quantity');
                    $receiptLine = DB::table('goods_receipt_lines')->where('id', $line->goods_receipt_line_id)->first();
                    $received = match ($line->condition) {
                        'sellable' => $receiptLine->sellable_quantity,
                        'quarantined' => $receiptLine->quarantined_quantity,
                        'damaged' => $receiptLine->damaged_quantity,
                    };
                    if ($quantity + $this->scaled((string) $alreadyReturned) > ExactMath::parseQuantity($received)) {
                        throw new BusinessRuleException('Cumulative returns exceed the linked receipt quantity.', 'supplier_return_exceeds_receipt');
                    }
                }
                DB::table('stock_movements')->insert([
                    'location_id' => $return->location_id, 'item_variant_id' => $line->item_variant_id,
                    'quantity' => '-'.ExactMath::formatQuantity($quantity), 'condition' => $line->condition,
                    'movement_kind' => 'supplier_return', 'source_type' => 'supplier_return',
                    'source_id' => $returnId, 'source_line_id' => $line->id,
                    'operator_id' => $actor->id, 'effective_date' => $return->return_date, 'created_at' => now(),
                ]);
            }
            DB::table('supplier_returns')->where('id', $returnId)->update([
                'status' => 'dispatched', 'dispatched_by' => $actor->id,
                'dispatched_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record($actor->id, 'supplier_return_dispatched', 'supplier_return', $returnId, [
                'line_count' => $lines->count(), 'financial_credit_created' => false,
            ]);

            return $return->number;
        }, 3);
    }

    private function availableQuantity(int $locationId, int $variantId, string $condition): int
    {
        $movement = (string) DB::table('stock_movements')->where('location_id', $locationId)
            ->where('item_variant_id', $variantId)->where('condition', $condition)->sum('quantity');
        $opening = 0;
        if ($condition === 'sellable') {
            $opening = (int) DB::table('opening_stock')->where('location_id', $locationId)
                ->where('item_variant_id', $variantId)->sum('available_quantity') * ExactMath::QUANTITY_SCALE;
        }

        return $opening + $this->scaled($movement);
    }

    private function scaled(string $quantity): int
    {
        $negative = str_starts_with($quantity, '-');
        $scaled = ExactMath::parseQuantity(ltrim($quantity, '-'));

        return $negative ? -$scaled : $scaled;
    }
}
