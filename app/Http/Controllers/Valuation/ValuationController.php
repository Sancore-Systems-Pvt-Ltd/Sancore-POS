<?php

namespace App\Http\Controllers\Valuation;

use App\Domain\Costing\Actions\ReportingPeriodService;
use App\Domain\Costing\Services\FifoCosting;
use App\Domain\Costing\Services\InventoryValuation;
use App\Domain\Identity\Enums\PermissionCode;
use App\Domain\Identity\Services\AuthorizationService;
use App\Domain\Pricing\Services\ExactMath;
use App\Http\Controllers\Concerns\HandlesOperations;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class ValuationController extends Controller
{
    use HandlesOperations;

    private const LAYER_TABLES = [
        'opening' => 'inventory_opening_cost_layers',
        'receipt' => 'inventory_cost_layers',
        'adjustment' => 'inventory_adjustment_cost_layers',
    ];

    public function index(Request $request, InventoryValuation $valuation, AuthorizationService $authorization): View
    {
        $locations = $this->locations($request, $authorization);
        $location = $locations->firstWhere('id', $request->integer('location_id'));
        $asOf = $this->date($request, 'as_of', now()->toDateString());
        $scope = $location !== null ? [(int) $location->id] : $locations->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $rows = $valuation->byLocationAndItem($scope, $asOf);
        $totals = $rows->groupBy('location_id')->map(fn (Collection $group): object => (object) [
            'location_name' => $group->first()->location_name, 'value_minor' => $group->sum('value_minor'),
        ]);

        return view('valuation.index', compact('locations', 'location', 'asOf', 'rows', 'totals'));
    }

    public function item(Request $request, int $variant, InventoryValuation $valuation, AuthorizationService $authorization): View
    {
        $locationId = $request->integer('location_id');
        abort_unless($locationId > 0 && $authorization->allows($request->user(), PermissionCode::ValuationView, $locationId), 403);
        $asOf = $this->date($request, 'as_of', now()->toDateString());
        $item = DB::table('item_variants as variant')->join('items as item', 'item.id', '=', 'variant.item_id')
            ->where('variant.id', $variant)->first(['variant.id', 'variant.sku', 'item.name']);
        abort_if($item === null, 404);
        $location = DB::table('locations')->where('id', $locationId)->first();
        $layers = $valuation->layers([$locationId], $asOf, $variant);

        return view('valuation.item', compact('item', 'location', 'asOf', 'layers'));
    }

    public function layer(Request $request, string $type, int $layer, AuthorizationService $authorization): View
    {
        abort_unless(isset(self::LAYER_TABLES[$type]), 404);
        $record = DB::table(self::LAYER_TABLES[$type].' as layer')
            ->join('item_variants as variant', 'variant.id', '=', 'layer.item_variant_id')
            ->join('items as item', 'item.id', '=', 'variant.item_id')
            ->join('locations as location', 'location.id', '=', 'layer.location_id')
            ->where('layer.id', $layer)->first(['layer.*', 'variant.sku', 'item.name as item_name', 'location.name as location_name']);
        abort_if($record === null, 404);
        abort_unless($authorization->allows($request->user(), PermissionCode::ValuationView, (int) $record->location_id), 403);
        $record->layer_type = $type;

        $source = match ($type) {
            'receipt' => DB::table('goods_receipt_lines as line')->join('goods_receipts as receipt', 'receipt.id', '=', 'line.goods_receipt_id')
                ->where('line.id', $record->goods_receipt_line_id)->first(['receipt.id', 'receipt.number', 'receipt.receipt_date as date']),
            'adjustment' => DB::table('stock_adjustments')->where('id', $record->stock_adjustment_id)->first(['id', 'number', 'reason', 'posted_at as date']),
            default => DB::table('opening_stock')->where('id', $record->opening_stock_id)->first(['id', 'inventory_start_date as date']),
        };
        $dispatches = DB::table('inventory_cost_allocations as allocation')
            ->join('sales_fulfillment_lines as line', 'line.id', '=', 'allocation.sales_fulfillment_line_id')
            ->join('sales_fulfillments as fulfillment', 'fulfillment.id', '=', 'line.sales_fulfillment_id')
            ->leftJoin('sales_invoices as invoice', 'invoice.id', '=', 'fulfillment.sales_invoice_id')
            ->where('allocation.layer_type', $type)->where('allocation.layer_id', $layer)->orderBy('allocation.id')
            ->get(['allocation.id', 'allocation.quantity', 'allocation.unit_cost_minor', 'allocation.cost_minor', 'allocation.created_at',
                'fulfillment.number as fulfillment_number', 'fulfillment.sales_order_id', 'invoice.number as invoice_number']);
        $returns = DB::table('return_cost_restorations as restoration')
            ->join('inventory_cost_allocations as allocation', 'allocation.id', '=', 'restoration.inventory_cost_allocation_id')
            ->join('customer_return_lines as return_line', 'return_line.id', '=', 'restoration.customer_return_line_id')
            ->join('customer_returns as customer_return', 'customer_return.id', '=', 'return_line.customer_return_id')
            ->where('allocation.layer_type', $type)->where('allocation.layer_id', $layer)->orderBy('restoration.id')
            ->get(['restoration.quantity', 'restoration.cost_minor', 'restoration.condition', 'restoration.created_at',
                'customer_return.id as return_id', 'customer_return.number as return_number']);
        $adjustments = DB::table('inventory_adjustment_cost_allocations as allocation')
            ->join('stock_adjustments as adjustment', 'adjustment.id', '=', 'allocation.stock_adjustment_id')
            ->where('allocation.layer_type', $type)->where('allocation.layer_id', $layer)->orderBy('allocation.id')
            ->get(['allocation.quantity', 'allocation.cost_minor', 'allocation.created_at', 'adjustment.number', 'adjustment.reason']);
        $costChanges = $type !== 'receipt' ? collect() : DB::table('valuation_adjustments as adjustment')
            ->join('users as approver', 'approver.id', '=', 'adjustment.approved_by')
            ->leftJoin('supplier_bill_lines as bill_line', 'bill_line.id', '=', 'adjustment.supplier_bill_line_id')
            ->leftJoin('supplier_bills as bill', 'bill.id', '=', 'bill_line.supplier_bill_id')
            ->where('adjustment.inventory_cost_layer_id', $layer)->orderBy('adjustment.id')
            ->get(['adjustment.*', 'approver.name as approver_name', 'bill.number as bill_number']);
        $consumed = ExactMath::parseQuantity((string) $record->received_quantity) - ExactMath::parseQuantity((string) $record->remaining_quantity);

        return view('valuation.layer', compact('record', 'source', 'dispatches', 'returns', 'adjustments', 'costChanges', 'consumed'));
    }

    public function reconciliation(Request $request, InventoryValuation $valuation, AuthorizationService $authorization): View
    {
        $locations = $this->locations($request, $authorization);
        $location = $locations->firstWhere('id', $request->integer('location_id'));
        $from = $this->date($request, 'from', now()->startOfMonth()->toDateString());
        $to = $this->date($request, 'to', now()->toDateString());
        $scope = $location !== null ? [(int) $location->id] : $locations->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $result = $from <= $to ? $valuation->reconcile($scope, $from, $to) : null;

        return view('valuation.reconciliation', compact('locations', 'location', 'from', 'to', 'result'));
    }

    public function provisional(Request $request, InventoryValuation $valuation, AuthorizationService $authorization): View
    {
        $locations = $this->locations($request, $authorization);
        $rows = $valuation->provisionalReview($locations->pluck('id')->map(fn ($id): int => (int) $id)->all());

        return view('valuation.provisional', compact('rows'));
    }

    public function adjust(Request $request, int $layer, FifoCosting $costing, AuthorizationService $authorization): JsonResponse|RedirectResponse
    {
        $this->mergeMinorAmounts($request, ['final_unit_cost' => 'final_unit_cost_minor']);
        $data = $request->validate([
            'final_unit_cost_minor' => ['required', 'integer', 'min:0'],
            'reason' => ['required', 'string', 'max:1000'],
            'supplier_bill_line_id' => ['nullable', 'integer'],
        ]);
        $locationId = (int) DB::table('inventory_cost_layers')->where('id', $layer)->value('location_id');
        abort_unless($locationId > 0, 404);
        abort_unless($authorization->allows($request->user(), PermissionCode::ValuationAdjust, $locationId), 403);

        return $this->operate($request,
            fn (): int => $costing->adjustProvisionalCost($request->user(), $layer, (int) $data['final_unit_cost_minor'], $data['reason'],
                isset($data['supplier_bill_line_id']) ? (int) $data['supplier_bill_line_id'] : null),
            'Provisional cost finalised.', fn (int $id): array => ['valuation_adjustment_id' => $id],
            fn (): string => route('valuation.layers.show', ['type' => 'receipt', 'layer' => $layer]), 201);
    }

    public function periods(): View
    {
        $periods = DB::table('reporting_periods as period')->leftJoin('users as closer', 'closer.id', '=', 'period.closed_by')
            ->leftJoin('users as reopener', 'reopener.id', '=', 'period.reopened_by')
            ->orderByDesc('period.starts_on')->get(['period.*', 'closer.name as closed_by_name', 'reopener.name as reopened_by_name']);

        return view('valuation.periods', compact('periods'));
    }

    public function storePeriod(Request $request, ReportingPeriodService $periods): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:100'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d'],
        ]);

        return $this->operate($request, fn (): int => $periods->create($request->user(), $data), 'Reporting period created.',
            fn (int $id): array => ['reporting_period_id' => $id], route('valuation.periods.index'), 201);
    }

    public function closePeriod(Request $request, int $period, ReportingPeriodService $periods): JsonResponse|RedirectResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:2000']]);

        return $this->operate($request, fn (): array => $periods->close($request->user(), $period, $data['note']), 'Reporting period closed.',
            fn (array $reconciliation): array => ['reconciliation' => $reconciliation], route('valuation.periods.index'));
    }

    public function reopenPeriod(Request $request, int $period, ReportingPeriodService $periods): JsonResponse|RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return $this->operate($request, fn () => $periods->reopen($request->user(), $period, $data['reason']),
            'Reporting period reopened. Figures for it are provisional until it is closed again.',
            fn (): array => ['reporting_period_id' => $period, 'status' => 'open'], route('valuation.periods.index'));
    }

    private function locations(Request $request, AuthorizationService $authorization): Collection
    {
        return DB::table('locations')->where('active', true)->orderBy('name')->get()
            ->filter(fn ($location) => $authorization->allows($request->user(), PermissionCode::ValuationView, (int) $location->id))->values();
    }

    private function date(Request $request, string $field, string $default): string
    {
        $value = (string) $request->query($field, '');

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && strtotime($value) !== false ? $value : $default;
    }
}
