<?php

namespace App\Http\Controllers\Reporting;

use App\Domain\Identity\Services\AuthorizationService;
use App\Domain\Pricing\Services\ExactMath;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class GrossProfitController extends Controller
{
    public function __invoke(Request $request, AuthorizationService $authorization): JsonResponse
    {
        abort_unless($authorization->allows($request->user(), 'margins.view'), 403);
        $filters = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'location_id' => ['sometimes', 'integer', 'exists:locations,id'],
            'item_variant_id' => ['sometimes', 'integer', 'exists:item_variants,id'],
            'party_id' => ['sometimes', 'integer', 'exists:customers,id'],
            'register_id' => ['sometimes', 'integer', 'exists:registers,id'],
            'operator_id' => ['sometimes', 'integer', 'exists:users,id'],
        ]);
        $locations = ReportRegistry::authorizedLocationIds(
            $request->user(),
            $authorization,
            isset($filters['location_id']) ? (int) $filters['location_id'] : null,
        );
        $lines = DB::table('sales_invoice_lines as line')
            ->join('sales_invoices as invoice', 'invoice.id', '=', 'line.sales_invoice_id')
            ->whereIn('invoice.location_id', $locations)->where('invoice.status', 'posted')
            ->whereBetween('invoice.invoice_date', [$filters['from'], $filters['to']])
            ->when(isset($filters['item_variant_id']), fn ($query) => $query->where('line.item_variant_id', $filters['item_variant_id']))
            ->when(isset($filters['party_id']), fn ($query) => $query->where('invoice.customer_id', $filters['party_id']))
            ->when(isset($filters['register_id']), fn ($query) => $query->where('invoice.register_id', $filters['register_id']))
            ->when(isset($filters['operator_id']), fn ($query) => $query->where('invoice.posted_by', $filters['operator_id']))
            ->get(['line.id', 'line.sales_invoice_id', 'line.item_variant_id', 'line.sku',
                'line.quantity', 'line.total_minor', 'line.tax_minor', 'invoice.location_id']);
        $rows = $lines->map(function ($line) use ($filters): array {
            $allocations = DB::table('inventory_cost_allocations as allocation')
                ->join('sales_fulfillment_lines as fulfillment_line', 'fulfillment_line.id', '=', 'allocation.sales_fulfillment_line_id')
                ->where('fulfillment_line.sales_invoice_line_id', $line->id)->get(['allocation.id', 'allocation.cost_minor',
                    'allocation.layer_type', 'allocation.layer_id']);
            $soldCost = (int) $allocations->sum('cost_minor');
            $returnedCost = (int) DB::table('return_cost_restorations as restoration')
                ->join('customer_return_lines as return_line', 'return_line.id', '=', 'restoration.customer_return_line_id')
                ->where('return_line.sales_invoice_line_id', $line->id)
                ->whereDate('restoration.created_at', '<=', $filters['to'])->sum('restoration.cost_minor');
            $returnCredit = (int) DB::table('customer_return_lines as return_line')
                ->where('return_line.sales_invoice_line_id', $line->id)
                ->whereDate('return_line.received_at', '<=', $filters['to'])->sum('return_line.credited_minor');
            $revenue = (int) $line->total_minor - (int) $line->tax_minor;
            $returnRevenue = (int) $line->total_minor > 0
                ? ExactMath::multiplyDivideHalfUp($returnCredit, $revenue, (int) $line->total_minor) : 0;
            $provisional = $allocations->contains(function ($allocation): bool {
                return $allocation->layer_type === 'receipt' && (bool) DB::table('inventory_cost_layers')
                    ->where('id', $allocation->layer_id)->value('provisional');
            });

            return [
                'invoice_id' => (int) $line->sales_invoice_id,
                'item_variant_id' => (int) $line->item_variant_id,
                'sku' => $line->sku,
                'location_id' => (int) $line->location_id,
                'quantity_scaled' => ExactMath::parseQuantity((string) $line->quantity),
                'net_revenue_minor' => $revenue - $returnRevenue,
                'sold_cost_minor' => $soldCost - $returnedCost,
                'gross_profit_minor' => $revenue - $returnRevenue - $soldCost + $returnedCost,
                'unfulfilled' => $allocations->isEmpty(),
                'provisional_cost' => $provisional,
                'document_url' => route('sales.invoices.show', $line->sales_invoice_id),
            ];
        });

        return response()->json([
            'basis' => 'invoice lines and FIFO sold cost, with returns',
            'from' => $filters['from'],
            'to' => $filters['to'],
            'generated_at' => now()->toIso8601String(),
            'provisional' => $rows->contains('provisional_cost', true),
            'unfulfilled_count' => $rows->where('unfulfilled', true)->count(),
            'revaluation_required' => DB::table('reporting_periods')->where('revaluation_required', true)->exists(),
            'rows' => $rows,
            'gross_profit_minor' => $rows->sum('gross_profit_minor'),
        ]);
    }
}
