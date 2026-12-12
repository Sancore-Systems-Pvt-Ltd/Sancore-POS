<?php

namespace App\Http\Controllers\Reporting;

use App\Domain\Identity\Services\AuthorizationService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class InvoiceRegisterController extends Controller
{
    public function __invoke(Request $request, AuthorizationService $authorization): JsonResponse
    {
        $filters = $request->validate([
            'as_of' => ['required', 'date_format:Y-m-d'],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'location_id' => ['sometimes', 'integer', 'exists:locations,id'],
            'party_id' => ['sometimes', 'integer', 'exists:customers,id'],
            'register_id' => ['sometimes', 'integer', 'exists:registers,id'],
            'operator_id' => ['sometimes', 'integer', 'exists:users,id'],
            'status' => ['sometimes', 'in:draft,posted,voided'],
        ]);
        $locations = ReportRegistry::authorizedLocationIds(
            $request->user(),
            $authorization,
            isset($filters['location_id']) ? (int) $filters['location_id'] : null,
        );
        $invoices = DB::table('sales_invoices')->whereIn('location_id', $locations)
            ->whereDate('invoice_date', '<=', $filters['as_of'])
            ->when(isset($filters['from']), fn ($query) => $query->whereDate('invoice_date', '>=', $filters['from']))
            ->when(isset($filters['party_id']), fn ($query) => $query->where('customer_id', $filters['party_id']))
            ->when(isset($filters['register_id']), fn ($query) => $query->where('register_id', $filters['register_id']))
            ->when(isset($filters['operator_id']), fn ($query) => $query->where('posted_by', $filters['operator_id']))
            ->when(isset($filters['status']), fn ($query) => $query->where('status', $filters['status']))
            ->orderBy('id')->get();
        $rows = $invoices->map(function ($invoice) use ($filters): array {
            $allocations = DB::table('customer_receivable_allocations as allocation')
                ->join('customer_receivable_entries as credit', 'credit.id', '=', 'allocation.credit_entry_id')
                ->where('allocation.debit_entry_id', $invoice->receivable_entry_id)
                ->whereDate('allocation.effective_date', '<=', $filters['as_of'])
                ->where(fn ($query) => $query->whereNull('allocation.reversed_at')
                    ->orWhereDate('allocation.reversed_at', '>', $filters['as_of']));
            $allocated = $invoice->receivable_entry_id === null ? 0 : (int) (clone $allocations)->sum('allocation.amount_minor');
            $creditAllocated = $invoice->receivable_entry_id === null ? 0 : (int) (clone $allocations)
                ->where('credit.kind', 'credit')->sum('allocation.amount_minor');
            $fulfillments = DB::table('sales_fulfillments')->where('sales_invoice_id', $invoice->id)->count();

            return [
                'invoice_id' => (int) $invoice->id,
                'number' => $invoice->number,
                'location_id' => (int) $invoice->location_id,
                'register_id' => $invoice->register_id === null ? null : (int) $invoice->register_id,
                'customer_id' => $invoice->customer_id,
                'status' => $invoice->status,
                'invoice_date' => $invoice->invoice_date,
                'due_date' => $invoice->due_date,
                'currency' => $invoice->currency,
                'total_minor' => (int) $invoice->total_minor,
                'allocated_minor' => $allocated,
                'credit_allocated_minor' => $creditAllocated,
                'payment_allocated_minor' => $allocated - $creditAllocated,
                'fulfillment_count' => $fulfillments,
                'outstanding_minor' => $invoice->receivable_entry_id === null ? 0 : (int) $invoice->total_minor - $allocated,
                'document_url' => route('sales.invoices.show', $invoice->id),
            ];
        });

        return response()->json([
            'basis' => 'invoice and receivable ledger as of date',
            'as_of' => $filters['as_of'],
            'generated_at' => now()->toIso8601String(),
            'rows' => $rows,
        ]);
    }
}
