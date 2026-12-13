<?php

namespace App\Http\Controllers\Reporting;

use App\Domain\Identity\Services\AuthorizationService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class OperationalRegisterController extends Controller
{
    public function __invoke(Request $request, string $type, AuthorizationService $authorization): JsonResponse
    {
        abort_unless(in_array($type, ['orders', 'returns', 'stock-movements', 'cash-sessions',
            'serials', 'stock-counts', 'purchase-orders', 'tenders', 'activity'], true), 404);
        if ($type === 'activity') {
            abort_unless($request->user()->can('identity.audit.view'), 403);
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
        $query = match ($type) {
            'orders' => DB::table('sales_orders as record')->whereIn('record.location_id', $locations)
                ->whereBetween('record.order_date', [$filters['from'], $filters['to']])
                ->when(isset($filters['party_id']), fn ($q) => $q->where('record.customer_id', $filters['party_id']))
                ->when(isset($filters['operator_id']), fn ($q) => $q->where('record.created_by', $filters['operator_id'])),
            'returns' => DB::table('customer_returns as record')
                ->join('sales_invoices as invoice', 'invoice.id', '=', 'record.sales_invoice_id')
                ->whereIn('invoice.location_id', $locations)
                ->whereDate('record.created_at', '>=', $filters['from'])
                ->whereDate('record.created_at', '<=', $filters['to'])
                ->when(isset($filters['party_id']), fn ($q) => $q->where('record.customer_id', $filters['party_id']))
                ->when(isset($filters['operator_id']), fn ($q) => $q->where('record.requested_by', $filters['operator_id'])),
            'stock-movements' => DB::table('stock_movements as record')->whereIn('record.location_id', $locations)
                ->whereBetween('record.effective_date', [$filters['from'], $filters['to']])
                ->when(isset($filters['item_variant_id']), fn ($q) => $q->where('record.item_variant_id', $filters['item_variant_id']))
                ->when(isset($filters['operator_id']), fn ($q) => $q->where('record.created_by', $filters['operator_id'])),
            'cash-sessions' => DB::table('cash_sessions as record')
                ->join('registers as register', 'register.id', '=', 'record.register_id')
                ->whereIn('register.location_id', $locations)
                ->whereDate('record.opened_at', '>=', $filters['from'])
                ->whereDate('record.opened_at', '<=', $filters['to'])
                ->when(isset($filters['register_id']), fn ($q) => $q->where('record.register_id', $filters['register_id']))
                ->when(isset($filters['operator_id']), fn ($q) => $q->where('record.opened_by', $filters['operator_id'])),
            'serials' => DB::table('stock_serial_events as record')
                ->join('stock_serial_holdings as holding', 'holding.id', '=', 'record.stock_serial_holding_id')
                ->whereIn('holding.location_id', $locations)
                ->whereDate('record.created_at', '>=', $filters['from'])
                ->whereDate('record.created_at', '<=', $filters['to'])
                ->when(isset($filters['item_variant_id']), fn ($q) => $q->where('holding.item_variant_id', $filters['item_variant_id']))
                ->when(isset($filters['operator_id']), fn ($q) => $q->where('record.actor_id', $filters['operator_id'])),
            'stock-counts' => DB::table('stock_counts as record')->whereIn('record.location_id', $locations)
                ->whereDate('record.snapshot_at', '>=', $filters['from'])
                ->whereDate('record.snapshot_at', '<=', $filters['to'])
                ->when(isset($filters['operator_id']), fn ($q) => $q->where('record.created_by', $filters['operator_id'])),
            'purchase-orders' => DB::table('purchase_orders as record')
                ->whereIn('record.destination_location_id', $locations)
                ->whereBetween('record.order_date', [$filters['from'], $filters['to']])
                ->when(isset($filters['party_id']), fn ($q) => $q->where('record.supplier_id', $filters['party_id']))
                ->when(isset($filters['operator_id']), fn ($q) => $q->where('record.created_by', $filters['operator_id'])),
            'tenders' => DB::table('sales_invoice_tenders as record')
                ->join('sales_invoices as invoice', 'invoice.id', '=', 'record.sales_invoice_id')
                ->whereIn('invoice.location_id', $locations)
                ->whereDate('record.recorded_at', '>=', $filters['from'])
                ->whereDate('record.recorded_at', '<=', $filters['to'])
                ->when(isset($filters['register_id']), fn ($q) => $q->where('invoice.register_id', $filters['register_id'])),
            'activity' => DB::table('operations_audit_events as record')
                ->whereDate('record.created_at', '>=', $filters['from'])
                ->whereDate('record.created_at', '<=', $filters['to'])
                ->when(isset($filters['operator_id']), fn ($q) => $q->where('record.actor_id', $filters['operator_id'])),
        };

        $rows = $query->orderBy('record.id')->get(['record.*'])->map(function ($row) use ($type, $request): array {
            $permission = match ($type) {
                'orders' => 'sales.view', 'returns' => 'returns.view',
                'stock-movements', 'stock-counts', 'serials' => 'inventory.view',
                'cash-sessions', 'tenders' => 'sessions.view',
                'purchase-orders' => 'purchasing.view', 'activity' => 'identity.audit.view',
            };
            $url = null;
            if ($request->user()->can($permission)) {
                $url = match ($type) {
                    'orders' => route('sales.orders.show', $row->id),
                    'returns' => route('returns.show', $row->id),
                    'stock-movements' => route('inventory.movements.show', $row->id),
                    'stock-counts' => route('inventory.counts.show', $row->id),
                    'cash-sessions' => route('sessions.report', $row->id),
                    'serials' => route('inventory.serials.show', $row->stock_serial_holding_id),
                    default => null,
                };
            }

            return (array) $row + ['document_url' => $url];
        });

        return response()->json([
            'basis' => $type.' source records',
            'from' => $filters['from'],
            'to' => $filters['to'],
            'generated_at' => now()->toIso8601String(),
            'rows' => $rows,
        ]);
    }
}
