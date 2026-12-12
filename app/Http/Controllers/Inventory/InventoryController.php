<?php

namespace App\Http\Controllers\Inventory;

use App\Domain\Identity\Enums\PermissionCode;
use App\Domain\Identity\Services\AuthorizationService;
use App\Domain\Inventory\Actions\StockConditionService;
use App\Domain\Inventory\Actions\StockCountService;
use App\Domain\Inventory\Services\InventoryLedger;
use App\Domain\Pricing\Services\ExactMath;
use App\Http\Controllers\Concerns\HandlesOperations;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class InventoryController extends Controller
{
    use HandlesOperations;

    public function index(Request $request, InventoryLedger $inventory, AuthorizationService $authorization): View
    {
        $locations = DB::table('locations')->where('active', true)->orderBy('name')->get()
            ->filter(fn ($location) => $authorization->allows($request->user(), PermissionCode::InventoryView, (int) $location->id))->values();
        $location = $locations->firstWhere('id', $request->integer('location_id')) ?? $locations->first();
        $balances = collect();
        if ($location !== null) {
            $balances = DB::table('item_variants as variant')->join('items as item', 'item.id', '=', 'variant.item_id')
                ->where('variant.active', true)->orderBy('variant.sku')
                ->get(['variant.id', 'variant.sku', 'variant.reorder_level', 'item.name', 'variant.tracking_mode'])
                ->map(function ($row) use ($inventory, $location) {
                    $sellable = $inventory->balance((int) $location->id, (int) $row->id);
                    $reserved = $inventory->reserved((int) $location->id, (int) $row->id);
                    $available = max(0, $sellable - $reserved);
                    $incoming = DB::table('purchase_order_lines as line')->join('purchase_orders as order', 'order.id', '=', 'line.purchase_order_id')
                        ->where('order.destination_location_id', $location->id)->where('line.item_variant_id', $row->id)
                        ->whereIn('order.status', ['issued', 'partially_received'])->get(['line.ordered_quantity', 'line.received_quantity'])
                        ->sum(fn ($line): int => max(0, ExactMath::parseQuantity((string) $line->ordered_quantity) - ExactMath::parseQuantity((string) $line->received_quantity)));

                    return (object) ((array) $row + [
                        'on_hand' => $sellable,
                        'quarantined' => $inventory->balance((int) $location->id, (int) $row->id, 'quarantined'),
                        'damaged' => $inventory->balance((int) $location->id, (int) $row->id, 'damaged'),
                        'reserved' => $reserved, 'available' => $available, 'incoming' => $incoming,
                        'reorder_exception' => $available <= ExactMath::parseQuantity((string) ($row->reorder_level ?? 0)),
                    ]);
                });
        }
        $counts = $location === null ? collect() : DB::table('stock_counts')->where('location_id', $location->id)->latest('id')->limit(20)->get();

        return view('inventory.index', compact('locations', 'location', 'balances', 'counts'));
    }

    public function item(Request $request, int $variant, AuthorizationService $authorization): View
    {
        $locationId = $request->integer('location_id');
        $this->authorizeLocation($request, $locationId, PermissionCode::InventoryView, $authorization);
        $item = DB::table('item_variants as variant')->join('items as item', 'item.id', '=', 'variant.item_id')
            ->where('variant.id', $variant)->first(['variant.*', 'item.name']);
        abort_if($item === null, 404);
        $movements = DB::table('stock_movements as movement')->join('users as operator', 'operator.id', '=', 'movement.operator_id')
            ->where('movement.location_id', $locationId)->where('movement.item_variant_id', $variant)
            ->latest('movement.id')->paginate(100, ['movement.*', 'operator.name as operator_name']);
        $serials = DB::table('stock_serial_holdings')->where('location_id', $locationId)->where('item_variant_id', $variant)
            ->orderByDesc('active')->orderBy('serial')->get();

        return view('inventory.item', compact('item', 'locationId', 'movements', 'serials'));
    }

    public function movement(Request $request, int $movement, AuthorizationService $authorization): View
    {
        $record = DB::table('stock_movements as movement')->join('item_variants as variant', 'variant.id', '=', 'movement.item_variant_id')
            ->join('items as item', 'item.id', '=', 'variant.item_id')->join('users as operator', 'operator.id', '=', 'movement.operator_id')
            ->where('movement.id', $movement)->first(['movement.*', 'variant.sku', 'item.name as item_name', 'operator.name as operator_name']);
        abort_if($record === null, 404);
        $this->authorizeLocation($request, (int) $record->location_id, PermissionCode::InventoryView, $authorization);
        $source = $this->sourceDocument($record);

        return view('inventory.movement', compact('record', 'source'));
    }

    public function serial(Request $request, int $holding, AuthorizationService $authorization): View
    {
        $serial = DB::table('stock_serial_holdings as holding')->join('item_variants as variant', 'variant.id', '=', 'holding.item_variant_id')
            ->join('items as item', 'item.id', '=', 'variant.item_id')->where('holding.id', $holding)
            ->first(['holding.*', 'variant.sku', 'item.name as item_name']);
        abort_if($serial === null, 404);
        $this->authorizeLocation($request, (int) $serial->location_id, PermissionCode::InventoryView, $authorization);
        $events = DB::table('stock_serial_events as event')->join('users as actor', 'actor.id', '=', 'event.actor_id')
            ->where('event.stock_serial_holding_id', $holding)->orderBy('event.id')->get(['event.*', 'actor.name as actor_name'])
            ->map(function ($event) {
                $event->source_label = $event->source_type.' #'.$event->source_id;
                if ($event->source_type === 'stock_condition_change') {
                    $change = DB::table('stock_condition_changes')->where('id', $event->source_id)->first(['number', 'reason']);
                    if ($change !== null) {
                        $event->source_label = $change->number.' - '.$change->reason;
                    }
                }

                return $event;
            });

        return view('inventory.serial', compact('serial', 'events'));
    }

    public function count(Request $request, int $count, AuthorizationService $authorization): View
    {
        $record = DB::table('stock_counts')->where('id', $count)->first();
        abort_if($record === null, 404);
        $this->authorizeLocation($request, (int) $record->location_id, PermissionCode::InventoryView, $authorization);
        $lines = DB::table('stock_count_lines as line')->join('item_variants as variant', 'variant.id', '=', 'line.item_variant_id')
            ->join('items as item', 'item.id', '=', 'variant.item_id')->where('line.stock_count_id', $count)->orderBy('variant.sku')
            ->get(['line.*', 'variant.sku', 'variant.tracking_mode', 'item.name']);

        return view('inventory.count', ['count' => $record, 'lines' => $lines]);
    }

    public function createCount(Request $request, StockCountService $counts, AuthorizationService $authorization): JsonResponse|RedirectResponse
    {
        $data = $request->validate(['location_id' => ['required', 'integer', 'exists:locations,id'], 'item_variant_ids' => ['sometimes', 'array'], 'item_variant_ids.*' => ['integer', 'distinct']]);
        $this->authorizeLocation($request, (int) $data['location_id'], PermissionCode::InventoryCountsManage, $authorization);

        return $this->operate($request, fn () => $counts->create($request->user(), (int) $data['location_id'], $data['item_variant_ids'] ?? []),
            'Stock count snapshot created.', fn (int $id) => ['stock_count_id' => $id], fn (int $id) => route('inventory.counts.show', $id), 201);
    }

    public function enterCount(Request $request, int $count, StockCountService $counts, AuthorizationService $authorization): JsonResponse|RedirectResponse
    {
        $record = DB::table('stock_counts')->where('id', $count)->first();
        abort_if($record === null, 404);
        $this->authorizeLocation($request, (int) $record->location_id, PermissionCode::InventoryCountsManage, $authorization);
        $lines = $request->input('lines', []);
        foreach ($lines as $index => $line) {
            if (isset($line['serial_resolution_text'])) {
                $lines[$index]['serial_resolution'] = array_values(array_filter(array_map('trim', explode(',', (string) $line['serial_resolution_text'])), fn ($value) => $value !== ''));
            }
        }
        $request->merge(['lines' => $lines]);
        $data = $request->validate([
            'lines' => ['required', 'array'], 'lines.*.stock_count_line_id' => ['required', 'integer', 'distinct', 'exists:stock_count_lines,id'],
            'lines.*.counted_quantity' => ['required', 'decimal:0,6'], 'lines.*.reason' => ['nullable', 'string', 'max:1000'],
            'lines.*.serial_resolution' => ['sometimes', 'array'], 'lines.*.serial_resolution.*' => ['string', 'max:160'],
        ]);

        return $this->operate($request, fn () => $counts->enterCounts($request->user(), $count, $data['lines']), 'Count quantities saved.', redirect: route('inventory.counts.show', $count));
    }

    public function approveCount(Request $request, int $count, StockCountService $counts, AuthorizationService $authorization): JsonResponse|RedirectResponse
    {
        $record = DB::table('stock_counts')->where('id', $count)->first();
        abort_if($record === null, 404);
        $this->authorizeLocation($request, (int) $record->location_id, PermissionCode::InventoryAdjustmentsPost, $authorization);

        return $this->operate($request, fn () => $counts->approve($request->user(), $count), 'Stock count approved.', redirect: route('inventory.counts.show', $count));
    }

    public function postCount(Request $request, int $count, StockCountService $counts, AuthorizationService $authorization): JsonResponse|RedirectResponse
    {
        $record = DB::table('stock_counts')->where('id', $count)->first();
        abort_if($record === null, 404);
        $this->authorizeLocation($request, (int) $record->location_id, PermissionCode::InventoryAdjustmentsPost, $authorization);
        $data = $request->validate([
            'unit_costs' => ['sometimes', 'array'], 'unit_costs.*' => ['integer', 'min:0'],
            'posting_key' => ['nullable', 'uuid'],
        ]);

        return $this->operate($request, fn () => $counts->post($request->user(), $count, $data['unit_costs'] ?? [], $data['posting_key'] ?? null), 'Stock count posted.', redirect: route('inventory.counts.show', $count));
    }

    public function moveCondition(Request $request, StockConditionService $conditions, AuthorizationService $authorization): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'posting_key' => ['required', 'uuid'], 'location_id' => ['required', 'integer', 'exists:locations,id'],
            'item_variant_id' => ['required', 'integer', 'exists:item_variants,id'], 'quantity' => ['required', 'decimal:0,6'],
            'action' => ['required', 'in:quarantine,release,damage,write_off'],
            'from_condition' => ['required', 'in:sellable,quarantined,damaged'], 'reason' => ['required', 'string', 'max:1000'],
            'serial_holding_ids' => ['sometimes', 'array'], 'serial_holding_ids.*' => ['integer', 'distinct', 'exists:stock_serial_holdings,id'],
            'approval_id' => ['nullable', 'integer', 'exists:approvals,id'],
        ]);
        $this->authorizeLocation($request, (int) $data['location_id'], PermissionCode::InventoryConditionsMove, $authorization);

        return $this->operate($request, fn () => $conditions->post($request->user(), $data), 'Stock condition change posted.',
            fn (int $id) => ['stock_condition_change_id' => $id], back()->getTargetUrl(), 201);
    }

    private function authorizeLocation(Request $request, int $locationId, PermissionCode $permission, AuthorizationService $authorization): void
    {
        abort_unless($locationId > 0 && $authorization->allows($request->user(), $permission, $locationId), 403);
    }

    private function sourceDocument(object $movement): ?object
    {
        return match ($movement->source_type) {
            'goods_receipt' => DB::table('goods_receipts as receipt')->where('receipt.id', $movement->source_id)
                ->first(['receipt.number', 'receipt.receipt_date as date', 'receipt.status', DB::raw((int) $movement->source_line_id.' as line_id')]),
            'sales_fulfillment_line' => DB::table('sales_fulfillment_lines as line')->join('sales_fulfillments as fulfillment', 'fulfillment.id', '=', 'line.sales_fulfillment_id')
                ->where('line.id', $movement->source_id)->first(['fulfillment.number', 'fulfillment.dispatch_date as date', 'fulfillment.delivery_status as status', 'line.id as line_id']),
            'customer_return_line' => DB::table('customer_return_lines as line')->join('customer_returns as return', 'return.id', '=', 'line.customer_return_id')
                ->where('line.id', $movement->source_id)->first(['return.number', 'return.created_at as date', 'return.status', 'line.id as line_id']),
            'stock_adjustment' => DB::table('stock_adjustments')->where('id', $movement->source_id)->first(['number', 'posted_at as date', 'reason as status', 'id as line_id']),
            'stock_condition_change' => DB::table('stock_condition_changes')->where('id', $movement->source_id)->first(['number', 'posted_at as date', 'action as status', 'id as line_id']),
            default => null,
        };
    }
}
