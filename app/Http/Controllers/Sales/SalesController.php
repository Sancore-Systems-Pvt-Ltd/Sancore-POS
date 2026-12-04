<?php

namespace App\Http\Controllers\Sales;

use App\Domain\Sales\Actions\SalesService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class SalesController extends Controller
{
    public function index(): View
    {
        return view('sales.index', [
            'orders' => DB::table('sales_orders')->latest('id')->limit(100)->get(),
            'invoices' => DB::table('sales_invoices')->latest('id')->limit(100)->get(),
            'fulfillments' => DB::table('sales_fulfillments')->latest('id')->limit(100)->get(),
        ]);
    }

    public function storeOrder(Request $request, SalesService $sales): JsonResponse
    {
        $data = $request->validate([
            'location_id' => ['required', 'integer', 'exists:locations,id'], 'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'order_date' => ['required', 'date_format:Y-m-d'], 'expected_date' => ['nullable', 'date_format:Y-m-d'],
            'customer_reference' => ['nullable', 'string', 'max:120'], 'delivery_details' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'between:1,100'], 'lines.*.item_variant_id' => ['required', 'integer', 'exists:item_variants,id'],
            'lines.*.quantity' => ['required', 'decimal:0,6'],
        ]);

        return response()->json(['data' => ['sales_order_id' => $sales->createOrder($request->user(), $data)]], 201);
    }

    public function confirm(Request $request, int $order, SalesService $sales): JsonResponse
    {
        return response()->json(['data' => $sales->confirmOrder($request->user(), $order)]);
    }

    public function invoice(Request $request, int $order, SalesService $sales): JsonResponse
    {
        $data = $request->validate([
            'posting_key' => ['required', 'uuid'], 'lines' => ['required', 'array', 'between:1,100'],
            'lines.*.sales_order_line_id' => ['required', 'integer', 'exists:sales_order_lines,id'],
            'lines.*.quantity' => ['required', 'decimal:0,6'],
        ]);

        return response()->json(['data' => ['sales_invoice_id' => $sales->invoiceOrder($request->user(), $order, $data['lines'], $data['posting_key'])]], 201);
    }

    public function dispatch(Request $request, SalesService $sales): JsonResponse
    {
        $data = $request->validate([
            'posting_key' => ['required', 'uuid'], 'sales_order_id' => ['nullable', 'integer', 'exists:sales_orders,id'],
            'sales_invoice_id' => ['nullable', 'integer', 'exists:sales_invoices,id'], 'location_id' => ['nullable', 'integer', 'exists:locations,id'],
            'dispatch_date' => ['required', 'date_format:Y-m-d'], 'recipient' => ['nullable', 'string', 'max:160'],
            'carrier_reference' => ['nullable', 'string', 'max:160'], 'delivery_evidence' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'between:1,100'], 'lines.*.sales_order_line_id' => ['nullable', 'integer', 'exists:sales_order_lines,id'],
            'lines.*.sales_invoice_line_id' => ['nullable', 'integer', 'exists:sales_invoice_lines,id'],
            'lines.*.item_variant_id' => ['nullable', 'integer', 'exists:item_variants,id'], 'lines.*.quantity' => ['required', 'decimal:0,6'],
            'lines.*.serial_holding_ids' => ['sometimes', 'array'], 'lines.*.serial_holding_ids.*' => ['integer', 'distinct'],
        ]);

        return response()->json(['data' => ['sales_fulfillment_id' => $sales->dispatch($request->user(), $data)]], 201);
    }

    public function cancel(Request $request, int $order, SalesService $sales): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        $sales->cancelOutstanding($request->user(), $order, $data['reason']);

        return response()->json(['message' => 'Outstanding order quantity cancelled.']);
    }
}
