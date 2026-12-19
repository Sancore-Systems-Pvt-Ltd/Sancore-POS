<?php

namespace App\Domain\Costing\Services;

use App\Domain\Pricing\Services\ExactMath;
use App\Models\User;
use App\Shared\Exceptions\BusinessRuleException;
use App\Shared\Services\OperationsAudit;
use Illuminate\Support\Facades\DB;

final class FifoCosting
{
    public function __construct(
        private readonly OperationsAudit $audit,
        private readonly PeriodGuard $periods,
    ) {}

    public function consume(User $actor, int $fulfillmentLineId, int $locationId, int $variantId, int $quantity, string $effectiveDate): int
    {
        $this->periods->assertOpen($effectiveDate);
        $remaining = $quantity;
        $totalCost = 0;
        foreach ($this->eligibleLayers($locationId, $variantId) as $layer) {
            if ($remaining < 1) {
                break;
            }
            $available = ExactMath::parseQuantity((string) $layer->remaining_quantity);
            if ($available < 1) {
                continue;
            }
            $take = min($available, $remaining);
            $cost = ExactMath::multiplyDivideHalfUp($take, (int) $layer->unit_cost_minor, ExactMath::QUANTITY_SCALE);
            DB::table($layer->table)->where('id', $layer->id)->update([
                'remaining_quantity' => ExactMath::formatQuantity($available - $take), 'updated_at' => now(),
            ]);
            DB::table('inventory_cost_allocations')->insert([
                'layer_type' => $layer->layer_type, 'layer_id' => $layer->id,
                'sales_fulfillment_line_id' => $fulfillmentLineId,
                'quantity' => ExactMath::formatQuantity($take), 'unit_cost_minor' => $layer->unit_cost_minor,
                'cost_minor' => $cost, 'created_at' => now(),
            ]);
            $remaining -= $take;
            $totalCost += $cost;
        }
        if ($remaining > 0) {
            throw new BusinessRuleException('FIFO cost is unavailable for part of the dispatched quantity.', 'insufficient_cost_layers');
        }
        $this->audit->record($actor->id, 'VAL', 'fifo_cost_consumed', 'sales_fulfillment_line', $fulfillmentLineId, [
            'quantity' => ExactMath::formatQuantity($quantity), 'cost_minor' => $totalCost,
        ]);

        return $totalCost;
    }

    public function restoreReturn(User $actor, int $returnLineId, int $invoiceLineId, int $quantity, string $condition = 'sellable'): int
    {
        $this->periods->assertOpen(now()->toDateString());
        if (! in_array($condition, ['sellable', 'damaged', 'quarantined'], true)) {
            throw new BusinessRuleException('The returned cost condition is invalid.', 'invalid_return_cost_condition');
        }
        $allocations = DB::table('inventory_cost_allocations as allocation')
            ->join('sales_fulfillment_lines as line', 'line.id', '=', 'allocation.sales_fulfillment_line_id')
            ->where('line.sales_invoice_line_id', $invoiceLineId)
            ->orderBy('allocation.id')->lockForUpdate()
            ->get(['allocation.*']);
        $alreadyRestored = DB::table('return_cost_restorations as restoration')
            ->join('customer_return_lines as return_line', 'return_line.id', '=', 'restoration.customer_return_line_id')
            ->where('return_line.sales_invoice_line_id', $invoiceLineId)
            ->selectRaw('restoration.inventory_cost_allocation_id, SUM(restoration.quantity) as quantity')
            ->groupBy('restoration.inventory_cost_allocation_id')->pluck('quantity', 'restoration.inventory_cost_allocation_id');
        $remaining = $quantity;
        $totalCost = 0;
        foreach ($allocations as $allocation) {
            if ($remaining < 1) {
                break;
            }
            $allocated = ExactMath::parseQuantity((string) $allocation->quantity);
            $used = isset($alreadyRestored[$allocation->id])
                ? ExactMath::parseQuantity((string) $alreadyRestored[$allocation->id]) : 0;
            $take = min($remaining, max(0, $allocated - $used));
            if ($take < 1) {
                continue;
            }
            $cost = ExactMath::multiplyDivideHalfUp($take, (int) $allocation->unit_cost_minor, ExactMath::QUANTITY_SCALE);
            $table = $this->tableForType((string) $allocation->layer_type);
            $layer = DB::table($table)->where('id', $allocation->layer_id)->lockForUpdate()->first();
            if ($layer === null) {
                throw new BusinessRuleException('The original cost layer is unavailable.', 'return_cost_layer_missing');
            }
            // Layers back all physical stock at the location whatever its condition, so damaged and
            // quarantined returns are held at their original cost until sold, released or written off.
            $next = ExactMath::parseQuantity((string) $layer->remaining_quantity) + $take;
            DB::table($table)->where('id', $layer->id)->update([
                'remaining_quantity' => ExactMath::formatQuantity($next), 'updated_at' => now(),
            ]);
            DB::table('return_cost_restorations')->insert([
                'customer_return_line_id' => $returnLineId, 'inventory_cost_allocation_id' => $allocation->id,
                'quantity' => ExactMath::formatQuantity($take), 'cost_minor' => $cost,
                'condition' => $condition, 'created_at' => now(),
            ]);
            $remaining -= $take;
            $totalCost += $cost;
        }
        if ($remaining > 0) {
            throw new BusinessRuleException('The return exceeds the original dispatched cost allocation.', 'return_cost_exceeded');
        }
        $this->audit->record($actor->id, 'VAL', 'return_cost_restored', 'customer_return_line', $returnLineId, [
            'quantity' => ExactMath::formatQuantity($quantity), 'cost_minor' => $totalCost, 'condition' => $condition,
        ]);

        return $totalCost;
    }

