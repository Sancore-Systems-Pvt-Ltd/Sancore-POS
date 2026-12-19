<?php

namespace App\Domain\Costing\Services;

use App\Domain\Pricing\Services\ExactMath;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read-only FIFO valuation built from the cost-layer event history, so stock can be valued
 * as of any date and a period can be reconciled from opening to closing.
 *
 * A layer's quantity as of a date is its received quantity, less dispatch and adjustment
 * allocations made by that date, plus return restorations made by that date, and
 * zero once a receipt reversal has happened. Layers back stock in every condition, so all
 * return restorations count. A receipt layer's unit cost as of a date
 * excludes provisional-cost adjustments that took effect after that date.
 */
final class InventoryValuation
{
    private const TABLES = [
        'opening' => 'inventory_opening_cost_layers',
        'receipt' => 'inventory_cost_layers',
        'adjustment' => 'inventory_adjustment_cost_layers',
    ];

    /**
     * Every layer effective on or before the date, with its as-of quantity, unit cost and value.
     *
     * @param  list<int>  $locationIds
     * @return Collection<int, object>
     */
    public function layers(array $locationIds, string $asOf, ?int $variantId = null): Collection
    {
        if ($locationIds === []) {
            return collect();
        }
        $layers = collect();
        foreach (self::TABLES as $type => $table) {
            $rows = DB::table($table.' as layer')
                ->join('item_variants as variant', 'variant.id', '=', 'layer.item_variant_id')
                ->join('items as item', 'item.id', '=', 'variant.item_id')
                ->join('locations as location', 'location.id', '=', 'layer.location_id')
                ->whereIn('layer.location_id', $locationIds)
                ->whereDate('layer.effective_date', '<=', $asOf)
                ->when($variantId !== null, fn ($query) => $query->where('layer.item_variant_id', $variantId))
                ->get(['layer.*', 'variant.sku', 'item.name as item_name', 'location.name as location_name']);
            foreach ($rows as $row) {
                $row->layer_type = $type;
                $layers->push($row);
            }
        }
        if ($layers->isEmpty()) {
            return $layers;
        }

        $consumed = $this->allocationQuantities('inventory_cost_allocations', $asOf);
        $adjusted = $this->allocationQuantities('inventory_adjustment_cost_allocations', $asOf);
        $restored = $this->restoredQuantities($asOf);
        $laterDifferences = $this->costDifferencesAfter($asOf);

        $layers = $layers->map(function (object $layer) use ($consumed, $adjusted, $restored, $laterDifferences, $asOf): object {
            $key = $layer->layer_type.':'.$layer->id;
            $received = ExactMath::parseQuantity((string) $layer->received_quantity);
            $reversed = $layer->layer_type === 'receipt' && $layer->reversed_at !== null
                && substr((string) $layer->reversed_at, 0, 10) <= $asOf;
            $layer->received = $received;
            $layer->issued = $consumed[$key] ?? 0;
            $layer->adjusted_out = $adjusted[$key] ?? 0;
            $layer->restored = $restored[$key] ?? 0;
            $layer->reversed = $reversed;
            $layer->quantity = $reversed ? 0 : $received - $layer->issued - $layer->adjusted_out + $layer->restored;
            $layer->unit_cost_as_of = (int) $layer->unit_cost_minor
                - ($layer->layer_type === 'receipt' ? ($laterDifferences[(int) $layer->id] ?? 0) : 0);
            $layer->value_minor = ExactMath::multiplyDivideHalfUp($layer->quantity, $layer->unit_cost_as_of, ExactMath::QUANTITY_SCALE);

            return $layer;
        })->all();
        // A plain comparison sort: Collection::sortBy with several keys is several times slower on 25,000 layers (NFR-03).
        usort($layers, fn (object $left, object $right): int => [(string) $left->effective_date, (int) $left->id]
            <=> [(string) $right->effective_date, (int) $right->id]);

        return collect($layers);
    }

