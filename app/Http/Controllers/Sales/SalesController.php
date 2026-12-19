<?php

namespace App\Http\Controllers\Sales;

use App\Domain\Identity\Enums\PermissionCode;
use App\Domain\Identity\Services\AuthorizationService;
use App\Domain\Inventory\Services\InventoryLedger;
use App\Domain\Payments\Services\CustomerFunds;
use App\Domain\Pricing\Services\ExactMath;
use App\Domain\Sales\Actions\SalesService;
use App\Http\Controllers\Concerns\HandlesOperations;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Shared\Services\OperationsAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class SalesController extends Controller
{
    use HandlesOperations;

    public function __construct(private readonly AuthorizationService $authorization) {}

    public function index(Request $request, CustomerFunds $funds): View
    {
        $filters = $request->validate([
            'status' => ['nullable', 'string', 'max:24'], 'q' => ['nullable', 'string', 'max:80'],
            'tab' => ['nullable', 'in:orders,invoices,dispatches'],
        ]);
        $locations = $this->visibleLocations($request->user());
        $search = trim((string) ($filters['q'] ?? ''));
        $orders = DB::table('sales_orders as orders')->join('customers as customer', 'customer.id', '=', 'orders.customer_id')
            ->join('parties as party', 'party.id', '=', 'customer.party_id')->whereIn('orders.location_id', $locations)
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('orders.status', $status))
            ->when($search !== '', fn ($query) => $query->where(fn ($inner) => $inner->where('orders.number', 'like', "%{$search}%")
                ->orWhere('party.display_name', 'like', "%{$search}%")->orWhere('orders.customer_reference', 'like', "%{$search}%")))
            ->latest('orders.id')->limit(100)->get(['orders.*', 'party.display_name as customer_name']);
        $invoices = DB::table('sales_invoices as invoice')->leftJoin('customers as customer', 'customer.id', '=', 'invoice.customer_id')
            ->leftJoin('parties as party', 'party.id', '=', 'customer.party_id')->whereIn('invoice.location_id', $locations)
            ->when($search !== '', fn ($query) => $query->where(fn ($inner) => $inner->where('invoice.number', 'like', "%{$search}%")
                ->orWhere('party.display_name', 'like', "%{$search}%")))
            ->latest('invoice.id')->limit(100)->get(['invoice.*', 'party.display_name as customer_name'])
            ->map(function ($invoice) use ($funds) {
                $invoice->outstanding_minor = $funds->invoiceOutstanding($invoice);
                $invoice->payment_status = $funds->paymentStatus($invoice);

                return $invoice;
            });
        $fulfillments = DB::table('sales_fulfillments as fulfillment')->leftJoin('sales_orders as orders', 'orders.id', '=', 'fulfillment.sales_order_id')
            ->leftJoin('sales_invoices as invoice', 'invoice.id', '=', 'fulfillment.sales_invoice_id')
            ->whereIn('fulfillment.location_id', $locations)->latest('fulfillment.id')->limit(100)
            ->get(['fulfillment.*', 'orders.number as order_number', 'invoice.number as invoice_number']);

        return view('sales.index', compact('orders', 'invoices', 'fulfillments', 'filters') + ['tab' => $filters['tab'] ?? 'orders']);
    }

    public function create(Request $request): View
    {
        return view('sales.orders.form', $this->formData($request, null));
    }

    public function edit(Request $request, int $order): View
    {
        $record = $this->order($request->user(), $order, PermissionCode::SalesOrdersManage);
        abort_unless($record->status === 'draft', 409, 'Only draft orders can be edited.');

        return view('sales.orders.form', $this->formData($request, $record));
    }

    public function show(Request $request, int $order, InventoryLedger $inventory, CustomerFunds $funds, SalesService $sales): View
    {
        $record = $this->order($request->user(), $order, PermissionCode::SalesView);
        $record->customer = DB::table('customers as customer')->join('parties as party', 'party.id', '=', 'customer.party_id')
            ->where('customer.id', $record->customer_id)->first(['customer.id', 'customer.account_number', 'party.display_name']);
        $lines = DB::table('sales_order_lines as line')->join('item_variants as variant', 'variant.id', '=', 'line.item_variant_id')
            ->where('line.sales_order_id', $order)->orderBy('line.line_number')
            ->get(['line.*', 'variant.sku', 'variant.tracking_mode'])
            ->map(function ($line) use ($inventory, $record) {
                $q = fn (string $field): int => ExactMath::parseQuantity((string) $line->{$field});
                $line->outstanding = max(0, $q('ordered_quantity') - $q('cancelled_quantity') - $q('dispatched_quantity'));
                $line->invoiceable = max(0, $q('ordered_quantity') - $q('cancelled_quantity') - $q('invoiced_quantity'));
                $line->reserved_open = $inventory->remainingReservation((int) $line->id);
                $line->shortage = max(0, $line->outstanding - $line->reserved_open);
                $line->packable = max(0, min($line->outstanding, $line->reserved_open) - $q('packed_quantity'));
                $line->available_now = $inventory->available((int) $record->location_id, (int) $line->item_variant_id);
                $line->serials = $line->tracking_mode === 'serialized'
                    ? DB::table('stock_serial_holdings')->where('item_variant_id', $line->item_variant_id)->where('location_id', $record->location_id)
                        ->where('active', true)->where('condition', 'sellable')->orderBy('serial')->get(['id', 'serial'])
                    : collect();

                return $line;
            });
        $invoices = DB::table('sales_invoices')->where('sales_order_id', $order)->orderBy('id')->get()->map(function ($invoice) use ($funds, $sales) {
            $invoice->outstanding_minor = $funds->invoiceOutstanding($invoice);
            $invoice->payment_status = $funds->paymentStatus($invoice);
            $invoice->lines = DB::table('sales_invoice_lines')->where('sales_invoice_id', $invoice->id)->get()->keyBy('sales_order_line_id');
            $invoice->void_blocker = $sales->voidBlocker($invoice);

            return $invoice;
        });
        $fulfillments = DB::table('sales_fulfillments')->where('sales_order_id', $order)->orderBy('id')->get()->map(function ($fulfillment) {
            $fulfillment->attachments = DB::table('sales_fulfillment_attachments')->where('sales_fulfillment_id', $fulfillment->id)->get();

            return $fulfillment;
        });
        $packings = DB::table('sales_order_packings as packing')->join('users as packer', 'packer.id', '=', 'packing.packed_by')
            ->join('sales_order_lines as line', 'line.id', '=', 'packing.sales_order_line_id')
            ->where('packing.sales_order_id', $order)->orderBy('packing.id')->get(['packing.*', 'packer.name as packer_name', 'line.line_number']);
        $history = DB::table('operations_audit_events as event')->leftJoin('users as actor', 'actor.id', '=', 'event.actor_id')
            ->where(fn ($query) => $query->where(fn ($inner) => $inner->where('event.subject_type', 'sales_order')->where('event.subject_id', $order))
                ->orWhere(fn ($inner) => $inner->where('event.subject_type', 'sales_fulfillment')->whereIn('event.subject_id', $fulfillments->pluck('id')))
                ->orWhere(fn ($inner) => $inner->where('event.subject_type', 'sales_invoice')->whereIn('event.subject_id', $invoices->pluck('id'))))
            ->orderBy('event.id')->get(['event.*', 'actor.name as actor_name']);
        $live = $invoices->where('status', 'posted');
        $invoicedTotal = (int) $live->sum('total_minor');
        $outstandingTotal = (int) $live->sum('outstanding_minor');
        $paymentStatus = $live->isEmpty() ? 'not_invoiced' : ($outstandingTotal === 0 ? 'paid'
            : ($live->contains('payment_status', 'overdue') ? 'overdue' : ($outstandingTotal < $invoicedTotal ? 'partially_paid' : 'unpaid')));
        $invoiceStatus = $lines->every(fn ($line) => $line->invoiceable === 0) ? 'invoiced'
            : ($lines->contains(fn ($line) => ExactMath::parseQuantity((string) $line->invoiced_quantity) > 0) ? 'partially_invoiced' : 'not_invoiced');

        return view('sales.orders.show', [
            'order' => $record, 'lines' => $lines, 'invoices' => $invoices, 'fulfillments' => $fulfillments, 'packings' => $packings,
            'history' => $history, 'paymentStatus' => $paymentStatus, 'invoiceStatus' => $invoiceStatus,
            'invoicedTotal' => $invoicedTotal, 'outstandingTotal' => $outstandingTotal,
            'address' => $record->shipping_address_snapshot ? json_decode($record->shipping_address_snapshot, true) : null,
        ]);
    }

    public function storeOrder(Request $request, SalesService $sales): JsonResponse|RedirectResponse
    {
        $data = $this->orderData($request);
        $this->assertLocation($request->user(), PermissionCode::SalesOrdersManage, (int) $data['location_id']);

        return $this->operate($request, fn () => $sales->createOrder($request->user(), $data), 'Draft order saved.',
            fn (int $id) => ['sales_order_id' => $id], fn (int $id) => route('sales.orders.show', $id), 201);
    }

    public function updateOrder(Request $request, int $order, SalesService $sales): JsonResponse|RedirectResponse
    {
        $this->order($request->user(), $order, PermissionCode::SalesOrdersManage);
        $data = $this->orderData($request);
        $this->assertLocation($request->user(), PermissionCode::SalesOrdersManage, (int) $data['location_id']);

        return $this->operate($request, fn () => $sales->updateOrder($request->user(), $order, $data), 'Draft order updated.',
            redirect: route('sales.orders.show', $order));
    }

    public function confirm(Request $request, int $order, SalesService $sales): JsonResponse|RedirectResponse
    {
        $this->order($request->user(), $order, PermissionCode::SalesOrdersManage);

        return $this->operate($request, fn () => $sales->confirmOrder($request->user(), $order), 'Order confirmed and available stock reserved.',
            fn (array $result) => $result);
    }

    public function reserve(Request $request, int $order, SalesService $sales): JsonResponse|RedirectResponse
    {
        $this->order($request->user(), $order, PermissionCode::SalesOrdersManage);

        return $this->operate($request, fn () => $sales->topUpReservations($request->user(), $order), 'Reservations refreshed from available stock.',
            fn (array $result) => ['lines' => $result]);
    }

    public function invoice(Request $request, int $order, SalesService $sales): JsonResponse|RedirectResponse
    {
        $this->order($request->user(), $order, PermissionCode::SalesInvoicesPost);
        $request->mergeIfMissing(['posting_key' => (string) Str::uuid()]);
        $data = $request->validate([
            'posting_key' => ['required', 'uuid'], 'lines' => ['required', 'array', 'between:1,100'],
            'lines.*.sales_order_line_id' => ['required', 'integer', 'exists:sales_order_lines,id'],
            'lines.*.quantity' => ['nullable', 'decimal:0,6'],
        ]);
        $lines = array_values(array_filter($data['lines'], fn (array $line) => ExactMath::parseQuantity((string) ($line['quantity'] ?? '0')) > 0));
        if ($lines === [] && ! $request->expectsJson()) {
            return back()->withInput()->withErrors(['business' => 'Enter a quantity to invoice for at least one line.']);
        }

        return $this->operate($request, fn () => $sales->invoiceOrder($request->user(), $order, $lines, $data['posting_key']), 'Invoice posted.',
            fn (int $id) => ['sales_invoice_id' => $id], status: 201);
    }

    public function pack(Request $request, int $order, SalesService $sales): JsonResponse|RedirectResponse
    {
        $this->order($request->user(), $order, PermissionCode::SalesDispatchPost);
        $data = $request->validate([
            'package_reference' => ['nullable', 'string', 'max:120'], 'lines' => ['required', 'array', 'between:1,100'],
            'lines.*.sales_order_line_id' => ['required', 'integer'], 'lines.*.quantity' => ['nullable', 'decimal:0,6'],
        ]);

        return $this->operate($request, fn () => $sales->pack($request->user(), $order, $data['lines'], $data['package_reference'] ?? null), 'Packing recorded.');
    }

    public function dispatch(Request $request, SalesService $sales): JsonResponse|RedirectResponse
    {
        $request->mergeIfMissing(['posting_key' => (string) Str::uuid()]);
        $data = $request->validate([
            'posting_key' => ['required', 'uuid'], 'sales_order_id' => ['nullable', 'integer', 'exists:sales_orders,id'],
            'sales_invoice_id' => ['nullable', 'integer', 'exists:sales_invoices,id'], 'location_id' => ['nullable', 'integer', 'exists:locations,id'],
            'dispatch_date' => ['required', 'date_format:Y-m-d'], 'recipient' => ['nullable', 'string', 'max:160'],
            'carrier_reference' => ['nullable', 'string', 'max:160'], 'delivery_evidence' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'between:1,100'], 'lines.*.sales_order_line_id' => ['nullable', 'integer', 'exists:sales_order_lines,id'],
            'lines.*.sales_invoice_line_id' => ['nullable', 'integer', 'exists:sales_invoice_lines,id'],
            'lines.*.item_variant_id' => ['nullable', 'integer', 'exists:item_variants,id'], 'lines.*.quantity' => ['nullable', 'decimal:0,6'],
            'lines.*.serial_holding_ids' => ['sometimes', 'array'], 'lines.*.serial_holding_ids.*' => ['integer', 'distinct'],
        ]);
        $locationId = (int) ($data['location_id'] ?? 0);
        if (! empty($data['sales_order_id'])) {
            $locationId = (int) $this->order($request->user(), (int) $data['sales_order_id'], PermissionCode::SalesDispatchPost)->location_id;
        } elseif (! empty($data['sales_invoice_id'])) {
            $locationId = (int) DB::table('sales_invoices')->where('id', $data['sales_invoice_id'])->value('location_id');
        }
        $this->assertLocation($request->user(), PermissionCode::SalesDispatchPost, $locationId);
        $data['lines'] = array_values(array_filter($data['lines'], fn (array $line) => ExactMath::parseQuantity((string) ($line['quantity'] ?? '0')) > 0));
        if (! empty($data['sales_invoice_id'])) {
            // Link order lines to the matching line of the chosen invoice so returns can trace what was delivered.
            foreach ($data['lines'] as &$line) {
                if (empty($line['sales_invoice_line_id']) && ! empty($line['sales_order_line_id'])) {
                    $line['sales_invoice_line_id'] = DB::table('sales_invoice_lines')->where('sales_invoice_id', $data['sales_invoice_id'])
                        ->where('sales_order_line_id', $line['sales_order_line_id'])->value('id');
                }
            }
            unset($line);
        }
        if ($data['lines'] === []) {
            return $request->expectsJson() ? response()->json(['message' => 'Enter a quantity to dispatch.', 'errors' => ['lines' => ['Enter a quantity to dispatch.']]], 422)
                : back()->withInput()->withErrors(['business' => 'Enter a quantity to dispatch for at least one line.']);
        }

        return $this->operate($request, fn () => $sales->dispatch($request->user(), $data), 'Dispatch posted and stock issued.',
            fn (int $id) => ['sales_fulfillment_id' => $id], status: 201);
    }

    public function delivery(Request $request, int $fulfillment, SalesService $sales, OperationsAudit $audit): JsonResponse|RedirectResponse
    {
        $record = DB::table('sales_fulfillments')->where('id', $fulfillment)->first();
        abort_if($record === null, 404);
        $this->assertLocation($request->user(), PermissionCode::SalesDispatchPost, (int) $record->location_id);
        $data = $request->validate([
            'outcome' => ['required', 'in:delivered,failed'], 'received_by_name' => ['nullable', 'string', 'max:160'],
            'delivered_at' => ['nullable', 'date'], 'delivery_note' => ['nullable', 'string', 'max:2000'],
            'evidence' => ['nullable', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png'],
        ]);

        return $this->operate($request, function () use ($request, $fulfillment, $sales, $data, $audit) {
            $sales->recordDelivery($request->user(), $fulfillment, $data);
            if ($request->hasFile('evidence')) {
                $file = $request->file('evidence');
                $path = $file->store("sales/fulfillments/{$fulfillment}", ['disk' => 'local']);
                $id = DB::table('sales_fulfillment_attachments')->insertGetId([
                    'sales_fulfillment_id' => $fulfillment, 'disk' => 'local', 'path' => $path,
                    'original_name' => $file->getClientOriginalName(), 'mime_type' => $file->getMimeType() ?? 'application/octet-stream',
                    'bytes' => $file->getSize(), 'uploaded_by' => $request->user()->id, 'created_at' => now(),
                ]);
                $audit->record($request->user()->id, 'SAL', 'delivery_evidence_attached', 'sales_fulfillment', $fulfillment, ['attachment_id' => $id]);
            }
        }, $data['outcome'] === 'delivered' ? 'Delivery confirmed.' : 'Failed delivery recorded.');
    }

    /** Delivery evidence is stored on the private disk and streamed only to authorised staff. */
    public function attachment(Request $request, int $attachment): StreamedResponse
    {
        $record = DB::table('sales_fulfillment_attachments as file')->join('sales_fulfillments as fulfillment', 'fulfillment.id', '=', 'file.sales_fulfillment_id')
            ->where('file.id', $attachment)->first(['file.*', 'fulfillment.location_id']);
        abort_if($record === null, 404);
        $this->assertLocation($request->user(), PermissionCode::SalesView, (int) $record->location_id);

        return Storage::disk($record->disk)->download($record->path, $record->original_name);
    }

    public function cancel(Request $request, int $order, SalesService $sales): JsonResponse|RedirectResponse
    {
        $this->order($request->user(), $order, PermissionCode::SalesOrdersManage);
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        return $this->operate($request, fn () => $sales->cancelOutstanding($request->user(), $order, $data['reason']), 'Outstanding order quantity cancelled.');
    }

    /** FR-RET-10: void a posted invoice that nothing depends on yet. */
    public function voidInvoice(Request $request, int $invoice, SalesService $sales): JsonResponse|RedirectResponse
    {
        $record = DB::table('sales_invoices')->where('id', $invoice)->first(['id', 'location_id', 'sales_order_id']);
        abort_if($record === null, 404);
        $this->assertLocation($request->user(), PermissionCode::SalesInvoicesVoid, (int) $record->location_id);
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']]);
        $back = $record->sales_order_id === null ? route('sales.invoices.show', $invoice) : route('sales.orders.show', $record->sales_order_id);

        return $this->operate($request, fn () => $sales->voidInvoice($request->user(), $invoice, $data['reason']), 'Invoice voided.', null, $back);
    }

    private function orderData(Request $request): array
    {
        if (! $request->expectsJson()) {
            $request->merge(['lines' => array_values(array_filter((array) $request->input('lines', []),
                fn ($line) => is_array($line) && ! empty($line['item_variant_id'])))]);
        }

        return $request->validate([
            'location_id' => ['required', 'integer', 'exists:locations,id'], 'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'order_date' => ['required', 'date_format:Y-m-d'], 'expected_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:order_date'],
            'customer_reference' => ['nullable', 'string', 'max:120'], 'delivery_details' => ['nullable', 'string', 'max:2000'],
            'shipping_address_id' => ['nullable', 'integer', 'exists:party_addresses,id'], 'collect_on_delivery' => ['sometimes', 'boolean'],
            'lines' => ['required', 'array', 'between:1,100'], 'lines.*.item_variant_id' => ['required', 'integer', 'exists:item_variants,id'],
            'lines.*.quantity' => ['required', 'decimal:0,6', 'gt:0'],
        ], ['lines.required' => 'Add at least one item line.']);
    }

    private function formData(Request $request, ?object $order): array
    {
        $customerId = (int) ($request->old('customer_id') ?? $request->query('customer_id') ?? $order?->customer_id ?? 0);
        $customers = DB::table('customers as customer')->join('parties as party', 'party.id', '=', 'customer.party_id')
            ->where('customer.active', true)->orderBy('party.display_name')->get(['customer.id', 'customer.party_id', 'customer.account_number', 'party.display_name']);
        $partyId = $customers->firstWhere('id', $customerId)?->party_id;

        return [
            'order' => $order, 'customerId' => $customerId, 'customers' => $customers,
            'locations' => DB::table('locations')->where('active', true)->whereIn('id', $this->visibleLocations($request->user()))->orderBy('name')->get(),
            'addresses' => $partyId === null ? collect() : DB::table('party_addresses')->where('party_id', $partyId)->where('active', true)->orderByDesc('primary')->get(),
            'items' => DB::table('item_variants as variant')->join('items as item', 'item.id', '=', 'variant.item_id')
                ->where('variant.active', true)->where('item.active', true)->orderBy('variant.sku')->get(['variant.id', 'variant.sku', 'item.name']),
            'lines' => $order === null ? collect() : DB::table('sales_order_lines')->where('sales_order_id', $order->id)->orderBy('line_number')->get(),
        ];
    }

    private function order(User $user, int $orderId, PermissionCode $permission): object
    {
        $order = DB::table('sales_orders')->where('id', $orderId)->first();
        abort_if($order === null, 404);
        $this->assertLocation($user, $permission, (int) $order->location_id);

        return $order;
    }

    private function assertLocation(User $user, PermissionCode $permission, int $locationId): void
    {
        abort_unless($this->authorization->allows($user, $permission, $locationId), 403, 'You do not have access to this location.');
    }

    private function visibleLocations(User $user): array
    {
        $all = DB::table('locations')->pluck('id')->map(fn ($id): int => (int) $id)->all();

        return array_values(array_filter($all, fn (int $id): bool => $this->authorization->allows($user, PermissionCode::SalesView, $id)));
    }
}
