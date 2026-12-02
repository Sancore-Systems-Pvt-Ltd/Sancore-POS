<?php

namespace App\Domain\Purchasing\Actions;

use App\Domain\Pricing\Services\ExactMath;
use App\Domain\Purchasing\Enums\GoodsReceiptStatus;
use App\Domain\Purchasing\Services\AllocatePurchasingNumber;
use App\Domain\Purchasing\Services\PurchasingAudit;
use App\Models\User;
use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Support\Facades\DB;

final class GoodsReceiptWriter
{
    public function __construct(
        private readonly AllocatePurchasingNumber $numbers,
        private readonly PurchasingAudit $audit,
    ) {}

    public function create(User $actor, array $data): int
    {
        return DB::transaction(function () use ($actor, $data): int {
            $order = null;
            if (($data['purchase_order_id'] ?? null) !== null) {
                $order = DB::table('purchase_orders')->where('id', $data['purchase_order_id'])->lockForUpdate()->first();
                if ($order === null || ! in_array($order->status, ['issued', 'partially_received'], true)) {
                    throw new BusinessRuleException('Choose an open issued purchase order.', 'purchase_order_not_open');
                }
                $data['supplier_id'] = (int) $order->supplier_id;
                $data['destination_location_id'] = (int) $order->destination_location_id;
            } elseif (trim((string) ($data['standalone_reason'] ?? '')) === '') {
                throw new BusinessRuleException('A standalone receipt requires a reason.', 'standalone_receipt_reason_required');
            }
            $supplier = DB::table('suppliers')->where('id', $data['supplier_id'])->lockForUpdate()->first();
            $location = DB::table('locations')->where('id', $data['destination_location_id'])->lockForUpdate()->first();
            if ($supplier === null || ! $supplier->active) {
                throw new BusinessRuleException('Choose an active supplier.', 'inactive_supplier');
            }
            if ($location === null || ! $location->active) {
                throw new BusinessRuleException('Choose an active destination location.', 'inactive_destination');
            }
            if (($data['lines'] ?? []) === []) {
                throw new BusinessRuleException('A goods receipt needs at least one line.', 'goods_receipt_lines_required');
            }
            $receiptId = DB::table('goods_receipts')->insertGetId([
                'number' => $this->numbers->allocate((int) $location->id, 'GR'),
                'purchase_order_id' => $order?->id,
                'supplier_id' => $supplier->id,
                'destination_location_id' => $location->id,
                'status' => GoodsReceiptStatus::Draft->value,
                'receipt_date' => $data['receipt_date'],
                'delivery_reference' => $data['delivery_reference'] ?? null,
                'standalone_reason' => $order === null ? trim($data['standalone_reason']) : null,
                'notes' => $data['notes'] ?? null,
                'received_by' => $actor->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            foreach (array_values($data['lines']) as $position => $line) {
                $orderLine = null;
                if ($order !== null) {
                    $orderLine = DB::table('purchase_order_lines')
                        ->where('id', $line['purchase_order_line_id'] ?? 0)
                        ->where('purchase_order_id', $order->id)->lockForUpdate()->first();
                    if ($orderLine === null) {
                        throw new BusinessRuleException('Receipt lines must belong to the selected purchase order.', 'invalid_purchase_order_line');
                    }
                    $line['item_variant_id'] = (int) $orderLine->item_variant_id;
                    $line['unit_cost_minor'] = (int) $orderLine->unit_rate_minor;
                }
                $variant = DB::table('item_variants')->where('id', $line['item_variant_id'])->lockForUpdate()->first();
                if ($variant === null || ! $variant->active) {
                    throw new BusinessRuleException('Every receipt line must use an active item variant.', 'inactive_receipt_item');
                }
                $quantities = [];
                foreach (['sellable', 'quarantined', 'damaged', 'rejected', 'shortage'] as $condition) {
                    $quantities[$condition] = ExactMath::parseQuantity($line[$condition.'_quantity'] ?? '0');
                }
                $stockQuantity = $quantities['sellable'] + $quantities['quarantined'] + $quantities['damaged'];
                if ($stockQuantity + $quantities['rejected'] + $quantities['shortage'] < 1) {
                    throw new BusinessRuleException('A receipt line needs a classified quantity.', 'receipt_classification_required');
                }
                $unitCost = (int) ($line['unit_cost_minor'] ?? 0);
                if ($order === null && $unitCost < 1) {
                    throw new BusinessRuleException('A standalone receipt requires a positive provisional unit cost.', 'standalone_receipt_cost_required');
                }
                $overage = 0;
                $outstanding = 0;
                if ($orderLine !== null) {
                    $outstanding = max(0, ExactMath::parseQuantity((string) $orderLine->ordered_quantity)
                        - ExactMath::parseQuantity((string) $orderLine->received_quantity)
                        - ExactMath::parseQuantity((string) $orderLine->cancelled_quantity));
                    $overage = max(0, $stockQuantity - $outstanding);
                }
                $receiptLineId = DB::table('goods_receipt_lines')->insertGetId([
                    'goods_receipt_id' => $receiptId,
                    'purchase_order_line_id' => $orderLine?->id,
                    'item_variant_id' => $variant->id,
                    'line_number' => $position + 1,
                    'sellable_quantity' => ExactMath::formatQuantity($quantities['sellable']),
                    'quarantined_quantity' => ExactMath::formatQuantity($quantities['quarantined']),
                    'damaged_quantity' => ExactMath::formatQuantity($quantities['damaged']),
                    'rejected_quantity' => ExactMath::formatQuantity($quantities['rejected']),
                    'shortage_quantity' => ExactMath::formatQuantity($quantities['shortage']),
                    'over_receipt_quantity' => ExactMath::formatQuantity($overage),
                    'unit_cost_minor' => $unitCost,
                    'notes' => $line['notes'] ?? null,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                if ($overage > 0) {
                    if (trim((string) ($line['overage_reason'] ?? '')) === '') {
                        throw new BusinessRuleException('Over-receipt requires a reason and manager approval.', 'over_receipt_reason_required');
                    }
                    DB::table('receipt_overage_approvals')->insert([
                        'goods_receipt_line_id' => $receiptLineId,
                        'outstanding_quantity' => ExactMath::formatQuantity($outstanding),
                        'requested_quantity' => ExactMath::formatQuantity($stockQuantity),
                        'overage_quantity' => ExactMath::formatQuantity($overage),
                        'reason' => trim($line['overage_reason']),
                        'requested_by' => $actor->id,
                        'status' => 'pending',
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
                $this->storeSerials($receiptLineId, $variant, $line['serials'] ?? [], $quantities);
            }
            $this->audit->record($actor->id, 'goods_receipt_created', 'goods_receipt', $receiptId, ['purchase_order_id' => $order?->id]);

            return $receiptId;
        }, 3);
    }

    public function approveOverage(User $actor, int $receiptLineId): void
    {
        DB::transaction(function () use ($actor, $receiptLineId): void {
            $approval = DB::table('receipt_overage_approvals')->where('goods_receipt_line_id', $receiptLineId)->lockForUpdate()->first();
            abort_if($approval === null, 404);
            if ($approval->status !== 'pending') {
                throw new BusinessRuleException('This over-receipt has already been decided.', 'over_receipt_already_decided');
            }
            if ((int) $approval->requested_by === (int) $actor->id) {
                throw new BusinessRuleException('The requester cannot approve their own over-receipt.', 'over_receipt_self_approval');
            }
            DB::table('receipt_overage_approvals')->where('id', $approval->id)->update([
                'status' => 'approved', 'approved_by' => $actor->id, 'decided_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record($actor->id, 'over_receipt_approved', 'goods_receipt_line', $receiptLineId, ['overage_quantity' => $approval->overage_quantity]);
        }, 3);
    }

    private function storeSerials(int $receiptLineId, object $variant, array $serials, array $quantities): void
    {
        if ($variant->tracking_mode !== 'serialized') {
            if ($serials !== []) {
                throw new BusinessRuleException('Serials can only be supplied for serialized variants.', 'serials_not_allowed');
            }

            return;
        }
        $expected = $quantities['sellable'] + $quantities['quarantined'] + $quantities['damaged'];
        if ($expected % ExactMath::QUANTITY_SCALE !== 0 || count($serials) !== intdiv($expected, ExactMath::QUANTITY_SCALE)) {
            throw new BusinessRuleException('Serialized receipt quantity must be whole and match the serial count.', 'serial_count_mismatch');
        }
        $counts = ['sellable' => 0, 'quarantined' => 0, 'damaged' => 0];
        foreach ($serials as $entry) {
            $condition = $entry['condition'] ?? 'sellable';
            if (! array_key_exists($condition, $counts)) {
                throw new BusinessRuleException('Serial condition must be sellable, quarantined, or damaged.', 'invalid_serial_condition');
            }
            $serial = trim($entry['serial']);
            $normalized = mb_strtoupper($serial);
            if ($serial === '') {
                throw new BusinessRuleException('Serial numbers cannot be blank.', 'blank_serial');
            }
            if (DB::table('goods_receipt_serials')
                ->where('item_variant_id', $variant->id)
                ->where('normalized_serial', $normalized)->exists()) {
                throw new BusinessRuleException("Serial {$serial} has already been recorded for this item.", 'duplicate_receipt_serial');
            }
            DB::table('goods_receipt_serials')->insert([
                'goods_receipt_line_id' => $receiptLineId, 'item_variant_id' => $variant->id,
                'serial' => $serial, 'normalized_serial' => $normalized, 'condition' => $condition,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $counts[$condition]++;
        }
        foreach ($counts as $condition => $count) {
            if ($count * ExactMath::QUANTITY_SCALE !== $quantities[$condition]) {
                throw new BusinessRuleException('Serial conditions must match the classified quantities.', 'serial_condition_mismatch');
            }
        }
    }
}