    /**
     * As-of value grouped by location and item.
     *
     * @param  list<int>  $locationIds
     * @return Collection<int, object>
     */
    public function byLocationAndItem(array $locationIds, string $asOf, ?int $variantId = null): Collection
    {
        // One pass over the layers with plain arrays; grouping and sorting 25,000 layers through Collection helpers
        // took several seconds (NFR-03).
        $groups = [];
        foreach ($this->layers($locationIds, $asOf, $variantId) as $layer) {
            $key = $layer->location_id.':'.$layer->item_variant_id;
            $groups[$key] ??= (object) [
                'location_id' => (int) $layer->location_id, 'location_name' => $layer->location_name,
                'item_variant_id' => (int) $layer->item_variant_id, 'sku' => $layer->sku, 'item_name' => $layer->item_name,
                'quantity' => 0, 'value_minor' => 0, 'open_layers' => 0, 'provisional' => false,
            ];
            $group = $groups[$key];
            $group->quantity += $layer->quantity;
            $group->value_minor += $layer->value_minor;
            if ($layer->quantity > 0) {
                $group->open_layers++;
                $group->provisional = $group->provisional || ($layer->layer_type === 'receipt' && (bool) $layer->provisional);
            }
        }
        $groups = array_values($groups);
        usort($groups, fn (object $left, object $right): int => [(string) $left->location_name, (string) $left->sku]
            <=> [(string) $right->location_name, (string) $right->sku]);

        return collect($groups);
    }

    public function value(array $locationIds, string $asOf): int
    {
        return (int) $this->layers($locationIds, $asOf)->sum('value_minor');
    }

