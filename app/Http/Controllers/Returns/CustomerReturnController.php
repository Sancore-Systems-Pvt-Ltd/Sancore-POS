<?php

namespace App\Http\Controllers\Returns;

use App\Domain\Identity\Enums\PermissionCode;
use App\Domain\Identity\Services\AuthorizationService;
use App\Domain\Payments\Services\CustomerFunds;
use App\Domain\Returns\Actions\CustomerReturnService;
use App\Http\Controllers\Concerns\HandlesOperations;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class CustomerReturnController extends Controller
{
    use HandlesOperations;

    public function index(Request $request, AuthorizationService $authorization): View
    {
        $returns = DB::table('customer_returns as return')->join('sales_invoices as invoice', 'invoice.id', '=', 'return.sales_invoice_id')
            ->leftJoin('customers as customer', 'customer.id', '=', 'return.customer_id')
            ->leftJoin('parties as party', 'party.id', '=', 'customer.party_id')
            ->when($request->filled('invoice'), fn ($query) => $query->where('invoice.number', 'like', '%'.trim((string) $request->input('invoice')).'%'))
            ->when($request->filled('customer_id'), fn ($query) => $query->where('return.customer_id', $request->integer('customer_id')))
            ->latest('return.id')->limit(200)
            ->get(['return.*', 'invoice.number as invoice_number', 'invoice.location_id', 'party.display_name as customer_name'])
            ->filter(fn ($return) => $authorization->allows($request->user(), PermissionCode::ReturnsView, (int) $return->location_id))->values();
        $invoices = DB::table('sales_invoices as invoice')->leftJoin('customers as customer', 'customer.id', '=', 'invoice.customer_id')
            ->leftJoin('parties as party', 'party.id', '=', 'customer.party_id')->where('invoice.status', 'posted')
            ->when($request->filled('find'), function ($query) use ($request) {
                $find = '%'.trim((string) $request->input('find')).'%';
                $query->where(fn ($q) => $q->where('invoice.number', 'like', $find)->orWhere('party.display_name', 'like', $find)->orWhere('customer.account_number', 'like', $find));
            })->latest('invoice.id')->limit($request->filled('find') ? 50 : 10)
            ->get(['invoice.id', 'invoice.number', 'invoice.invoice_date', 'invoice.total_minor', 'invoice.currency', 'invoice.location_id', 'party.display_name as customer_name'])
            ->filter(fn ($invoice) => $authorization->allows($request->user(), PermissionCode::ReturnsView, (int) $invoice->location_id))->values();

        return view('returns.index', ['returns' => $returns, 'invoices' => $invoices, 'customers' => $this->customers()]);
    }

    public function create(Request $request, CustomerReturnService $returns, AuthorizationService $authorization): View
    {
        $invoiceId = $request->integer('invoice_id');
        abort_if($invoiceId < 1, 404);
        $this->authorizeInvoice($request, $invoiceId, PermissionCode::ReturnsManage, $authorization);

        return view('returns.create', $returns->invoiceEligibility($invoiceId));
    }

    public function show(Request $request, int $return, CustomerFunds $funds, AuthorizationService $authorization): View
    {
        $record = $this->authorizeReturn($request, $return, PermissionCode::ReturnsView, $authorization);
        $record->invoice = DB::table('sales_invoices')->where('id', $record->sales_invoice_id)->first();
        $record->customer_name = $record->customer_id === null ? 'Walk-in customer' : DB::table('customers as customer')
            ->join('parties as party', 'party.id', '=', 'customer.party_id')->where('customer.id', $record->customer_id)->value('party.display_name');
        $lines = DB::table('customer_return_lines as line')->join('sales_invoice_lines as invoice_line', 'invoice_line.id', '=', 'line.sales_invoice_line_id')
            ->join('item_variants as variant', 'variant.id', '=', 'invoice_line.item_variant_id')->where('line.customer_return_id', $return)
            ->orderBy('invoice_line.line_number')->get(['line.*', 'invoice_line.description', 'invoice_line.total_minor as invoice_line_total_minor', 'variant.sku', 'variant.tracking_mode']);
        $credit = DB::table('credit_notes')->where('customer_return_id', $return)->first();
        $refunds = $credit === null ? collect() : DB::table('customer_refunds as refund')->join('tenders as tender', 'tender.id', '=', 'refund.tender_id')
            ->where('refund.credit_note_id', $credit->id)->orderBy('refund.id')->get(['refund.*', 'tender.name as tender_name']);

        return view('returns.show', [
            'return' => $record, 'lines' => $lines, 'credit' => $credit, 'refunds' => $refunds,
            'creditAvailable' => $credit === null ? 0 : $funds->creditAvailable((int) $credit->id),
            'tenders' => DB::table('tenders')->where('active', true)->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request, CustomerReturnService $returns, AuthorizationService $authorization): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'sales_invoice_id' => ['required', 'integer', 'exists:sales_invoices,id'], 'reason' => ['required', 'string', 'max:1000'],
            'lines' => ['required', 'array', 'between:1,100'], 'lines.*.sales_invoice_line_id' => ['required', 'integer', 'distinct', 'exists:sales_invoice_lines,id'],
            'lines.*.quantity' => ['required', 'decimal:0,6'], 'lines.*.serial_holding_ids' => ['sometimes', 'array'],
            'lines.*.serial_holding_ids.*' => ['integer', 'distinct', 'exists:stock_serial_holdings,id'],
        ]);
        $this->authorizeInvoice($request, (int) $data['sales_invoice_id'], PermissionCode::ReturnsManage, $authorization);

        return $this->operate($request, fn () => $returns->request($request->user(), (int) $data['sales_invoice_id'], $data['reason'], $data['lines']),
            'Return requested.', fn (int $id) => ['customer_return_id' => $id], fn (int $id) => route('returns.show', $id), 201);
    }

    public function approve(Request $request, int $return, CustomerReturnService $returns, AuthorizationService $authorization): JsonResponse|RedirectResponse
    {
        $this->authorizeReturn($request, $return, PermissionCode::ReturnsApprove, $authorization);

        return $this->operate($request, fn () => $returns->approve($request->user(), $return), 'Return approved.', redirect: route('returns.show', $return));
    }

    public function void(Request $request, int $return, CustomerReturnService $returns, AuthorizationService $authorization): JsonResponse|RedirectResponse
    {
        $this->authorizeReturn($request, $return, PermissionCode::ReturnsManage, $authorization);
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        return $this->operate($request, fn () => $returns->void($request->user(), $return, $data['reason']),
            'Return voided.', redirect: route('returns.show', $return));
    }

    public function receive(Request $request, int $return, CustomerReturnService $returns, AuthorizationService $authorization): JsonResponse|RedirectResponse
    {
        $this->authorizeReturn($request, $return, PermissionCode::ReturnsReceive, $authorization);
        $data = $request->validate([
            'posting_key' => ['required', 'uuid'], 'lines' => ['required', 'array', 'between:1,100'],
            'lines.*.customer_return_line_id' => ['required', 'integer', 'distinct', 'exists:customer_return_lines,id'],
            'lines.*.sellable_quantity' => ['sometimes', 'decimal:0,6'], 'lines.*.damaged_quantity' => ['sometimes', 'decimal:0,6'],
            'lines.*.rejected_quantity' => ['sometimes', 'decimal:0,6'], 'lines.*.sellable_serial_holding_ids' => ['sometimes', 'array'],
            'lines.*.damaged_serial_holding_ids' => ['sometimes', 'array'],
            'lines.*.sellable_serial_holding_ids.*' => ['integer', 'distinct', 'exists:stock_serial_holdings,id'],
            'lines.*.damaged_serial_holding_ids.*' => ['integer', 'distinct', 'exists:stock_serial_holdings,id'],
        ]);

        return $this->operate($request, fn () => $returns->receiveAndCredit($request->user(), $return, $data['lines'], $data['posting_key']),
            'Return received and credit posted.', fn (int $id) => ['credit_note_id' => $id], route('returns.show', $return), 201);
    }

    public function refund(Request $request, int $credit, CustomerReturnService $returns, AuthorizationService $authorization): JsonResponse|RedirectResponse
    {
        $this->mergeMinorAmounts($request, ['amount' => 'amount_minor']);
        $this->authorizeCredit($request, $credit, PermissionCode::RefundsProcess, $authorization);
        $data = $request->validate([
            'posting_key' => ['required', 'uuid'], 'tender_id' => ['required', 'integer', 'exists:tenders,id'],
            'amount_minor' => ['required', 'integer', 'min:1'], 'status' => ['sometimes', 'in:pending,confirmed,failed'],
            'reference' => ['nullable', 'string', 'max:160'], 'approval_id' => ['nullable', 'integer', 'exists:approvals,id'],
        ]);

        return $this->operate($request, fn () => $returns->refund($request->user(), $credit, $data), 'Refund recorded.',
            fn (int $id) => ['refund_id' => $id], back()->getTargetUrl(), 201);
    }

    public function refundStatus(Request $request, int $refund, CustomerReturnService $returns, AuthorizationService $authorization): JsonResponse|RedirectResponse
    {
        $credit = (int) DB::table('customer_refunds')->where('id', $refund)->value('credit_note_id');
        abort_if($credit < 1, 404);
        $this->authorizeCredit($request, $credit, PermissionCode::RefundsProcess, $authorization);
        $data = $request->validate(['status' => ['required', 'in:confirmed,failed']]);

        return $this->operate($request, fn () => $returns->updateRefundStatus($request->user(), $refund, $data['status']),
            'Refund status updated.');
    }

    public function financialCredit(Request $request, CustomerReturnService $returns, AuthorizationService $authorization): JsonResponse|RedirectResponse
    {
        $this->mergeMinorAmounts($request, ['amount' => 'amount_minor']);
        $data = $request->validate([
            'posting_key' => ['required', 'uuid'], 'sales_invoice_id' => ['required', 'integer', 'exists:sales_invoices,id'],
            'amount_minor' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:1000'],
            'approval_id' => ['required', 'integer', 'exists:approvals,id'],
        ]);
        $this->authorizeInvoice($request, (int) $data['sales_invoice_id'], PermissionCode::CreditsPost, $authorization);

        return $this->operate($request, fn () => $returns->financialCredit($request->user(), (int) $data['sales_invoice_id'], (int) $data['amount_minor'], $data['reason'], (int) $data['approval_id'], $data['posting_key']),
            'Financial-only credit posted.', fn (int $id) => ['credit_note_id' => $id], route('returns.index'), 201);
    }

    public function exchange(Request $request, int $return, CustomerReturnService $returns, AuthorizationService $authorization): JsonResponse|RedirectResponse
    {
        $this->authorizeReturn($request, $return, PermissionCode::ReturnsManage, $authorization);
        $data = $request->validate(['replacement_invoice_id' => ['required', 'integer', 'exists:sales_invoices,id']]);
        $this->authorizeInvoice($request, (int) $data['replacement_invoice_id'], PermissionCode::ReturnsManage, $authorization);

        return $this->operate($request, fn () => $returns->linkExchange($request->user(), $return, (int) $data['replacement_invoice_id']),
            'Exchange linked.', fn (int $id) => ['exchange_id' => $id], route('returns.show', $return), 201);
    }

    private function authorizeInvoice(Request $request, int $invoiceId, PermissionCode $permission, AuthorizationService $authorization): object
    {
        $invoice = DB::table('sales_invoices')->where('id', $invoiceId)->first();
        abort_if($invoice === null, 404);
        abort_unless($authorization->allows($request->user(), $permission, (int) $invoice->location_id), 403);

        return $invoice;
    }

    private function authorizeReturn(Request $request, int $returnId, PermissionCode $permission, AuthorizationService $authorization): object
    {
        $return = DB::table('customer_returns as return')->join('sales_invoices as invoice', 'invoice.id', '=', 'return.sales_invoice_id')
            ->where('return.id', $returnId)->select('return.*', 'invoice.location_id')->first();
        abort_if($return === null, 404);
        abort_unless($authorization->allows($request->user(), $permission, (int) $return->location_id), 403);

        return $return;
    }

    private function authorizeCredit(Request $request, int $creditId, PermissionCode $permission, AuthorizationService $authorization): object
    {
        $credit = DB::table('credit_notes as credit')->join('sales_invoices as invoice', 'invoice.id', '=', 'credit.sales_invoice_id')
            ->where('credit.id', $creditId)->select('credit.*', 'invoice.location_id')->first();
        abort_if($credit === null, 404);
        abort_unless($authorization->allows($request->user(), $permission, (int) $credit->location_id), 403);

        return $credit;
    }

    private function customers(): Collection
    {
        return DB::table('customers as customer')->join('parties as party', 'party.id', '=', 'customer.party_id')
            ->orderBy('party.display_name')->get(['customer.id', 'customer.account_number', 'party.display_name']);
    }
}
