<?php

namespace App\Http\Controllers\Reporting;

use App\Domain\Identity\Services\AuthorizationService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class TenderReconciliationController extends Controller
{
    public function __invoke(Request $request, AuthorizationService $authorization): JsonResponse
    {
        $filters = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'tender_id' => ['sometimes', 'integer', 'exists:tenders,id'],
            'location_id' => ['sometimes', 'integer', 'exists:locations,id'],
            'register_id' => ['sometimes', 'integer', 'exists:registers,id'],
        ]);
        $locations = ReportRegistry::authorizedLocationIds(
            $request->user(),
            $authorization,
            isset($filters['location_id']) ? (int) $filters['location_id'] : null,
        );
        $rows = collect();
        $invoiceTenders = DB::table('sales_invoice_tenders as tender')
            ->join('sales_invoices as invoice', 'invoice.id', '=', 'tender.sales_invoice_id')
            ->whereIn('invoice.location_id', $locations)
            ->whereDate('tender.recorded_at', '>=', $filters['from'])
            ->whereDate('tender.recorded_at', '<=', $filters['to'])
            ->when(isset($filters['tender_id']), fn ($query) => $query->where('tender.tender_id', $filters['tender_id']))
            ->when(isset($filters['register_id']), fn ($query) => $query->where('invoice.register_id', $filters['register_id']))
            ->get(['tender.*', 'invoice.number as document_number']);
        foreach ($invoiceTenders as $tender) {
            $rows->push([
                'source' => 'invoice',
                'source_id' => (int) $tender->sales_invoice_id,
                'document_number' => $tender->document_number,
                'tender_id' => (int) $tender->tender_id,
                'payment_account_id' => (int) $tender->payment_account_id,
                'amount_minor' => (int) $tender->received_minor,
                'reference' => $tender->external_reference,
                'document_url' => route('sales.invoices.show', $tender->sales_invoice_id),
            ]);
        }
        $payments = DB::table('customer_payments as payment')
            ->whereIn('payment.location_id', $locations)->where('payment.status', 'recorded')
            ->whereDate('payment.recorded_at', '>=', $filters['from'])
            ->whereDate('payment.recorded_at', '<=', $filters['to'])
            ->when(isset($filters['tender_id']), fn ($query) => $query->where('payment.tender_id', $filters['tender_id']))
            ->when(isset($filters['register_id']), fn ($query) => $query->where('payment.register_id', $filters['register_id']))
            ->get(['payment.*']);
        foreach ($payments as $payment) {
            $rows->push([
                'source' => 'customer_payment',
                'source_id' => (int) $payment->id,
                'document_number' => $payment->number,
                'tender_id' => (int) $payment->tender_id,
                'payment_account_id' => (int) $payment->payment_account_id,
                'amount_minor' => (int) $payment->amount_minor,
                'reference' => $payment->external_reference,
                'document_url' => route('payments.show', $payment->id),
            ]);
        }
        $refunds = DB::table('customer_refunds as refund')
            ->join('credit_notes as credit', 'credit.id', '=', 'refund.credit_note_id')
            ->join('sales_invoices as invoice', 'invoice.id', '=', 'credit.sales_invoice_id')
            ->whereIn('invoice.location_id', $locations)->where('refund.status', 'confirmed')
            ->whereDate('refund.recorded_at', '>=', $filters['from'])
            ->whereDate('refund.recorded_at', '<=', $filters['to'])
            ->when(isset($filters['tender_id']), fn ($query) => $query->where('refund.tender_id', $filters['tender_id']))
            ->when(isset($filters['register_id']), fn ($query) => $query->where('invoice.register_id', $filters['register_id']))
            ->get(['refund.*', 'credit.customer_return_id']);
        foreach ($refunds as $refund) {
            $rows->push([
                'source' => 'refund',
                'source_id' => (int) $refund->id,
                'document_number' => $refund->number,
                'tender_id' => (int) $refund->tender_id,
                'payment_account_id' => (int) $refund->payment_account_id,
                'amount_minor' => -(int) $refund->amount_minor,
                'reference' => $refund->reference,
                'document_url' => $refund->customer_return_id ? route('returns.show', $refund->customer_return_id) : null,
            ]);
        }

        return response()->json([
            'basis' => 'confirmed receipts less refunds by tender and account',
            'from' => $filters['from'],
            'to' => $filters['to'],
            'generated_at' => now()->toIso8601String(),
            'rows' => $rows,
            'net_minor' => $rows->sum('amount_minor'),
            'by_tender' => $rows->groupBy('tender_id')->map(fn ($group): int => $group->sum('amount_minor')),
        ]);
    }
}