    /**
     * Ties the opening value (day before $from) through the period's postings to the closing value.
     * Each line uses the cost recorded on its own source document; the closing value is recomputed
     * independently from layer quantities, so any difference is visible rather than absorbed.
     *
     * @param  list<int>  $locationIds
     * @return array<string, int>
     */
    public function reconcile(array $locationIds, string $from, string $to): array
    {
        $dayBefore = date('Y-m-d', strtotime($from.' -1 day'));
        $opening = $this->value($locationIds, $dayBefore);
        $closing = $this->value($locationIds, $to);
        if ($locationIds === []) {
            return ['opening' => 0, 'opening_layers' => 0, 'receipts' => 0, 'receipt_reversals' => 0, 'issues' => 0,
                'adjustments_in' => 0, 'adjustments_out' => 0, 'returns' => 0, 'cost_adjustments' => 0,
                'expected_closing' => 0, 'closing' => 0, 'difference' => 0];
        }
        $inPeriod = fn ($query, string $column) => $query->whereDate($column, '>=', $from)->whereDate($column, '<=', $to);

        $openingLayers = $inPeriod(DB::table('inventory_opening_cost_layers')->whereIn('location_id', $locationIds), 'effective_date')->get()
            ->sum(fn ($row): int => ExactMath::multiplyDivideHalfUp(ExactMath::parseQuantity((string) $row->received_quantity), (int) $row->unit_cost_minor, ExactMath::QUANTITY_SCALE));

        $allDifferences = DB::table('valuation_adjustments')->groupBy('inventory_cost_layer_id')
            ->selectRaw('inventory_cost_layer_id, SUM(unit_cost_difference_minor) as difference')->pluck('difference', 'inventory_cost_layer_id');
        $receiptLayers = DB::table('inventory_cost_layers')->whereIn('location_id', $locationIds)->get();
        $receipts = 0;
        $reversals = 0;
        foreach ($receiptLayers as $layer) {
            $received = ExactMath::parseQuantity((string) $layer->received_quantity);
            $original = (int) $layer->unit_cost_minor - (int) ($allDifferences[$layer->id] ?? 0);
            $effective = (string) $layer->effective_date;
            if ($effective >= $from && $effective <= $to) {
                $receipts += ExactMath::multiplyDivideHalfUp($received, $original, ExactMath::QUANTITY_SCALE);
            }
            $reversedOn = $layer->reversed_at === null ? null : substr((string) $layer->reversed_at, 0, 10);
            if ($reversedOn !== null && $reversedOn >= $from && $reversedOn <= $to && $effective <= $to) {
                $costThen = (int) $layer->unit_cost_minor - (int) ($this->costDifferencesAfter($reversedOn)[(int) $layer->id] ?? 0);
                $reversals += ExactMath::multiplyDivideHalfUp($received, $costThen, ExactMath::QUANTITY_SCALE);
            }
        }

        $issues = (int) $inPeriod(DB::table('inventory_cost_allocations as allocation')
            ->join('sales_fulfillment_lines as line', 'line.id', '=', 'allocation.sales_fulfillment_line_id')
            ->join('sales_fulfillments as fulfillment', 'fulfillment.id', '=', 'line.sales_fulfillment_id')
            ->whereIn('fulfillment.location_id', $locationIds), 'allocation.created_at')->sum('allocation.cost_minor');

        $adjustmentsIn = $inPeriod(DB::table('inventory_adjustment_cost_layers')->whereIn('location_id', $locationIds), 'effective_date')->get()
            ->sum(fn ($row): int => ExactMath::multiplyDivideHalfUp(ExactMath::parseQuantity((string) $row->received_quantity), (int) $row->unit_cost_minor, ExactMath::QUANTITY_SCALE));
        $adjustmentsOut = (int) $inPeriod(DB::table('inventory_adjustment_cost_allocations as allocation')
            ->join('stock_adjustments as adjustment', 'adjustment.id', '=', 'allocation.stock_adjustment_id')
            ->whereIn('adjustment.location_id', $locationIds), 'allocation.created_at')->sum('allocation.cost_minor');

        $restorationRows = $inPeriod(DB::table('return_cost_restorations as restoration')
            ->join('inventory_cost_allocations as allocation', 'allocation.id', '=', 'restoration.inventory_cost_allocation_id')
            ->join('sales_fulfillment_lines as line', 'line.id', '=', 'allocation.sales_fulfillment_line_id')
            ->join('sales_fulfillments as fulfillment', 'fulfillment.id', '=', 'line.sales_fulfillment_id')
            ->whereIn('fulfillment.location_id', $locationIds), 'restoration.created_at')
            ->get(['restoration.quantity', 'restoration.cost_minor', 'restoration.created_at', 'allocation.layer_type', 'allocation.layer_id']);
        $returns = 0;
        foreach ($restorationRows as $restoration) {
            $table = self::TABLES[$restoration->layer_type];
            $unitCost = (int) DB::table($table)->where('id', $restoration->layer_id)->value('unit_cost_minor');
            if ($restoration->layer_type === 'receipt') {
                $unitCost -= (int) (DB::table('valuation_adjustments')
                    ->where('inventory_cost_layer_id', $restoration->layer_id)
                    ->whereRaw('COALESCE(effective_date, DATE(created_at)) > ?', [substr((string) $restoration->created_at, 0, 10)])
                    ->sum('unit_cost_difference_minor'));
            }
            $returns += ExactMath::multiplyDivideHalfUp(
                ExactMath::parseQuantity((string) $restoration->quantity), $unitCost, ExactMath::QUANTITY_SCALE);
        }

        $costAdjustments = (int) DB::table('valuation_adjustments as adjustment')
            ->join('inventory_cost_layers as layer', 'layer.id', '=', 'adjustment.inventory_cost_layer_id')
            ->whereIn('layer.location_id', $locationIds)
            ->whereRaw('COALESCE(adjustment.effective_date, DATE(adjustment.created_at)) between ? and ?', [$from, $to])
            ->sum('adjustment.remaining_stock_effect_minor');

        $expected = $opening + $openingLayers + $receipts - $reversals - $issues + $adjustmentsIn - $adjustmentsOut + $returns + $costAdjustments;

        return [
            'opening' => $opening, 'opening_layers' => $openingLayers, 'receipts' => $receipts, 'receipt_reversals' => $reversals,
            'issues' => $issues, 'adjustments_in' => $adjustmentsIn, 'adjustments_out' => $adjustmentsOut,
            'returns' => $returns, 'cost_adjustments' => $costAdjustments,
            'expected_closing' => $expected, 'closing' => $closing, 'difference' => $closing - $expected,
        ];
    }

