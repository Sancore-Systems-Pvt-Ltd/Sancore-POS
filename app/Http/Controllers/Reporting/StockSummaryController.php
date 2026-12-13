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
        $variants = DB::table('item_variants')->when(isset($filters['item_variant_id']),
            fn ($query) => $query->where('id', $filters['item_variant_id']))->pluck('id');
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
        $rows = [];
        foreach ($locations as $location) {
            foreach ($variants as $variant) {
                $sellable = $ledger->balance((int) $location, (int) $variant, 'sellable');
                $quarantined = $ledger->balance((int) $location, (int) $variant, 'quarantined');
                $damaged = $ledger->balance((int) $location, (int) $variant, 'damaged');
                $reserved = $ledger->reserved((int) $location, (int) $variant);
                $incoming = (int) ($incomingByKey[$location.':'.$variant] ?? 0);
                if ($sellable !== 0 || $quarantined !== 0 || $damaged !== 0 || $reserved !== 0 || $incoming !== 0) {
                    $rows[] = [
                        'location_id' => (int) $location,
                        'item_variant_id' => (int) $variant,
                        'sellable_scaled' => $sellable,
                        'quarantined_scaled' => $quarantined,
                        'damaged_scaled' => $damaged,
                        'reserved_scaled' => $reserved,
                        'available_scaled' => max(0, $sellable - $reserved),
                        'incoming_scaled' => $incoming,
                        'document_url' => route('inventory.items.show', $variant),
                    ];
                }
            }
        }

        return response()->json([
            'basis' => 'inventory ledger, active reservations, and open purchase orders',
            'generated_at' => now()->toIso8601String(),
            'rows' => $rows,
        ]);
    }
}
