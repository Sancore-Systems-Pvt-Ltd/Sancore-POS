<?php

namespace App\Http\Controllers\Payments;

use App\Domain\Payments\Actions\CustomerPaymentService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class CustomerPaymentController extends Controller
{
    public function index(): View
    {
        return view('payments.index', ['payments' => DB::table('customer_payments')->latest('id')->limit(100)->get()]);
    }

    public function store(Request $request, CustomerPaymentService $payments): JsonResponse
    {
        $data = $request->validate([
            'posting_key' => ['required', 'uuid'], 'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'tender_id' => ['required', 'integer', 'exists:tenders,id'], 'location_id' => ['required', 'integer', 'exists:locations,id'],
            'register_id' => ['nullable', 'integer', 'exists:registers,id'], 'cash_session_id' => ['nullable', 'integer', 'exists:cash_sessions,id'],
            'amount_minor' => ['required', 'integer', 'min:1'], 'external_reference' => ['nullable', 'string', 'max:160'],
            'effective_date' => ['required', 'date_format:Y-m-d'], 'allocations' => ['sometimes', 'array'],
            'allocations.*.invoice_id' => ['required', 'integer', 'exists:sales_invoices,id'],
            'allocations.*.amount_minor' => ['required', 'integer', 'min:1'],
        ]);

        return response()->json(['data' => ['customer_payment_id' => $payments->record($request->user(), $data)]], 201);
    }

    public function allocate(Request $request, int $payment, CustomerPaymentService $payments): JsonResponse
    {
        $data = $request->validate(['invoice_id' => ['required', 'integer', 'exists:sales_invoices,id'], 'amount_minor' => ['required', 'integer', 'min:1']]);

        return response()->json(['data' => ['allocation_id' => $payments->allocate($request->user(), $payment, $data['invoice_id'], $data['amount_minor'])]], 201);
    }

    public function reverse(Request $request, int $payment, CustomerPaymentService $payments): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        return response()->json(['data' => ['reversal_id' => $payments->reverse($request->user(), $payment, $data['reason'])]]);
    }
}
