<?php

namespace App\Http\Controllers\Reporting;

use App\Domain\Costing\Services\InventoryValuation;
use App\Domain\Identity\Services\AuthorizationService;
use App\Domain\Pricing\Services\ExactMath;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ReorderAgingController extends Controller
{
    public function __invoke(Request $request, AuthorizationService $authorization, InventoryValuation $valuation): JsonResponse
    {
        $data = $request->validate([
            'as_of' => ['required', 'date_format:Y-m-d'],
            'location_id' => ['sometimes', 'integer', 'exists:locations,id'],
            'item_variant_id' => ['sometimes', 'integer', 'exists:item_variants,id'],
        ]);
        abort_unless($authorization->allows($request->user(), 'costs.view'), 403);
        $locations = ReportRegistry::authorizedLocationIds(
            $request->user(),
            $authorization,
            isset($data['location_id']) ? (int) $data['location_id'] : null,
        );
        $thresholds = DB::table('item_variants')->pluck('reorder_level', 'id');
        $rows = $valuation->layers(
            $locations,
            $data['as_of'],
            isset($data['item_variant_id']) ? (int) $data['item_variant_id'] : null,
        )
            ->filter(fn ($layer): bool => $layer->quantity > 0)
            ->map(function ($layer) use ($thresholds, $data): array {
                $threshold = $thresholds[$layer->item_variant_id];

                return [
                    'location_id' => (int) $layer->location_id,
                    'item_variant_id' => (int) $layer->item_variant_id,
                    'sku' => $layer->sku,
                    'layer_type' => $layer->layer_type,
                    'layer_id' => (int) $layer->id,
                    'quantity_scaled' => $layer->quantity,
                    'value_minor' => $layer->value_minor,
                    'receipt_age_days' => (int) CarbonImmutable::parse($layer->effective_date)->diffInDays($data['as_of']),
                    'reorder_level_scaled' => $threshold === null ? null : ExactMath::parseQuantity((string) $threshold),
                    'provisional' => $layer->layer_type === 'receipt' && (bool) $layer->provisional,
                    'document_url' => route('valuation.layers.show', ['type' => $layer->layer_type, 'layer' => $layer->id]),
                ];
            })->values();

        return response()->json([
            'basis' => 'age since original FIFO receipt',
            'as_of' => $data['as_of'],
            'generated_at' => now()->toIso8601String(),
            'provisional' => $rows->contains('provisional', true),
            'revaluation_required' => DB::table('reporting_periods')->where('revaluation_required', true)->exists(),
            'rows' => $rows,
        ]);
    }
}
