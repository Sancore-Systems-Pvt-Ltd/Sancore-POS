<?php

namespace App\Domain\Purchasing\Actions;

use App\Domain\Costing\Services\PeriodGuard;
use App\Domain\Pricing\Services\ExactMath;
use App\Domain\Purchasing\Services\PurchasingAudit;
use App\Models\User;
use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Support\Facades\DB;

final class ReceiptPoster
{
    public function __construct(
        private readonly PurchasingAudit $audit,
        private readonly PeriodGuard $periods,
    ) {}

    public function post(User $actor, int $receiptId, string $postingKey): void
    {
        DB::transaction(function () use ($actor, $receiptId, $postingKey): void {
            $receipt = DB::table('goods_receipts')->where('id', $receiptId)->lockForUpdate()->first();
            abort_if($receipt === null, 404);
            if ($receipt->status === 'posted') {
                if (hash_equals((string) $receipt->posting_key, $postingKey)) {
                    return;
                }
                throw new BusinessRuleException('This receipt has already been posted.', 'receipt_already_posted');
            }
            if ($receipt->status !== 'draft') {
                throw new BusinessRuleException('Only a draft receipt can be posted.', 'receipt_not_draft');
            }
            $this->periods->assertOpen((string) $receipt->receipt_date);
            if (DB::table('receipt_overage_approvals as approval')
                ->join('goods_receipt_lines as line', 'line.id', '=', 'approval.goods_receipt_line_id')
                ->where('line.goods_receipt_id', $receiptId)->where('approval.status', '!=', 'approved')->exists()) {
                throw new BusinessRuleException('Manager approval is required before posting an over-receipt.', 'over_receipt_approval_required');
            }
            $supplier = DB::table('suppliers')->where('id', $receipt->supplier_id)->lockForUpdate()->first();
            $location = DB::table('locations')->where('id', $receipt->destination_location_id)->lockForUpdate()->first();
            if ($supplier === null || ! $supplier->active || $location === null || ! $location->active) {
                throw new BusinessRuleException('The supplier and destination must remain active when the receipt is posted.', 'inactive_receipt_party_or_location');
            }

            $lines = DB::table('goods_receipt_lines')->where('goods_receipt_id', $receiptId)->orderBy('line_number')->lockForUpdate()->get();
            foreach ($lines as $line) {
                $variant = DB::table('item_variants')->where('id', $line->item_variant_id)->lockForUpdate()->first();
                if ($variant === null || ! $variant->active) {
                    throw new BusinessRuleException('Receipt items must remain active when posted.', 'inactive_receipt_item');
                }
                $received = 0;
                foreach ($this->conditionQuantities($line) as $condition => $quantity) {
                    if ($quantity < 1) {
                        continue;
                    }
                    $movementId = DB::table('stock_movements')->insertGetId([
                        'location_id' => $receipt->destination_location_id,
                        'item_variant_id' => $line->item_variant_id,
                        'quantity' => ExactMath::formatQuantity($quantity),
                        'condition' => $condition,
                        'movement_kind' => 'receipt',
                        'source_type' => 'goods_receipt',
                        'source_id' => $receiptId,
                        'source_line_id' => $line->id,
                        'operator_id' => $actor->id,
                        'effective_date' => $receipt->receipt_date,
                        'created_at' => now(),
                    ]);
                    $this->activateSerials($actor, $receiptId, $receipt, $line, $condition, $movementId);
                    $received += $quantity;
                }
                DB::table('inventory_cost_layers')->insert([
                    'location_id' => $receipt->destination_location_id,
                    'item_variant_id' => $line->item_variant_id,
                    'goods_receipt_line_id' => $line->id,
                    'received_quantity' => ExactMath::formatQuantity($received),
                    'remaining_quantity' => ExactMath::formatQuantity($received),
                    'unit_cost_minor' => $line->unit_cost_minor,
                    'provisional' => true,
                    'effective_date' => $receipt->receipt_date,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                if ($line->purchase_order_line_id !== null) {
                    $orderLine = DB::table('purchase_order_lines')->where('id', $line->purchase_order_line_id)->lockForUpdate()->first();
                    DB::table('purchase_order_lines')->where('id', $orderLine->id)->update([
                        'received_quantity' => ExactMath::formatQuantity(
                            ExactMath::parseQuantity((string) $orderLine->received_quantity) + $received
                        ),
                        'updated_at' => now(),
                    ]);
                }
            }
            if ($receipt->purchase_order_id !== null) {
                $this->refreshOrderStatus((int) $receipt->purchase_order_id);
            }
            DB::table('goods_receipts')->where('id', $receiptId)->update([
                'status' => 'posted', 'posted_by' => $actor->id, 'posted_at' => now(),
                'posting_key' => $postingKey, 'updated_at' => now(),
            ]);
            $this->audit->record($actor->id, 'goods_receipt_posted', 'goods_receipt', $receiptId, ['posting_key' => $postingKey]);
        }, 3);
    }

    public function reverse(User $actor, int $receiptId, string $reason, string $reversalKey): void
    {
        DB::transaction(function () use ($actor, $receiptId, $reason, $reversalKey): void {
            $receipt = DB::table('goods_receipts')->where('id', $receiptId)->lockForUpdate()->first();
            abort_if($receipt === null, 404);
            if ($receipt->status === 'reversed') {
                $existing = DB::table('goods_receipt_reversals')->where('goods_receipt_id', $receiptId)->first();
                if ($existing !== null && hash_equals((string) $existing->reversal_key, $reversalKey)) {
                    return;
                }
                throw new BusinessRuleException('This receipt has already been reversed.', 'receipt_already_reversed');
            }
            if ($receipt->status !== 'posted') {
                throw new BusinessRuleException('Only a posted receipt can be reversed.', 'receipt_not_posted');
            }
            $this->periods->assertOpen(now()->toDateString());
            $lines = DB::table('goods_receipt_lines')->where('goods_receipt_id', $receiptId)->lockForUpdate()->get();
            foreach ($lines as $line) {
                $layer = DB::table('inventory_cost_layers')->where('goods_receipt_line_id', $line->id)->lockForUpdate()->first();
                if ($layer === null || $layer->reversed_at !== null
                    || ExactMath::parseQuantity((string) $layer->remaining_quantity) !== ExactMath::parseQuantity((string) $layer->received_quantity)) {
                    throw new BusinessRuleException('Receipt cost has already been consumed or adjusted and cannot be reversed.', 'receipt_cost_consumed');
                }
                foreach ($this->conditionQuantities($line) as $condition => $quantity) {
                    if ($quantity < 1) {
                        continue;
                    }
                    $balance = DB::table('stock_movements')
                        ->where('location_id', $receipt->destination_location_id)
                        ->where('item_variant_id', $line->item_variant_id)
                        ->where('condition', $condition)->lockForUpdate()->sum('quantity');
                    if (ExactMath::parseQuantity((string) max(0, $balance)) < $quantity) {
                        throw new BusinessRuleException('Receipt stock has been consumed or moved and cannot be reversed.', 'receipt_stock_unavailable');
                    }
                }
                $serialIds = DB::table('goods_receipt_serials')->where('goods_receipt_line_id', $line->id)->pluck('id');
                if ($serialIds->isNotEmpty() && DB::table('stock_serial_holdings')->whereIn('receipt_serial_id', $serialIds)->where('active', false)->exists()) {
                    throw new BusinessRuleException('A received serial has been released or moved and the receipt cannot be reversed.', 'receipt_serial_unavailable');
                }
            }

            $reversalId = DB::table('goods_receipt_reversals')->insertGetId([
                'goods_receipt_id' => $receiptId, 'reason' => trim($reason), 'reversed_by' => $actor->id,
                'reversed_at' => now(), 'reversal_key' => $reversalKey,
            ]);
            foreach ($lines as $line) {
                $received = 0;
                foreach ($this->conditionQuantities($line) as $condition => $quantity) {
                    if ($quantity < 1) {
                        continue;
                    }
                    $original = DB::table('stock_movements')
                        ->where('source_type', 'goods_receipt')->where('source_line_id', $line->id)
                        ->where('movement_kind', 'receipt')->where('condition', $condition)->first();
                    DB::table('stock_movements')->insert([
                        'location_id' => $receipt->destination_location_id,
                        'item_variant_id' => $line->item_variant_id,
                        'quantity' => '-'.ExactMath::formatQuantity($quantity),
                        'condition' => $condition,
                        'movement_kind' => 'receipt_reversal',
                        'source_type' => 'goods_receipt_reversal',
                        'source_id' => $reversalId,
                        'source_line_id' => $line->id,
                        'reversal_of_id' => $original?->id,
                        'operator_id' => $actor->id,
                        'effective_date' => now()->toDateString(),
                        'created_at' => now(),
                    ]);
                    $received += $quantity;
                }
                $serials = DB::table('stock_serial_holdings')->whereIn('receipt_serial_id',
                    DB::table('goods_receipt_serials')->where('goods_receipt_line_id', $line->id)->select('id')
                )->where('active', true)->lockForUpdate()->get();
                foreach ($serials as $holding) {
                    DB::table('stock_serial_holdings')->where('id', $holding->id)->update([
                        'active' => false, 'active_lookup_key' => null, 'released_at' => now(), 'updated_at' => now(),
                    ]);
                    DB::table('stock_serial_events')->insert([
                        'stock_serial_holding_id' => $holding->id, 'event' => 'receipt_reversed',
                        'source_type' => 'goods_receipt_reversal', 'source_id' => $reversalId,
                        'actor_id' => $actor->id, 'from_condition' => $holding->condition,
                        'to_condition' => null, 'created_at' => now(),
                    ]);
                }
                DB::table('inventory_cost_layers')->where('goods_receipt_line_id', $line->id)->update([
                    'remaining_quantity' => '0.000000', 'reversed_at' => now(), 'updated_at' => now(),
                ]);
                if ($line->purchase_order_line_id !== null) {
                    $orderLine = DB::table('purchase_order_lines')->where('id', $line->purchase_order_line_id)->lockForUpdate()->first();
                    $next = max(0, ExactMath::parseQuantity((string) $orderLine->received_quantity) - $received);
                    DB::table('purchase_order_lines')->where('id', $orderLine->id)->update([
                        'received_quantity' => ExactMath::formatQuantity($next), 'updated_at' => now(),
                    ]);
                }
            }
            if ($receipt->purchase_order_id !== null) {
                $this->refreshOrderStatus((int) $receipt->purchase_order_id);
            }
            DB::table('goods_receipts')->where('id', $receiptId)->update(['status' => 'reversed', 'updated_at' => now()]);
            $this->audit->record($actor->id, 'goods_receipt_reversed', 'goods_receipt', $receiptId, ['reason' => trim($reason)]);
        }, 3);
    }

    private function conditionQuantities(object $line): array
    {
        return [
            'sellable' => ExactMath::parseQuantity((string) $line->sellable_quantity),
            'quarantined' => ExactMath::parseQuantity((string) $line->quarantined_quantity),
            'damaged' => ExactMath::parseQuantity((string) $line->damaged_quantity),
        ];
    }

    private function activateSerials(User $actor, int $receiptId, object $receipt, object $line, string $condition, int $movementId): void
    {
        $serials = DB::table('goods_receipt_serials')->where('goods_receipt_line_id', $line->id)->where('condition', $condition)->lockForUpdate()->get();
        foreach ($serials as $serial) {
            $activeKey = $serial->item_variant_id.':'.$serial->normalized_serial;
            if (DB::table('stock_serial_holdings')->where('active_lookup_key', $activeKey)->exists()) {
                throw new BusinessRuleException("Serial {$serial->serial} is already active in inventory.", 'duplicate_active_serial');
            }
            $holdingId = DB::table('stock_serial_holdings')->insertGetId([
                'item_variant_id' => $serial->item_variant_id, 'location_id' => $receipt->destination_location_id,
                'receipt_serial_id' => $serial->id, 'serial' => $serial->serial,
                'normalized_serial' => $serial->normalized_serial, 'condition' => $condition,
                'active_lookup_key' => $activeKey, 'active' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('stock_serial_events')->insert([
                'stock_serial_holding_id' => $holdingId, 'event' => 'received',
                'source_type' => 'stock_movement', 'source_id' => $movementId,
                'actor_id' => $actor->id, 'to_condition' => $condition, 'created_at' => now(),
            ]);
        }
    }

    private function refreshOrderStatus(int $orderId): void
    {
        $order = DB::table('purchase_orders')->where('id', $orderId)->lockForUpdate()->first();
        if ($order === null || in_array($order->status, ['closed', 'cancelled'], true)) {
            return;
        }
        $lines = DB::table('purchase_order_lines')->where('purchase_order_id', $orderId)->lockForUpdate()->get();
        $receivedAny = false;
        $complete = true;
        foreach ($lines as $line) {
            $ordered = ExactMath::parseQuantity((string) $line->ordered_quantity);
            $received = ExactMath::parseQuantity((string) $line->received_quantity);
            $cancelled = ExactMath::parseQuantity((string) $line->cancelled_quantity);
            $receivedAny = $receivedAny || $received > 0;
            $complete = $complete && $received + $cancelled >= $ordered;
        }
        DB::table('purchase_orders')->where('id', $orderId)->update([
            'status' => $complete ? 'received' : ($receivedAny ? 'partially_received' : 'issued'),
            'updated_at' => now(),
        ]);
    }
}
