<?php

namespace App\Http\Controllers\Billing;

use App\Domain\Billing\Actions\SupplierBillService;
use App\Domain\Billing\Actions\SupplierReturnService;
use App\Domain\Billing\Actions\SupplierSettlementService;
use App\Domain\Billing\Services\BillingAudit;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class BillingController extends Controller
{
    public function index(): View
    {
        return view('billing.index', [
            'bills' => DB::table('supplier_bills as bill')->join('suppliers as supplier', 'supplier.id', '=', 'bill.supplier_id')
                ->latest('bill.id')->limit(100)->get(['bill.*', 'supplier.name as supplier_name'])
                ->each(function (object $bill): void {
                    $bill->has_mismatch = DB::table('supplier_bill_lines')
                        ->where('supplier_bill_id', $bill->id)->where('match_status', 'mismatch')->exists();
                }),
            'payments' => DB::table('supplier_payments as payment')->join('suppliers as supplier', 'supplier.id', '=', 'payment.supplier_id')
                ->latest('payment.id')->limit(100)->get(['payment.*', 'supplier.name as supplier_name']),
            'credits' => DB::table('vendor_credits as credit')->join('suppliers as supplier', 'supplier.id', '=', 'credit.supplier_id')
                ->latest('credit.id')->limit(100)->get(['credit.*', 'supplier.name as supplier_name']),
            'returns' => DB::table('supplier_returns as supplier_return')->join('suppliers as supplier', 'supplier.id', '=', 'supplier_return.supplier_id')
                ->latest('supplier_return.id')->limit(100)->get(['supplier_return.*', 'supplier.name as supplier_name']),
            'suppliers' => DB::table('suppliers')->where('active', true)->orderBy('name')->get(),
            'variants' => DB::table('item_variants')->where('active', true)->orderBy('sku')->get(),
            'locations' => DB::table('locations')->where('active', true)->orderBy('name')->get(),
            'openBills' => DB::table('supplier_bills')->where('status', 'posted')->orderBy('due_date')->get(),
        ]);
    }

    public function storeBill(Request $request, SupplierBillService $service): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'supplier_invoice_number' => ['required', 'string', 'max:120'],
            'bill_date' => ['required', 'date_format:Y-m-d'], 'due_date' => ['required', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:5000'], 'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.line_type' => ['required', Rule::in(['item', 'expense'])],
            'lines.*.item_variant_id' => ['nullable', 'integer', 'exists:item_variants,id'],
            'lines.*.expense_account' => ['nullable', 'string', 'max:80'],
            'lines.*.description' => ['required', 'string', 'max:500'],
            'lines.*.quantity' => ['required', 'regex:/\A\d+(?:\.\d{1,6})?\z/'],
            'lines.*.unit_rate_minor' => ['required', 'integer', 'between:0,1000000000000'],
            'lines.*.tax_minor' => ['nullable', 'integer', 'between:0,1000000000000'],
            'lines.*.adjustment_minor' => ['nullable', 'integer', 'between:-1000000000000,1000000000000'],
            'lines.*.purchase_order_line_id' => ['nullable', 'integer', 'exists:purchase_order_lines,id'],
            'lines.*.goods_receipt_line_id' => ['nullable', 'integer', 'exists:goods_receipt_lines,id'],
        ]);
        $id = $service->record($request->user(), $data);

        return $this->saved($request, 'Supplier bill draft recorded.', ['supplier_bill_id' => $id], route('billing.index'), 201);
    }

    public function resolveBill(Request $request, int $bill, SupplierBillService $service): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(['duplicate', 'mismatch'])],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        $service->resolve($request->user(), $bill, $data['kind'], $data['reason']);

        return $this->saved($request, 'Supplier bill warning resolved.', ['supplier_bill_id' => $bill], route('billing.index'));
    }

    public function postBill(Request $request, int $bill, SupplierBillService $service): JsonResponse|RedirectResponse
    {
        $number = $service->post($request->user(), $bill);

        return $this->saved($request, "Supplier bill {$number} posted.", ['supplier_bill_id' => $bill, 'number' => $number], route('billing.index'));
    }

    public function storePayment(Request $request, SupplierSettlementService $service): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'payment_date' => ['required', 'date_format:Y-m-d'], 'method' => ['required', 'string', 'max:32'],
            'account' => ['required', 'string', 'max:100'], 'reference' => ['nullable', 'string', 'max:120'],
            'amount_minor' => ['required', 'integer', 'between:1,1000000000000'],
            'allocations' => ['sometimes', 'array', 'max:200'],
            'allocations.*.supplier_bill_id' => ['required', 'integer', 'exists:supplier_bills,id'],
            'allocations.*.amount_minor' => ['required', 'integer', 'between:1,1000000000000'],
        ]);
        $id = $service->recordPayment($request->user(), $data);

        return $this->saved($request, 'Supplier payment recorded.', ['supplier_payment_id' => $id], route('billing.index'), 201);
    }

    public function storeReturn(Request $request, SupplierReturnService $service): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'location_id' => ['required', 'integer', 'exists:locations,id'],
            'return_date' => ['required', 'date_format:Y-m-d'], 'dispatch_reference' => ['required', 'string', 'max:120'],
            'reason' => ['required', 'string', 'max:500'], 'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.goods_receipt_line_id' => ['nullable', 'integer', 'exists:goods_receipt_lines,id'],
            'lines.*.item_variant_id' => ['required', 'integer', 'exists:item_variants,id'],
            'lines.*.quantity' => ['required', 'regex:/\A\d+(?:\.\d{1,6})?\z/'],
            'lines.*.condition' => ['required', Rule::in(['sellable', 'quarantined', 'damaged'])],
            'lines.*.notes' => ['nullable', 'string', 'max:500'],
        ]);
        $id = $service->record($request->user(), $data);

        return $this->saved($request, 'Supplier return draft recorded.', ['supplier_return_id' => $id], route('billing.index'), 201);
    }

    public function applyAdvance(Request $request, int $payment, SupplierSettlementService $service): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'supplier_bill_id' => ['required', 'integer', 'exists:supplier_bills,id'],
            'amount_minor' => ['required', 'integer', 'between:1,1000000000000'],
            'effective_date' => ['required', 'date_format:Y-m-d'],
        ]);
        $id = $service->applyAdvance($request->user(), $payment, $data);

        return $this->saved($request, 'Supplier advance applied.', ['supplier_payment_allocation_id' => $id], route('billing.index'));
    }

    public function dispatchReturn(Request $request, int $supplierReturn, SupplierReturnService $service): JsonResponse|RedirectResponse
    {
        $number = $service->dispatch($request->user(), $supplierReturn);

        return $this->saved($request, "Supplier return {$number} dispatched.", ['supplier_return_id' => $supplierReturn], route('billing.index'));
    }

    public function storeCredit(Request $request, SupplierSettlementService $service): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'supplier_return_id' => ['nullable', 'integer', 'exists:supplier_returns,id'],
            'supplier_reference' => ['nullable', 'string', 'max:120'],
            'credit_date' => ['required', 'date_format:Y-m-d'],
            'amount_minor' => ['required', 'integer', 'between:1,1000000000000'],
        ]);
        $id = $service->recordCredit($request->user(), $data);

        return $this->saved($request, 'Vendor credit recorded.', ['vendor_credit_id' => $id], route('billing.index'), 201);
    }

    public function applyCredit(Request $request, int $credit, SupplierSettlementService $service): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'supplier_bill_id' => ['required', 'integer', 'exists:supplier_bills,id'],
            'amount_minor' => ['required', 'integer', 'between:1,1000000000000'],
            'effective_date' => ['required', 'date_format:Y-m-d'],
        ]);
        $id = $service->applyCredit($request->user(), $credit, $data);

        return $this->saved($request, 'Vendor credit applied.', ['vendor_credit_use_id' => $id], route('billing.index'));
    }

    public function refundCredit(Request $request, int $credit, SupplierSettlementService $service): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'refund_date' => ['required', 'date_format:Y-m-d'], 'method' => ['required', 'string', 'max:32'],
            'account' => ['required', 'string', 'max:100'], 'reference' => ['required', 'string', 'max:120'],
            'amount_minor' => ['required', 'integer', 'between:1,1000000000000'],
        ]);
        $id = $service->refundCredit($request->user(), $credit, $data);

        return $this->saved($request, 'Supplier refund recorded.', ['vendor_credit_refund_id' => $id], route('billing.index'));
    }

    public function reverseSettlement(Request $request, string $type, int $id, SupplierSettlementService $service): JsonResponse|RedirectResponse
    {
        abort_unless(in_array($type, ['payment', 'credit'], true), 404);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $correction = $service->reverse($request->user(), $type, $id, $data['reason']);

        return $this->saved($request, 'Linked billing correction posted.', ['correction_id' => $correction], route('billing.index'));
    }

    public function storeAttachment(Request $request, int $bill, BillingAudit $audit): JsonResponse|RedirectResponse
    {
        $record = DB::table('supplier_bills')->where('id', $bill)->first();
        abort_if($record === null, 404);
        if ($record->status !== 'draft') {
            abort(409, 'Attachments can be added only to draft bills.');
        }
        $data = $request->validate(['attachment' => ['required', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png,csv,xlsx,doc,docx']]);
        $file = $data['attachment'];
        $path = $file->store("billing/bills/{$bill}", ['disk' => 'local']);
        $id = DB::table('supplier_bill_attachments')->insertGetId([
            'supplier_bill_id' => $bill, 'disk' => 'local', 'path' => $path,
            'original_name' => $file->getClientOriginalName(), 'mime_type' => $file->getMimeType() ?? 'application/octet-stream',
            'bytes' => $file->getSize(), 'uploaded_by' => $request->user()->id, 'created_at' => now(),
        ]);
        $audit->record($request->user()->id, 'supplier_bill_attachment_added', 'supplier_bill', $bill, ['attachment_id' => $id]);

        return $this->saved($request, 'Bill attachment uploaded.', ['attachment_id' => $id], route('billing.index'), 201);
    }

    public function downloadAttachment(int $attachment): StreamedResponse
    {
        $record = DB::table('supplier_bill_attachments')->where('id', $attachment)->first();
        abort_if($record === null, 404);

        return Storage::disk($record->disk)->download($record->path, $record->original_name);
    }

    private function saved(Request $request, string $message, array $data, string $location, int $status = 200): JsonResponse|RedirectResponse
    {
        return $request->expectsJson()
            ? response()->json(['data' => $data], $status)
            : redirect()->to($location, 303)->with('status', $message);
    }
}
