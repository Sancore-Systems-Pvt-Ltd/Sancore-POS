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
        // Sold cost, provisional layers, returned cost and return credits are read in grouped queries per chunk of lines
        // instead of four or more queries per line, so the report stays within NFR-03 as sales history grows.
        $allocationsByLine = [];
        $returnedCostByLine = [];
        $returnCreditByLine = [];
        $provisionalLayers = [];
        foreach ($lines->pluck('id')->chunk(1000) as $chunk) {
            $ids = $chunk->all();
            $allocations = DB::table('inventory_cost_allocations as allocation')
                ->join('sales_fulfillment_lines as fulfillment_line', 'fulfillment_line.id', '=', 'allocation.sales_fulfillment_line_id')
                ->whereIn('fulfillment_line.sales_invoice_line_id', $ids)
                ->get(['fulfillment_line.sales_invoice_line_id as line_id', 'allocation.cost_minor', 'allocation.layer_type', 'allocation.layer_id']);
            foreach ($allocations as $allocation) {
                $allocationsByLine[(int) $allocation->line_id][] = $allocation;
            }
            $receiptLayers = $allocations->where('layer_type', 'receipt')->pluck('layer_id')->unique()->values()->all();
            if ($receiptLayers !== []) {
                DB::table('inventory_cost_layers')->whereIn('id', $receiptLayers)->where('provisional', true)->pluck('id')
                    ->each(function ($id) use (&$provisionalLayers): void {
                        $provisionalLayers[(int) $id] = true;
                    });
            }
            DB::table('return_cost_restorations as restoration')
                ->join('customer_return_lines as return_line', 'return_line.id', '=', 'restoration.customer_return_line_id')
                ->whereIn('return_line.sales_invoice_line_id', $ids)
                ->whereDate('restoration.created_at', '<=', $filters['to'])->groupBy('return_line.sales_invoice_line_id')
                ->selectRaw('return_line.sales_invoice_line_id as line_id, SUM(restoration.cost_minor) as total')->get()
                ->each(function ($sum) use (&$returnedCostByLine): void {
                    $returnedCostByLine[(int) $sum->line_id] = (int) $sum->total;
                });
            DB::table('customer_return_lines as return_line')->whereIn('return_line.sales_invoice_line_id', $ids)
                ->whereDate('return_line.received_at', '<=', $filters['to'])->groupBy('return_line.sales_invoice_line_id')
                ->selectRaw('return_line.sales_invoice_line_id as line_id, SUM(return_line.credited_minor) as total')->get()
                ->each(function ($sum) use (&$returnCreditByLine): void {
                    $returnCreditByLine[(int) $sum->line_id] = (int) $sum->total;
                });
        }

        $rows = $lines->map(function ($line) use ($allocationsByLine, $returnedCostByLine, $returnCreditByLine, $provisionalLayers): array {
            $allocations = collect($allocationsByLine[(int) $line->id] ?? []);
            $soldCost = (int) $allocations->sum('cost_minor');
            $returnedCost = $returnedCostByLine[(int) $line->id] ?? 0;
            $returnCredit = $returnCreditByLine[(int) $line->id] ?? 0;
            $revenue = (int) $line->total_minor - (int) $line->tax_minor;
            $returnRevenue = (int) $line->total_minor > 0
                ? ExactMath::multiplyDivideHalfUp($returnCredit, $revenue, (int) $line->total_minor) : 0;
            $provisional = $allocations->contains(fn ($allocation): bool => $allocation->layer_type === 'receipt'
                && isset($provisionalLayers[(int) $allocation->layer_id]));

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
