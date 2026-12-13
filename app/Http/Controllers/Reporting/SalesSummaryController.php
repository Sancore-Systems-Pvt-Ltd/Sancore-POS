<?php

namespace App\Http\Controllers\Reporting;

use App\Domain\Identity\Services\AuthorizationService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class SalesSummaryController extends Controller
{
    public function __invoke(Request $request, AuthorizationService $authorization): JsonResponse
    {
        $filters = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'location_id' => ['sometimes', 'integer', 'exists:locations,id'],
            'party_id' => ['sometimes', 'integer', 'exists:customers,id'],
            'register_id' => ['sometimes', 'integer', 'exists:registers,id'],
            'operator_id' => ['sometimes', 'integer', 'exists:users,id'],
        ]);
        $locations = ReportRegistry::authorizedLocationIds(
            $request->user(),
            $authorization,
            isset($filters['location_id']) ? (int) $filters['location_id'] : null,
        );
        $invoices = DB::table('sales_invoices')->whereIn('location_id', $locations)
            ->whereBetween('invoice_date', [$filters['from'], $filters['to']])
            ->where('status', 'posted')
            ->when(isset($filters['party_id']), fn ($query) => $query->where('customer_id', $filters['party_id']))
            ->when(isset($filters['register_id']), fn ($query) => $query->where('register_id', $filters['register_id']))
            ->when(isset($filters['operator_id']), fn ($query) => $query->where('posted_by', $filters['operator_id']));
        $credits = DB::table('credit_notes as credit')
            ->join('sales_invoices as invoice', 'invoice.id', '=', 'credit.sales_invoice_id')
            ->whereIn('invoice.location_id', $locations)->where('credit.status', 'posted')
            ->whereDate('credit.posted_at', '>=', $filters['from'])
            ->whereDate('credit.posted_at', '<=', $filters['to'])
            ->when(isset($filters['party_id']), fn ($query) => $query->where('invoice.customer_id', $filters['party_id']))
            ->when(isset($filters['register_id']), fn ($query) => $query->where('invoice.register_id', $filters['register_id']))
            ->when(isset($filters['operator_id']), fn ($query) => $query->where('invoice.posted_by', $filters['operator_id']));
        $gross = (int) (clone $invoices)->sum('total_minor');
        $creditTotal = (int) $credits->sum('amount_minor');
        $charges = DB::table('sales_invoice_lines as line')
            ->join('sales_invoices as invoice', 'invoice.id', '=', 'line.sales_invoice_id')
            ->whereIn('invoice.location_id', $locations)
            ->where('invoice.status', 'posted')
            ->whereBetween('invoice.invoice_date', [$filters['from'], $filters['to']])
            ->when(isset($filters['party_id']), fn ($query) => $query->where('invoice.customer_id', $filters['party_id']))
            ->when(isset($filters['register_id']), fn ($query) => $query->where('invoice.register_id', $filters['register_id']))
            ->when(isset($filters['operator_id']), fn ($query) => $query->where('invoice.posted_by', $filters['operator_id']))
            ->pluck('line.pricing_snapshot')->sum(function ($snapshot): int {
                $data = json_decode((string) $snapshot, true);

                return (int) ($data['charge_minor'] ?? 0);
            });

        return response()->json([
            'basis' => 'posted invoices and credits', 'from' => $filters['from'], 'to' => $filters['to'],
            'location_ids' => $locations, 'generated_at' => now()->toIso8601String(),
            'invoice_count' => (clone $invoices)->count(), 'sales_minor' => $gross,
            'credit_minor' => $creditTotal, 'net_sales_minor' => $gross - $creditTotal,
            'tax_minor' => (int) (clone $invoices)->sum('tax_minor'),
            'discount_minor' => (int) (clone $invoices)->sum('discount_minor'),
            'charge_minor' => (int) $charges,
            'rounding_minor' => (int) (clone $invoices)->sum('rounding_minor'),
        ]);
    }
}
