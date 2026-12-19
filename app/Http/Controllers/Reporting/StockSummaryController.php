<?php

namespace App\Http\Controllers\Reporting;

use App\Domain\Identity\Services\AuthorizationService;
use App\Domain\Inventory\Services\InventoryLedger;
use App\Domain\Pricing\Services\ExactMath;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class StockSummaryController extends Controller
{
    public function __invoke(Request $request, AuthorizationService $authorization, InventoryLedger $ledger): JsonResponse
    {
        $filters = $request->validate([
            'location_id' => ['sometimes', 'integer', 'exists:locations,id'],
            'item_variant_id' => ['sometimes', 'integer', 'exists:item_variants,id'],
        ]);
        $locations = ReportRegistry::authorizedLocationIds(
            $request->user(),
            $authorization,
            isset($filters['location_id']) ? (int) $filters['location_id'] : null,
        );
        $incomingByKey = DB::table('purchase_order_lines as line')
            ->join('purchase_orders as order', 'order.id', '=', 'line.purchase_order_id')
            ->whereIn('order.destination_location_id', $locations)
            ->whereIn('order.status', ['issued', 'partially_received'])
            ->when(isset($filters['item_variant_id']), fn ($query) => $query->where('line.item_variant_id', $filters['item_variant_id']))
            ->get(['order.destination_location_id', 'line.item_variant_id', 'line.ordered_quantity', 'line.received_quantity'])
            ->groupBy(fn ($line): string => $line->destination_location_id.':'.$line->item_variant_id)
            ->map(fn ($group): int => $group->sum(fn ($line): int => max(
                0,
                ExactMath::parseQuantity((string) $line->ordered_quantity) - ExactMath::parseQuantity((string) $line->received_quantity),
            )));
        $variantFilter = isset($filters['item_variant_id']) ? [(int) $filters['item_variant_id']] : null;
        $balances = $ledger->balances(array_map('intval', $locations), $variantFilter);
        $keys = array_unique([...array_keys($balances), ...array_map('strval', $incomingByKey->keys()->all())]);
        $locationOrder = array_flip(array_map('intval', $locations));
        usort($keys, function (string $left, string $right) use ($locationOrder): int {
            [$leftLocation, $leftVariant] = array_map('intval', explode(':', $left));
            [$rightLocation, $rightVariant] = array_map('intval', explode(':', $right));

            return [$locationOrder[$leftLocation] ?? PHP_INT_MAX, $leftVariant] <=> [$locationOrder[$rightLocation] ?? PHP_INT_MAX, $rightVariant];
        });
        $rows = [];
        foreach ($keys as $key) {
            [$location, $variant] = array_map('intval', explode(':', $key));
            $balance = $balances[$key] ?? ['sellable' => 0, 'quarantined' => 0, 'damaged' => 0, 'reserved' => 0];
            $incoming = (int) ($incomingByKey[$key] ?? 0);
            if ($balance['sellable'] !== 0 || $balance['quarantined'] !== 0 || $balance['damaged'] !== 0 || $balance['reserved'] !== 0 || $incoming !== 0) {
                $rows[] = [
                    'location_id' => $location,
                    'item_variant_id' => $variant,
                    'sellable_scaled' => $balance['sellable'],
                    'quarantined_scaled' => $balance['quarantined'],
                    'damaged_scaled' => $balance['damaged'],
                    'reserved_scaled' => $balance['reserved'],
                    'available_scaled' => max(0, $balance['sellable'] - $balance['reserved']),
                    'incoming_scaled' => $incoming,
                    'document_url' => route('inventory.items.show', $variant),
                ];
            }
        }

        return response()->json([
            'basis' => 'inventory ledger, active reservations, and open purchase orders',
            'generated_at' => now()->toIso8601String(),
            'rows' => $rows,
        ]);
    }
}