    public function adjustProvisionalCost(User $actor, int $layerId, int $finalUnitCostMinor, string $reason, ?int $supplierBillLineId = null): int
    {
        return DB::transaction(function () use ($actor, $layerId, $finalUnitCostMinor, $reason, $supplierBillLineId): int {
            $layer = DB::table('inventory_cost_layers')->where('id', $layerId)->lockForUpdate()->first();
            if ($layer === null || $layer->reversed_at !== null || ! $layer->provisional || $finalUnitCostMinor < 0 || trim($reason) === '') {
                throw new BusinessRuleException('The provisional cost layer cannot be adjusted.', 'invalid_cost_adjustment');
            }
            // The adjustment is dated today, so today's period must be open; the receipt's own period may be closed.
            $this->periods->assertOpen(now()->toDateString());
            if ($supplierBillLineId !== null && ! DB::table('supplier_bill_lines as line')->join('supplier_bills as bill', 'bill.id', '=', 'line.supplier_bill_id')
                ->where('line.id', $supplierBillLineId)->where('line.goods_receipt_line_id', $layer->goods_receipt_line_id)
                ->where('bill.status', 'posted')->exists()) {
                throw new BusinessRuleException('Choose a posted supplier bill line matched to this receipt layer.', 'invalid_provisional_bill_line');
            }
            $difference = $finalUnitCostMinor - (int) $layer->unit_cost_minor;
            $remaining = ExactMath::parseQuantity((string) $layer->remaining_quantity);
            $received = ExactMath::parseQuantity((string) $layer->received_quantity);
            $consumed = $received - $remaining;
            $remainingEffect = $this->signedQuantityCost($remaining, $difference);
            $consumedEffect = $this->signedQuantityCost($consumed, $difference);
            $id = DB::table('valuation_adjustments')->insertGetId([
                'inventory_cost_layer_id' => $layerId, 'unit_cost_difference_minor' => $difference,
                'supplier_bill_line_id' => $supplierBillLineId,
                'remaining_stock_effect_minor' => $remainingEffect, 'consumed_cost_effect_minor' => $consumedEffect,
                'reason' => trim($reason), 'effective_date' => now()->toDateString(),
                'approved_by' => $actor->id, 'created_at' => now(),
            ]);
            DB::table('inventory_cost_layers')->where('id', $layerId)->update([
                'unit_cost_minor' => $finalUnitCostMinor, 'provisional' => false, 'updated_at' => now(),
            ]);
            $this->audit->record($actor->id, 'VAL', 'provisional_cost_adjusted', 'inventory_cost_layer', $layerId, [
                'adjustment_id' => $id, 'difference_minor' => $difference,
            ]);

            return $id;
        }, 3);
    }

