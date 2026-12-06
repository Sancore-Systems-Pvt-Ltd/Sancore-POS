<?php

namespace App\Http\Controllers\Returns;

use App\Domain\Returns\Actions\CustomerReturnService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class CustomerReturnController extends Controller
{
    public function index(): View
    {
        return view('returns.index', ['returns' => DB::table('customer_returns')->latest('id')->limit(100)->get()]);
    }

    public function store(Request $request, CustomerReturnService $returns): JsonResponse
    {
        $data = $request->validate([
            'sales_invoice_id' => ['required', 'integer', 'exists:sales_invoices,id'], 'reason' => ['required', 'string', 'max:1000'],
            'lines' => ['required', 'array', 'between:1,100'], 'lines.*.sales_invoice_line_id' => ['required', 'integer', 'exists:sales_invoice_lines,id'],
            'lines.*.quantity' => ['required', 'decimal:0,6'], 'lines.*.serial_holding_ids' => ['sometimes', 'array'],
        ]);

        return response()->json(['data' => ['customer_return_id' => $returns->request($request->user(), $data['sales_invoice_id'], $data['reason'], $data['lines'])]], 201);
    }

    public function approve(Request $request, int $return, CustomerReturnService $returns): JsonResponse
    {
        $returns->approve($request->user(), $return);

        return response()->json(['message' => 'Return approved.']);
    }

    public function receive(Request $request, int $return, CustomerReturnService $returns): JsonResponse
    {
        $data = $request->validate([
            'posting_key' => ['required', 'uuid'], 'lines' => ['required', 'array', 'between:1,100'],
            'lines.*.customer_return_line_id' => ['required', 'integer', 'exists:customer_return_lines,id'],
            'lines.*.sellable_quantity' => ['sometimes', 'decimal:0,6'], 'lines.*.damaged_quantity' => ['sometimes', 'decimal:0,6'],
            'lines.*.rejected_quantity' => ['sometimes', 'decimal:0,6'], 'lines.*.serial_holding_ids' => ['sometimes', 'array'],
        ]);

        return response()->json(['data' => ['credit_note_id' => $returns->receiveAndCredit($request->user(), $return, $data['lines'], $data['posting_key'])]], 201);
    }

    public function refund(Request $request, int $credit, CustomerReturnService $returns): JsonResponse
    {
        $data = $request->validate([
            'posting_key' => ['required', 'uuid'], 'tender_id' => ['required', 'integer', 'exists:tenders,id'],
            'cash_session_id' => ['nullable', 'integer', 'exists:cash_sessions,id'], 'amount_minor' => ['required', 'integer', 'min:1'],
            'status' => ['sometimes', 'in:pending,confirmed,failed'], 'reference' => ['nullable', 'string', 'max:160'],
            'approval_id' => ['nullable', 'integer', 'exists:approvals,id'],
        ]);

        return response()->json(['data' => ['refund_id' => $returns->refund($request->user(), $credit, $data)]], 201);
    }

    public function exchange(Request $request, int $return, CustomerReturnService $returns): JsonResponse
    {
        $data = $request->validate(['replacement_invoice_id' => ['required', 'integer', 'exists:sales_invoices,id']]);

        return response()->json(['data' => ['exchange_id' => $returns->linkExchange($request->user(), $return, $data['replacement_invoice_id'])]], 201);
    }
}
