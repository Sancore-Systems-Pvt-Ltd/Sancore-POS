<?php

namespace App\Http\Controllers\Reporting;

use App\Domain\Identity\Services\AuthorizationService;
use App\Domain\Pricing\Services\ExactMath;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class AnalysisReportController extends Controller
{
    public function __invoke(Request $request, string $type, AuthorizationService $authorization): JsonResponse
    {
        abort_unless(in_array($type, ['sales', 'purchases'], true), 404);
        if ($type === 'purchases') {
            abort_unless($authorization->allows($request->user(), 'costs.view'), 403);
        }
        $filters = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'location_id' => ['sometimes', 'integer', 'exists:locations,id'],
            'item_variant_id' => ['sometimes', 'integer', 'exists:item_variants,id'],
            'party_id' => ['sometimes', 'integer', 'min:1'],
            'register_id' => ['sometimes', 'integer', 'exists:registers,id'],
            'operator_id' => ['sometimes', 'integer', 'exists:users,id'],
        ]);
        $locations = ReportRegistry::authorizedLocationIds(
            $request->user(),
            $authorization,
            isset($filters['location_id']) ? (int) $filters['location_id'] : null,
        );
        $rows = $type === 'sales'
            ? DB::table('sales_invoice_lines as line')
                ->join('sales_invoices as document', 'document.id', '=', 'line.sales_invoice_id')
                ->join('item_variants as variant', 'variant.id', '=', 'line.item_variant_id')
                ->join('items as item', 'item.id', '=', 'variant.item_id')
                ->where('document.status', 'posted')->whereIn('document.location_id', $locations)
                ->whereBetween('document.invoice_date', [$filters['from'], $filters['to']])
                ->when(isset($filters['item_variant_id']), fn ($query) => $query->where('line.item_variant_id', $filters['item_variant_id']))
                ->when(isset($filters['party_id']), fn ($query) => $query->where('document.customer_id', $filters['party_id']))
                ->when(isset($filters['register_id']), fn ($query) => $query->where('document.register_id', $filters['register_id']))
                ->when(isset($filters['operator_id']), fn ($query) => $query->where('document.posted_by', $filters['operator_id']))
                ->get(['line.id', 'line.item_variant_id', 'line.sku', 'item.category_id', 'line.quantity', 'line.total_minor', 'line.tax_minor',
                    'document.id as document_id', 'document.number as document_number', 'document.location_id',
                    'document.customer_id as party_id', 'document.posted_by as operator_id', 'document.register_id'])
            : DB::table('goods_receipt_lines as line')
                ->join('goods_receipts as document', 'document.id', '=', 'line.goods_receipt_id')
                ->join('item_variants as variant', 'variant.id', '=', 'line.item_variant_id')
                ->join('items as item', 'item.id', '=', 'variant.item_id')
                ->where('document.status', 'posted')->whereIn('document.destination_location_id', $locations)
                ->whereBetween('document.receipt_date', [$filters['from'], $filters['to']])
                ->when(isset($filters['item_variant_id']), fn ($query) => $query->where('line.item_variant_id', $filters['item_variant_id']))
                ->when(isset($filters['party_id']), fn ($query) => $query->where('document.supplier_id', $filters['party_id']))
                ->when(isset($filters['operator_id']), fn ($query) => $query->where('document.posted_by', $filters['operator_id']))
                ->get(['line.id', 'line.item_variant_id', 'variant.sku', 'item.category_id', 'line.sellable_quantity',
                    'line.quarantined_quantity', 'line.damaged_quantity', 'line.unit_cost_minor',
                    'document.id as document_id', 'document.number as document_number',
                    'document.destination_location_id as location_id', 'document.supplier_id as party_id',
                    'document.posted_by as operator_id']);
        // Return credits for every line in grouped queries rather than one query per line (NFR-03).
        $returnedByLine = [];
        if ($type === 'sales') {
            foreach ($rows->pluck('id')->chunk(1000) as $chunk) {
                DB::table('customer_return_lines as returned')
                    ->join('customer_returns as request', 'request.id', '=', 'returned.customer_return_id')
                    ->whereIn('returned.sales_invoice_line_id', $chunk->all())
                    ->whereDate('returned.received_at', '<=', $filters['to'])
                    ->where('request.status', 'closed')->groupBy('returned.sales_invoice_line_id')
                    ->selectRaw('returned.sales_invoice_line_id as line_id, SUM(returned.credited_minor) as total')->get()
                    ->each(function ($sum) use (&$returnedByLine): void {
                        $returnedByLine[(int) $sum->line_id] = (int) $sum->total;
                    });
            }
        }
        $result = $rows->map(function ($row) use ($type, $returnedByLine): array {
            $quantity = $type === 'sales' ? ExactMath::parseQuantity((string) $row->quantity)
                : ExactMath::parseQuantity((string) $row->sellable_quantity)
                    + ExactMath::parseQuantity((string) $row->quarantined_quantity)
                    + ExactMath::parseQuantity((string) $row->damaged_quantity);
            $returned = $returnedByLine[(int) $row->id] ?? 0;
            $salesExTax = $type === 'sales' ? (int) $row->total_minor - (int) $row->tax_minor : 0;
            $creditExTax = $type === 'sales' && (int) $row->total_minor > 0
                ? ExactMath::multiplyDivideHalfUp($returned, $salesExTax, (int) $row->total_minor) : 0;

            return [
                'document_id' => (int) $row->document_id,
                'document_number' => $row->document_number,
                'location_id' => (int) $row->location_id,
                'item_variant_id' => (int) $row->item_variant_id,
                'category_id' => (int) $row->category_id,
                'sku' => $row->sku,
                'party_id' => $row->party_id === null ? null : (int) $row->party_id,
                'operator_id' => (int) $row->operator_id,
                'register_id' => $row->register_id ?? null,
                'quantity_scaled' => $quantity,
                'return_credit_minor' => $returned,
                'amount_minor' => $type === 'sales' ? $salesExTax - $creditExTax
                    : ExactMath::multiplyDivideHalfUp($quantity, (int) $row->unit_cost_minor, ExactMath::QUANTITY_SCALE),
                'document_url' => $type === 'sales'
                    ? route('sales.invoices.show', $row->document_id)
                    : route('purchasing.index'),
            ];
        });

        return response()->json([
            'basis' => $type === 'sales'
                ? 'invoice lines excluding tax less line return credits'
                : 'posted receipt quantities and acquisition cost (distinct from supplier bill totals)',
            'from' => $filters['from'],
            'to' => $filters['to'],
            'generated_at' => now()->toIso8601String(),
            'rows' => $result,
            'total_minor' => $result->sum('amount_minor'),
        ]);
    }
}