    /**
     * Provisional receipt layers with the posted supplier bill lines matched to the same receipt line.
     *
     * @param  list<int>  $locationIds
     * @return Collection<int, object>
     */
    public function provisionalReview(array $locationIds): Collection
    {
        if ($locationIds === []) {
            return collect();
        }

        return DB::table('inventory_cost_layers as layer')
            ->join('goods_receipt_lines as receipt_line', 'receipt_line.id', '=', 'layer.goods_receipt_line_id')
            ->join('goods_receipts as receipt', 'receipt.id', '=', 'receipt_line.goods_receipt_id')
            ->join('item_variants as variant', 'variant.id', '=', 'layer.item_variant_id')
            ->join('items as item', 'item.id', '=', 'variant.item_id')
            ->leftJoin('supplier_bill_lines as bill_line', 'bill_line.goods_receipt_line_id', '=', 'layer.goods_receipt_line_id')
            ->leftJoin('supplier_bills as bill', function ($join): void {
                $join->on('bill.id', '=', 'bill_line.supplier_bill_id')->where('bill.status', 'posted');
            })
            ->whereIn('layer.location_id', $locationIds)->where('layer.provisional', true)->whereNull('layer.reversed_at')
            ->orderBy('layer.effective_date')->orderBy('layer.id')
            ->get([
                'layer.id', 'layer.location_id', 'layer.effective_date', 'layer.received_quantity', 'layer.remaining_quantity',
                'layer.unit_cost_minor', 'receipt.id as receipt_id', 'receipt.number as receipt_number', 'variant.sku', 'item.name as item_name',
                DB::raw('CASE WHEN bill.id IS NULL THEN NULL ELSE bill_line.id END as bill_line_id'),
                DB::raw('CASE WHEN bill.id IS NULL THEN NULL ELSE bill_line.unit_rate_minor END as bill_unit_cost_minor'),
                DB::raw('CASE WHEN bill.id IS NULL THEN NULL ELSE bill.number END as bill_number'),
            ])
            ->unique(fn (object $row): string => $row->id.':'.($row->bill_line_id ?? '-'))
            ->groupBy('id')
            ->map(function (Collection $rows): object {
                $row = $rows->firstWhere('bill_line_id', '!=', null) ?? $rows->first();
                $row->difference_minor = $row->bill_unit_cost_minor === null ? null : (int) $row->bill_unit_cost_minor - (int) $row->unit_cost_minor;
                $row->remaining_effect_minor = $row->difference_minor === null ? null : $this->signedCost(
                    ExactMath::parseQuantity((string) $row->remaining_quantity), $row->difference_minor);

                return $row;
            })->values();
    }

    /** @return array<string, int> layer key => quantity */
    private function allocationQuantities(string $table, string $asOf): array
    {
        $totals = [];
        foreach (DB::table($table)->whereDate('created_at', '<=', $asOf)->get(['layer_type', 'layer_id', 'quantity']) as $row) {
            $key = $row->layer_type.':'.$row->layer_id;
            $totals[$key] = ($totals[$key] ?? 0) + ExactMath::parseQuantity((string) $row->quantity);
        }

        return $totals;
    }

    /** @return array<string, int> layer key => quantity */
    private function restoredQuantities(string $asOf): array
    {
        $totals = [];
        $rows = DB::table('return_cost_restorations as restoration')
            ->join('inventory_cost_allocations as allocation', 'allocation.id', '=', 'restoration.inventory_cost_allocation_id')
            ->whereDate('restoration.created_at', '<=', $asOf)
            ->get(['allocation.layer_type', 'allocation.layer_id', 'restoration.quantity']);
        foreach ($rows as $row) {
            $key = $row->layer_type.':'.$row->layer_id;
            $totals[$key] = ($totals[$key] ?? 0) + ExactMath::parseQuantity((string) $row->quantity);
        }

        return $totals;
    }

    /** @return array<int, int> receipt layer id => unit cost difference applied after the date */
    private function costDifferencesAfter(string $asOf): array
    {
        return DB::table('valuation_adjustments')
            ->whereRaw('COALESCE(effective_date, DATE(created_at)) > ?', [$asOf])
            ->groupBy('inventory_cost_layer_id')
            ->selectRaw('inventory_cost_layer_id, SUM(unit_cost_difference_minor) as difference')
            ->pluck('difference', 'inventory_cost_layer_id')->map(fn ($value): int => (int) $value)->all();
    }

    private function signedCost(int $quantity, int $unitDifference): int
    {
        $absolute = ExactMath::multiplyDivideHalfUp($quantity, abs($unitDifference), ExactMath::QUANTITY_SCALE);

        return $unitDifference < 0 ? -$absolute : $absolute;
    }
}
