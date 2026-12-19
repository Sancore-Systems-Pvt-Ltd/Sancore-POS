<?php

namespace App\Http\Controllers\Reporting;

use App\Domain\Identity\Services\AuthorizationService;
use App\Domain\Pricing\Services\ExactMath;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class StockMovementReportController extends Controller
{
    public function __invoke(Request $request, AuthorizationService $authorization): JsonResponse
    {
        $filters = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'location_id' => ['required', 'integer', 'exists:locations,id'],
            'item_variant_id' => ['required', 'integer', 'exists:item_variants,id'],
            'condition' => ['sometimes', 'in:sellable,quarantined,damaged'],
        ]);
        abort_unless($authorization->allows($request->user(), 'reports.view', (int) $filters['location_id']), 403);
        $condition = $filters['condition'] ?? 'sellable';
        $movements = DB::table('stock_movements')
            ->where('location_id', $filters['location_id'])->where('item_variant_id', $filters['item_variant_id'])
            ->where('condition', $condition)->whereDate('effective_date', '<=', $filters['to'])
            ->orderBy('effective_date')->orderBy('id')->get();
        $opening = $condition === 'sellable' ? (int) DB::table('opening_stock')
            ->where('location_id', $filters['location_id'])->where('item_variant_id', $filters['item_variant_id'])
            ->whereDate('inventory_start_date', '<', $filters['from'])
            ->sum('quantity') * ExactMath::QUANTITY_SCALE : 0;
        foreach ($movements as $movement) {
            if ($movement->effective_date < $filters['from']) {
                $opening += ExactMath::parseQuantity((string) $movement->quantity);
            }
        }
        $balance = $opening;
        $rows = $movements->filter(fn ($movement): bool => $movement->effective_date >= $filters['from'])
            ->map(function ($movement) use (&$balance): array {
                $quantity = ExactMath::parseQuantity((string) $movement->quantity);
                $balance += $quantity;

                return ['movement_id' => (int) $movement->id, 'effective_date' => $movement->effective_date,
                    'source_type' => $movement->source_type, 'source_id' => (int) $movement->source_id,
                    'quantity_scaled' => $quantity, 'balance_scaled' => $balance,
                    'document_url' => route('inventory.movements.show', $movement->id)];
            })->values();

        return response()->json(['basis' => 'opening stock plus dated stock movements',
            'from' => $filters['from'], 'to' => $filters['to'], 'condition' => $condition,
            'opening_scaled' => $opening, 'closing_scaled' => $balance, 'rows' => $rows,
            'generated_at' => now()->toIso8601String()]);
    }
}
