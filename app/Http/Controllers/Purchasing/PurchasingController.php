<?php

namespace App\Http\Controllers\Purchasing;

use App\Domain\Identity\Enums\PermissionCode;
use App\Domain\Identity\Services\AuthorizationService;
use App\Domain\Purchasing\Actions\GoodsReceiptWriter;
use App\Domain\Purchasing\Actions\PurchaseOrderWriter;
use App\Domain\Purchasing\Actions\ReceiptPoster;
use App\Domain\Purchasing\Services\PurchasingAudit;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class PurchasingController extends Controller
{
    public function index(Request $request, AuthorizationService $authorization): View
    {
        $orders = DB::table('purchase_orders as po')->join('suppliers as supplier', 'supplier.id', '=', 'po.supplier_id')
            ->join('locations as location', 'location.id', '=', 'po.destination_location_id')
            ->latest('po.id')->limit(100)->get(['po.*', 'supplier.name as supplier_name', 'location.name as location_name']);
        $receipts = DB::table('goods_receipts as receipt')->join('suppliers as supplier', 'supplier.id', '=', 'receipt.supplier_id')
            ->join('locations as location', 'location.id', '=', 'receipt.destination_location_id')
            ->latest('receipt.id')->limit(100)->get(['receipt.*', 'supplier.name as supplier_name', 'location.name as location_name']);
        $selectedOrder = $request->integer('order') ? DB::table('purchase_orders')->where('id', $request->integer('order'))->first() : null;
        if ($selectedOrder !== null) {
            $selectedOrder->lines = DB::table('purchase_order_lines as line')->join('item_variants as variant', 'variant.id', '=', 'line.item_variant_id')
                ->where('line.purchase_order_id', $selectedOrder->id)->orderBy('line.line_number')
                ->get(['line.*', 'variant.sku']);
            $selectedOrder->attachments = DB::table('purchase_order_attachments')->where('purchase_order_id', $selectedOrder->id)->get();
        }

        $user = $request->user();

        return view('purchasing.index', [
            'orders' => $orders, 'receipts' => $receipts, 'selectedOrder' => $selectedOrder,
            'suppliers' => DB::table('suppliers')->where('active', true)->orderBy('name')->get(),
            'locations' => DB::table('locations')->where('active', true)->orderBy('name')->get(),
            'variants' => DB::table('item_variants')->where('active', true)->orderBy('sku')->get(),
            'canCreateOrder' => $authorization->allows($user, PermissionCode::PurchaseOrdersCreate),
            'canIssueOrder' => $authorization->allows($user, PermissionCode::PurchaseOrdersIssue),
            'canCancelOrder' => $authorization->allows($user, PermissionCode::PurchaseOrdersCancel),
            'canCreateReceipt' => $authorization->allows($user, PermissionCode::GoodsReceiptsCreate),
            'canPostReceipt' => $authorization->allows($user, PermissionCode::GoodsReceiptsPost),
            'canApproveOverage' => $authorization->allows($user, PermissionCode::GoodsReceiptsOverageApprove),
            'canReverseReceipt' => $authorization->allows($user, PermissionCode::GoodsReceiptsReverse),
            'canManageAttachments' => $authorization->allows($user, PermissionCode::PurchasingAttachmentsManage),
        ]);
    }

    public function storeOrder(Request $request, PurchaseOrderWriter $writer): JsonResponse|RedirectResponse
    {
        $data = $request->validate($this->orderRules());
        $id = $writer->create($request->user(), $data);

        return $this->saved($request, 'Purchase order draft created.', ['purchase_order_id' => $id], route('purchasing.index', ['order' => $id]), 201);
    }

    public function updateOrder(Request $request, int $order, PurchaseOrderWriter $writer): JsonResponse|RedirectResponse
    {
        $data = $request->validate($this->orderRules());
        $writer->updateDraft($request->user(), $order, $data);

        return $this->saved($request, 'Purchase order draft updated.', ['purchase_order_id' => $order], route('purchasing.index', ['order' => $order]));
    }

    public function issueOrder(Request $request, int $order, PurchaseOrderWriter $writer): JsonResponse|RedirectResponse
    {
        $number = $writer->issue($request->user(), $order);

        return $this->saved($request, "Purchase order {$number} issued.", ['purchase_order_id' => $order, 'number' => $number], route('purchasing.index', ['order' => $order]));
    }

    public function cancelOrder(Request $request, int $order, PurchaseOrderWriter $writer): JsonResponse|RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $writer->cancelOutstanding($request->user(), $order, $data['reason']);

        return $this->saved($request, 'Outstanding order quantity cancelled.', ['purchase_order_id' => $order], route('purchasing.index', ['order' => $order]));
    }

    public function storeReceipt(Request $request, GoodsReceiptWriter $writer, AuthorizationService $authorization): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'purchase_order_id' => ['nullable', 'integer', 'exists:purchase_orders,id'],
            'supplier_id' => ['required_without:purchase_order_id', 'integer', 'exists:suppliers,id'],
            'destination_location_id' => ['required_without:purchase_order_id', 'integer', 'exists:locations,id'],
            'receipt_date' => ['required', 'date_format:Y-m-d'], 'delivery_reference' => ['nullable', 'string', 'max:120'],
            'standalone_reason' => ['nullable', 'string', 'max:500'], 'notes' => ['nullable', 'string', 'max:5000'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.purchase_order_line_id' => ['nullable', 'integer', 'exists:purchase_order_lines,id'],
            'lines.*.item_variant_id' => ['required_without:purchase_order_id', 'integer', 'exists:item_variants,id'],
            'lines.*.unit_cost_minor' => ['nullable', 'integer', 'between:0,1000000000000'],
            'lines.*.sellable_quantity' => ['nullable', 'regex:/\A\d+(?:\.\d{1,6})?\z/'],
            'lines.*.quarantined_quantity' => ['nullable', 'regex:/\A\d+(?:\.\d{1,6})?\z/'],
            'lines.*.damaged_quantity' => ['nullable', 'regex:/\A\d+(?:\.\d{1,6})?\z/'],
            'lines.*.rejected_quantity' => ['nullable', 'regex:/\A\d+(?:\.\d{1,6})?\z/'],
            'lines.*.shortage_quantity' => ['nullable', 'regex:/\A\d+(?:\.\d{1,6})?\z/'],
            'lines.*.overage_reason' => ['nullable', 'string', 'max:500'], 'lines.*.notes' => ['nullable', 'string', 'max:500'],
            'lines.*.serials' => ['sometimes', 'array', 'max:1000'], 'lines.*.serials.*.serial' => ['required', 'string', 'max:160'],
            'lines.*.serials.*.condition' => ['required', Rule::in(['sellable', 'quarantined', 'damaged'])],
        ]);
        if (($data['purchase_order_id'] ?? null) === null
            && ! $authorization->allows($request->user(), PermissionCode::GoodsReceiptsStandaloneCreate)) {
            abort(403, 'You are not authorized to create standalone receipts.');
        }
        $id = $writer->create($request->user(), $data);

        return $this->saved($request, 'Goods receipt draft created.', ['goods_receipt_id' => $id], route('purchasing.index'), 201);
    }

    public function approveOverage(Request $request, int $line, GoodsReceiptWriter $writer): JsonResponse|RedirectResponse
    {
        $writer->approveOverage($request->user(), $line);

        return $this->saved($request, 'Over-receipt approved.', ['goods_receipt_line_id' => $line], route('purchasing.index'));
    }

    public function postReceipt(Request $request, int $receipt, ReceiptPoster $poster): JsonResponse|RedirectResponse
    {
        $data = $request->validate(['posting_key' => ['nullable', 'string', 'max:100']]);
        $poster->post($request->user(), $receipt, $data['posting_key'] ?? (string) Str::uuid());

        return $this->saved($request, 'Goods receipt posted to inventory.', ['goods_receipt_id' => $receipt], route('purchasing.index'));
    }

    public function reverseReceipt(Request $request, int $receipt, ReceiptPoster $poster): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'], 'reversal_key' => ['nullable', 'string', 'max:100'],
        ]);
        $poster->reverse($request->user(), $receipt, $data['reason'], $data['reversal_key'] ?? (string) Str::uuid());

        return $this->saved($request, 'Goods receipt reversed.', ['goods_receipt_id' => $receipt], route('purchasing.index'));
    }

    public function storeAttachment(Request $request, int $order, PurchasingAudit $audit): JsonResponse|RedirectResponse
    {
        abort_unless(DB::table('purchase_orders')->where('id', $order)->exists(), 404);
        $data = $request->validate(['attachment' => ['required', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png,csv,xlsx,doc,docx']]);
        $file = $data['attachment'];
        $path = $file->store("purchasing/orders/{$order}", ['disk' => 'local']);
        $id = DB::table('purchase_order_attachments')->insertGetId([
            'purchase_order_id' => $order, 'disk' => 'local', 'path' => $path,
            'original_name' => $file->getClientOriginalName(), 'mime_type' => $file->getMimeType() ?? 'application/octet-stream',
            'bytes' => $file->getSize(), 'uploaded_by' => $request->user()->id, 'created_at' => now(),
        ]);
        $audit->record($request->user()->id, 'purchase_order_attachment_added', 'purchase_order', $order, ['attachment_id' => $id]);

        return $this->saved($request, 'Attachment uploaded.', ['attachment_id' => $id], route('purchasing.index', ['order' => $order]), 201);
    }

    public function downloadAttachment(int $attachment): StreamedResponse
    {
        $record = DB::table('purchase_order_attachments')->where('id', $attachment)->first();
        abort_if($record === null, 404);

        return Storage::disk($record->disk)->download($record->path, $record->original_name);
    }

    private function orderRules(): array
    {
        return [
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'destination_location_id' => ['required', 'integer', 'exists:locations,id'],
            'order_date' => ['required', 'date_format:Y-m-d'], 'expected_date' => ['nullable', 'date_format:Y-m-d'],
            'terms_days' => ['nullable', 'integer', 'between:0,3650'], 'terms' => ['nullable', 'string', 'max:5000'],
            'notes' => ['nullable', 'string', 'max:5000'], 'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.item_variant_id' => ['required', 'integer', 'exists:item_variants,id'],
            'lines.*.quantity' => ['required', 'regex:/\A\d+(?:\.\d{1,6})?\z/'],
            'lines.*.unit_rate_minor' => ['required', 'integer', 'between:0,1000000000000'],
            'lines.*.tax_profile_id' => ['nullable', 'integer', 'exists:tax_profiles,id'],
            'lines.*.notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    private function saved(Request $request, string $message, array $data, string $location, int $status = 200): JsonResponse|RedirectResponse
    {
        return $request->expectsJson()
            ? response()->json(['data' => $data], $status)
            : redirect()->to($location, 303)->with('status', $message);
    }
}
