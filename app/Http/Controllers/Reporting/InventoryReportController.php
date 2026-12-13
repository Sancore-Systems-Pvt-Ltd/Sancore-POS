<?php

namespace App\Http\Controllers\Reporting;

use App\Domain\Costing\Services\InventoryValuation;
use App\Domain\Identity\Services\AuthorizationService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class InventoryReportController extends Controller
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
        $rows = $valuation->byLocationAndItem(
            $locations,
            $data['as_of'],
            isset($data['item_variant_id']) ? (int) $data['item_variant_id'] : null,
        )->map(fn ($row): array => (array) $row + [
            'document_url' => route('valuation.items.show', ['variant' => $row->item_variant_id, 'as_of' => $data['as_of']]),
        ]);

        return response()->json([
            'basis' => 'FIFO cost layers',
            'as_of' => $data['as_of'],
            'generated_at' => now()->toIso8601String(),
            'total_minor' => $rows->sum('value_minor'),
            'provisional' => $rows->contains('provisional', true),
            'revaluation_required' => DB::table('reporting_periods')->where('revaluation_required', true)->exists(),
            'rows' => $rows,
        ]);
    }
}
