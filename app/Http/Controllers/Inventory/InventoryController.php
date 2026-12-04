<?php

namespace App\Http\Controllers\Inventory;

use App\Domain\Inventory\Actions\StockCountService;
use App\Domain\Inventory\Services\InventoryLedger;
use App\Domain\Pricing\Services\ExactMath;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class InventoryController extends Controller
{
    public function index(InventoryLedger $inventory): View
    {
        $location = DB::table('locations')->where('active', true)->orderBy('id')->first();
        $balances = collect();
        if ($location !== null) {
            $balances = DB::table('item_variants as variant')->join('items as item', 'item.id', '=', 'variant.item_id')
                ->where('variant.active', true)->orderBy('variant.sku')->get(['variant.id', 'variant.sku', 'item.name'])
                ->map(fn ($row) => (object) ((array) $row + [
                    'on_hand' => ExactMath::formatQuantity($inventory->balance($location->id, $row->id)),
                    'reserved' => ExactMath::formatQuantity($inventory->reserved($location->id, $row->id)),
                    'available' => ExactMath::formatQuantity($inventory->available($location->id, $row->id)),
                ]));
        }

        return view('inventory.index', compact('location', 'balances'));
    }

    public function createCount(Request $request, StockCountService $counts): JsonResponse
    {
        $data = $request->validate(['location_id' => ['required', 'integer', 'exists:locations,id'], 'item_variant_ids' => ['sometimes', 'array'], 'item_variant_ids.*' => ['integer', 'distinct']]);

        return response()->json(['data' => ['stock_count_id' => $counts->create($request->user(), $data['location_id'], $data['item_variant_ids'] ?? [])]], 201);
    }

    public function enterCount(Request $request, int $count, StockCountService $counts): JsonResponse
    {
        $data = $request->validate(['lines' => ['required', 'array'], 'lines.*.stock_count_line_id' => ['required', 'integer', 'exists:stock_count_lines,id'], 'lines.*.counted_quantity' => ['required', 'decimal:0,6'], 'lines.*.reason' => ['nullable', 'string', 'max:1000']]);
        $counts->enterCounts($request->user(), $count, $data['lines']);

        return response()->json(['message' => 'Count quantities saved.']);
    }

    public function approveCount(Request $request, int $count, StockCountService $counts): JsonResponse
    {
        $counts->approve($request->user(), $count);

        return response()->json(['message' => 'Stock count approved.']);
    }

    public function postCount(Request $request, int $count, StockCountService $counts): JsonResponse
    {
        $data = $request->validate(['unit_costs' => ['sometimes', 'array'], 'unit_costs.*' => ['integer', 'min:0']]);
        $counts->post($request->user(), $count, $data['unit_costs'] ?? []);

        return response()->json(['message' => 'Stock count adjustments posted.']);
    }

    public function moveCondition(Request $request, InventoryLedger $inventory): JsonResponse
    {
        $data = $request->validate([
            'location_id' => ['required', 'integer', 'exists:locations,id'], 'item_variant_id' => ['required', 'integer', 'exists:item_variants,id'],
            'quantity' => ['required', 'decimal:0,6'], 'from' => ['required', 'in:sellable,quarantined,damaged'],
            'to' => ['required', 'different:from', 'in:sellable,quarantined,damaged'], 'reason' => ['required', 'string', 'max:1000'],
        ]);
        $inventory->moveCondition($request->user(), $data['location_id'], $data['item_variant_id'], ExactMath::parseQuantity($data['quantity']), $data['from'], $data['to'], $data['reason'], random_int(1, PHP_INT_MAX));

        return response()->json(['message' => 'Stock condition moved.']);
    }
}