    public function postStockAdjustment(User $actor, int $adjustmentId, int $locationId, int $variantId, int $signedQuantity, int $unitCostMinor, string $effectiveDate): int
    {
        $this->periods->assertOpen($effectiveDate);
        if ($signedQuantity > 0) {
            DB::table('inventory_adjustment_cost_layers')->insert([
                'stock_adjustment_id' => $adjustmentId, 'location_id' => $locationId, 'item_variant_id' => $variantId,
                'received_quantity' => ExactMath::formatQuantity($signedQuantity),
                'remaining_quantity' => ExactMath::formatQuantity($signedQuantity),
                'unit_cost_minor' => $unitCostMinor, 'effective_date' => $effectiveDate,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return ExactMath::multiplyDivideHalfUp($signedQuantity, $unitCostMinor, ExactMath::QUANTITY_SCALE);
        }
        $remaining = abs($signedQuantity);
        $totalCost = 0;
        foreach ($this->eligibleLayers($locationId, $variantId) as $layer) {
            if ($remaining < 1) {
                break;
            }
            $available = ExactMath::parseQuantity((string) $layer->remaining_quantity);
            $take = min($available, $remaining);
            if ($take < 1) {
                continue;
            }
            $cost = ExactMath::multiplyDivideHalfUp($take, (int) $layer->unit_cost_minor, ExactMath::QUANTITY_SCALE);
            DB::table($layer->table)->where('id', $layer->id)->update([
                'remaining_quantity' => ExactMath::formatQuantity($available - $take), 'updated_at' => now(),
            ]);
            DB::table('inventory_adjustment_cost_allocations')->insert([
                'stock_adjustment_id' => $adjustmentId, 'layer_type' => $layer->layer_type, 'layer_id' => $layer->id,
                'quantity' => ExactMath::formatQuantity($take), 'unit_cost_minor' => $layer->unit_cost_minor,
                'cost_minor' => $cost, 'created_at' => now(),
            ]);
            $remaining -= $take;
            $totalCost += $cost;
        }
        if ($remaining > 0) {
            throw new BusinessRuleException('FIFO cost is unavailable for this negative stock adjustment.', 'insufficient_adjustment_cost');
        }
        $this->audit->record($actor->id, 'VAL', 'stock_adjustment_cost_posted', 'stock_adjustment', $adjustmentId, ['cost_minor' => $totalCost]);

        return -$totalCost;
    }

    public function inventoryValue(int $locationId): int
    {
        $total = 0;
        foreach ($this->eligibleLayers($locationId, null) as $layer) {
            $total += ExactMath::multiplyDivideHalfUp(
                ExactMath::parseQuantity((string) $layer->remaining_quantity),
                (int) $layer->unit_cost_minor,
                ExactMath::QUANTITY_SCALE,
            );
        }

        return $total;
    }

    private function eligibleLayers(int $locationId, ?int $variantId): array
    {
        $opening = DB::table('inventory_opening_cost_layers')->where('location_id', $locationId)
            ->when($variantId !== null, fn ($query) => $query->where('item_variant_id', $variantId))
            ->where('remaining_quantity', '>', 0)->orderBy('effective_date')->orderBy('id')->lockForUpdate()->get()
            ->map(function ($row) {
                $row->table = 'inventory_opening_cost_layers';
                $row->layer_type = 'opening';

                return $row;
            });
        $receipts = DB::table('inventory_cost_layers')->where('location_id', $locationId)
            ->when($variantId !== null, fn ($query) => $query->where('item_variant_id', $variantId))
            ->whereNull('reversed_at')->where('remaining_quantity', '>', 0)
            ->orderBy('effective_date')->orderBy('id')->lockForUpdate()->get()
            ->map(function ($row) {
                $row->table = 'inventory_cost_layers';
                $row->layer_type = 'receipt';

                return $row;
            });

        $adjustments = DB::table('inventory_adjustment_cost_layers')->where('location_id', $locationId)
            ->when($variantId !== null, fn ($query) => $query->where('item_variant_id', $variantId))
            ->where('remaining_quantity', '>', 0)->orderBy('effective_date')->orderBy('id')->lockForUpdate()->get()
            ->map(function ($row) {
                $row->table = 'inventory_adjustment_cost_layers';
                $row->layer_type = 'adjustment';

                return $row;
            });

        return $opening->concat($receipts)->concat($adjustments)->sortBy([
            ['effective_date', 'asc'], ['id', 'asc'],
        ])->values()->all();
    }

    private function signedQuantityCost(int $quantity, int $unitDifference): int
    {
        $absolute = ExactMath::multiplyDivideHalfUp($quantity, abs($unitDifference), ExactMath::QUANTITY_SCALE);

        return $unitDifference < 0 ? -$absolute : $absolute;
    }

    private function tableForType(string $type): string
    {
        return match ($type) {
            'opening' => 'inventory_opening_cost_layers',
            'receipt' => 'inventory_cost_layers',
            'adjustment' => 'inventory_adjustment_cost_layers',
            default => throw new BusinessRuleException('The cost layer type is invalid.', 'invalid_cost_layer_type'),
        };
    }
}
