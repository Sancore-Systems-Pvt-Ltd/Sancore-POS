<?php

namespace App\Http\Controllers\Reporting;

use App\Domain\Identity\Services\AuthorizationService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class FinanceRegisterController extends Controller
{
    public function __invoke(Request $request, string $type, AuthorizationService $authorization): JsonResponse
    {
        abort_unless(in_array($type, ['collections', 'supplier-bills', 'supplier-payments'], true), 404);
        $filters = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'party_id' => ['sometimes', 'integer', 'min:1'],
            'location_id' => ['sometimes', 'integer', 'exists:locations,id'],
            'operator_id' => ['sometimes', 'integer', 'exists:users,id'],
        ]);
        $locations = ReportRegistry::authorizedLocationIds(
            $request->user(),
            $authorization,
            isset($filters['location_id']) ? (int) $filters['location_id'] : null,
        );
        $rows = match ($type) {
            'collections' => DB::table('customer_payments as record')
                ->whereBetween('record.recorded_at', [$filters['from'].' 00:00:00', $filters['to'].' 23:59:59'])
                ->where(fn ($query) => isset($filters['location_id'])
                    ? $query->whereIn('record.location_id', $locations)
                    : $query->whereIn('record.location_id', $locations)->orWhereNull('record.location_id'))
                ->when(isset($filters['party_id']), fn ($query) => $query->where('record.customer_id', $filters['party_id']))
                ->when(isset($filters['operator_id']), fn ($query) => $query->where('record.recorded_by', $filters['operator_id']))
                ->orderBy('record.id')->get(),
            'supplier-bills' => DB::table('supplier_bills as record')
                ->whereBetween('record.bill_date', [$filters['from'], $filters['to']])
                ->when(isset($filters['party_id']), fn ($query) => $query->where('record.supplier_id', $filters['party_id']))
                ->when(isset($filters['operator_id']), fn ($query) => $query->where('record.created_by', $filters['operator_id']))
                ->orderBy('record.id')->get(),
            'supplier-payments' => DB::table('supplier_payments as record')
                ->whereBetween('record.payment_date', [$filters['from'], $filters['to']])
                ->when(isset($filters['party_id']), fn ($query) => $query->where('record.supplier_id', $filters['party_id']))
                ->when(isset($filters['operator_id']), fn ($query) => $query->where('record.created_by', $filters['operator_id']))
                ->orderBy('record.id')->get(),
        };
        $result = $rows->map(function ($row) use ($type, $filters): array {
            $entry = $type === 'supplier-bills' ? $row->payable_entry_id
                : ($type === 'collections' ? $row->receivable_entry_id : $row->payment_entry_id);
            $allocationTable = $type === 'collections' ? 'customer_receivable_allocations' : 'supplier_payable_allocations';
            $allocationColumn = in_array($type, ['supplier-bills', 'collections'], true) ? 'credit_entry_id' : 'debit_entry_id';
            $allocated = $entry === null ? 0 : (int) DB::table($allocationTable)
                ->where($allocationColumn, $entry)->whereDate('effective_date', '<=', $filters['to'])
                ->where(fn ($query) => $query->whereNull('reversed_at')
                    ->orWhereDate('reversed_at', '>', $filters['to']))->sum('amount_minor');

            $amount = $type === 'supplier-bills' ? (int) $row->total_minor : (int) $row->amount_minor;

            return [
                'id' => (int) $row->id,
                'number' => $row->number,
                'party_id' => (int) ($row->customer_id ?? $row->supplier_id),
                'status' => $row->status,
                'amount_minor' => $amount,
                'allocated_minor' => $allocated,
                'remaining_minor' => $amount - $allocated,
                'document_url' => $type === 'collections' ? route('payments.show', $row->id) : route('billing.index'),
            ];
        });

        return response()->json([
            'basis' => $type.' and ledger allocations',
            'from' => $filters['from'],
            'to' => $filters['to'],
            'generated_at' => now()->toIso8601String(),
            'rows' => $result,
        ]);
    }
}
