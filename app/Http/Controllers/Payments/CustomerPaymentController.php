<?php

namespace App\Http\Controllers\Payments;

use App\Domain\Identity\Enums\PermissionCode;
use App\Domain\Identity\Services\AuthorizationService;
use App\Domain\Payments\Actions\CustomerPaymentService;
use App\Domain\Payments\Services\CustomerFunds;
use App\Http\Controllers\Concerns\HandlesOperations;
use App\Http\Controllers\Controller;
use App\Shared\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class CustomerPaymentController extends Controller
{
    use HandlesOperations;

    public function index(Request $request, CustomerFunds $funds, AuthorizationService $authorization): View
    {
        $query = DB::table('customer_payments as payment')
            ->join('customers as customer', 'customer.id', '=', 'payment.customer_id')
            ->join('parties as party', 'party.id', '=', 'customer.party_id')
            ->join('tenders as tender', 'tender.id', '=', 'payment.tender_id')
            ->leftJoin('customer_receivable_entries as entry', 'entry.id', '=', 'payment.receivable_entry_id')
            ->select('payment.*', 'party.display_name as customer_name', 'customer.account_number', 'tender.name as tender_name', 'entry.effective_date');

        if ($request->filled('customer_id')) {
            $query->where('payment.customer_id', $request->integer('customer_id'));
        }
        if ($request->filled('tender_id')) {
            $query->where('payment.tender_id', $request->integer('tender_id'));
        }
        if ($request->filled('reference')) {
            $reference = '%'.addcslashes(trim((string) $request->input('reference')), '%_').'%';
            $query->where(fn ($q) => $q->where('payment.number', 'like', $reference)->orWhere('payment.external_reference', 'like', $reference));
        }
        if ($request->filled('status')) {
            $query->where('payment.status', $request->input('status'));
        }

        $payments = $query->latest('payment.id')->limit(200)->get()
            ->filter(fn ($payment) => $authorization->allows(
                $request->user(), PermissionCode::PaymentsView,
                $payment->location_id === null ? null : (int) $payment->location_id,
            ))
            ->map(function ($payment) use ($funds) {
                $payment->available_minor = $payment->status === 'recorded' ? $funds->paymentAvailable((int) $payment->id) : 0;
                $payment->allocated_minor = (int) DB::table('customer_payment_allocations')
                    ->where('customer_payment_id', $payment->id)->whereNull('reversed_at')->sum('amount_minor');

                return $payment;
            })->values();

        return view('payments.index', [
            'payments' => $payments,
            'customers' => $this->customers(),
            'tenders' => DB::table('tenders')->where('active', true)->orderBy('name')->get(),
        ]);
    }

    public function create(Request $request, CustomerFunds $funds, AuthorizationService $authorization): View
    {
        $customerId = $request->integer('customer_id') ?: null;
        $invoices = collect();
        if ($customerId !== null) {
            $invoices = DB::table('sales_invoices')->where('customer_id', $customerId)->where('status', 'posted')
                ->whereNotNull('receivable_entry_id')->orderByRaw('due_date IS NULL')->orderBy('due_date')->orderBy('invoice_date')->orderBy('id')->get()
                ->filter(fn ($invoice) => $authorization->allows($request->user(), PermissionCode::PaymentsView, (int) $invoice->location_id))
                ->map(function ($invoice) use ($funds) {
                    $invoice->outstanding_minor = $funds->invoiceOutstanding($invoice);

                    return $invoice;
                })->filter(fn ($invoice) => $invoice->outstanding_minor > 0)->values();
        }

        $locations = DB::table('locations')->where('active', true)->orderBy('name')->get()
            ->filter(fn ($location) => $authorization->allows($request->user(), PermissionCode::CustomerPaymentsCreate, (int) $location->id))->values();
        $sessions = DB::table('cash_sessions as session')->join('registers as register', 'register.id', '=', 'session.register_id')
            ->where('session.cashier_id', $request->user()->id)->where('session.status', 'open')
            ->get(['session.id', 'session.register_id', 'register.location_id', 'register.name as register_name']);

        return view('payments.create', [
            'customers' => $this->customers(), 'customerId' => $customerId, 'invoices' => $invoices,
            'tenders' => DB::table('tenders')->where('active', true)->orderBy('name')->get(),
            'locations' => $locations, 'sessions' => $sessions,
        ]);
    }

    public function show(Request $request, int $payment, CustomerFunds $funds, AuthorizationService $authorization): View
    {
        $record = DB::table('customer_payments as payment')
            ->join('customers as customer', 'customer.id', '=', 'payment.customer_id')
            ->join('parties as party', 'party.id', '=', 'customer.party_id')
            ->join('tenders as tender', 'tender.id', '=', 'payment.tender_id')
            ->leftJoin('customer_receivable_entries as entry', 'entry.id', '=', 'payment.receivable_entry_id')
            ->where('payment.id', $payment)
            ->select('payment.*', 'party.display_name as customer_name', 'customer.account_number', 'tender.name as tender_name', 'tender.type as tender_type', 'entry.effective_date')
            ->first();
        abort_if($record === null, 404);
        abort_unless($authorization->allows($request->user(), PermissionCode::PaymentsView, $record->location_id === null ? null : (int) $record->location_id), 403);

        $allocations = DB::table('customer_payment_allocations as allocation')
            ->join('sales_invoices as invoice', 'invoice.id', '=', 'allocation.sales_invoice_id')
            ->leftJoin('users as reverser', 'reverser.id', '=', 'allocation.reversed_by')
            ->where('allocation.customer_payment_id', $payment)->orderBy('allocation.id')
            ->get(['allocation.*', 'invoice.number as invoice_number', 'invoice.total_minor as invoice_total_minor', 'reverser.name as reversed_by_name']);
        $openInvoices = DB::table('sales_invoices')->where('customer_id', $record->customer_id)->where('status', 'posted')
            ->whereNotNull('receivable_entry_id')->orderByRaw('due_date IS NULL')->orderBy('due_date')->orderBy('invoice_date')->orderBy('id')->get()
            ->map(function ($invoice) use ($funds) {
                $invoice->outstanding_minor = $funds->invoiceOutstanding($invoice);

                return $invoice;
            })->filter(fn ($invoice) => $invoice->outstanding_minor > 0)->values();

        return view('payments.show', [
            'payment' => $record, 'allocations' => $allocations, 'openInvoices' => $openInvoices,
            'availableMinor' => $funds->paymentAvailable($payment),
        ]);
    }

    public function store(Request $request, CustomerPaymentService $payments, AuthorizationService $authorization): JsonResponse|RedirectResponse
    {
        $this->mergeMinorAmounts($request, ['amount' => 'amount_minor']);
        $allocations = $request->input('allocations', []);
        foreach ($allocations as $index => $allocation) {
            if (! empty($allocation['amount']) && empty($allocation['amount_minor'])) {
                $allocations[$index]['amount_minor'] = Money::parse($allocation['amount']) ?? 'invalid amount';
            }
        }
        $request->merge(['allocations' => array_values(array_filter($allocations, fn ($allocation) => ! empty($allocation['amount_minor']) || ! empty($allocation['amount'])))]);
        $data = $request->validate([
            'posting_key' => ['required', 'uuid'], 'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'tender_id' => ['required', 'integer', 'exists:tenders,id'], 'location_id' => ['required', 'integer', 'exists:locations,id'],
            'register_id' => ['nullable', 'integer', 'exists:registers,id'], 'cash_session_id' => ['nullable', 'integer', 'exists:cash_sessions,id'],
            'amount_minor' => ['required', 'integer', 'min:1'], 'external_reference' => ['nullable', 'string', 'max:160'],
            'effective_date' => ['required', 'date_format:Y-m-d'], 'allocations' => ['sometimes', 'array'],
            'allocations.*.invoice_id' => ['required', 'integer', 'distinct', 'exists:sales_invoices,id'],
            'allocations.*.amount_minor' => ['required', 'integer', 'min:1'],
        ]);
        $session = $data['cash_session_id'] ?? null;
        if ($session !== null) {
            $cash = DB::table('cash_sessions')->where('id', $session)->first();
            abort_unless($cash !== null && (int) $cash->cashier_id === $request->user()->id && (int) $cash->register_id === (int) ($data['register_id'] ?? 0), 403);
        }
        abort_unless($authorization->allows($request->user(), PermissionCode::CustomerPaymentsCreate, (int) $data['location_id']), 403);
        if (! empty($data['allocations'])) {
            abort_unless($authorization->allows($request->user(), PermissionCode::CustomerPaymentsAllocate, (int) $data['location_id']), 403);
        }

        return $this->operate($request, fn () => $payments->record($request->user(), $data), 'Customer payment recorded.',
            fn (int $id) => ['customer_payment_id' => $id], fn (int $id) => route('payments.show', $id), 201);
    }

    public function allocate(Request $request, int $payment, CustomerPaymentService $payments, AuthorizationService $authorization): JsonResponse|RedirectResponse
    {
        $this->authorizePayment($request, $payment, PermissionCode::CustomerPaymentsAllocate, $authorization);
        $this->mergeMinorAmounts($request, ['amount' => 'amount_minor']);
        $data = $request->validate(['invoice_id' => ['required', 'integer', 'exists:sales_invoices,id'], 'amount_minor' => ['required', 'integer', 'min:1']]);

        return $this->operate($request, fn () => $payments->allocate($request->user(), $payment, (int) $data['invoice_id'], (int) $data['amount_minor']),
            'Advance applied to invoice.', fn (int $id) => ['allocation_id' => $id], route('payments.show', $payment), 201);
    }

    public function unapply(Request $request, int $allocation, CustomerPaymentService $payments, AuthorizationService $authorization): JsonResponse|RedirectResponse
    {
        $paymentId = (int) DB::table('customer_payment_allocations')->where('id', $allocation)->value('customer_payment_id');
        abort_if($paymentId < 1, 404);
        $this->authorizePayment($request, $paymentId, PermissionCode::CustomerPaymentsAllocate, $authorization);
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        return $this->operate($request, fn () => $payments->unapply($request->user(), $allocation, $data['reason']),
            'Allocation unapplied; the amount is available as an advance again.', redirect: route('payments.show', $paymentId));
    }

    public function reverse(Request $request, int $payment, CustomerPaymentService $payments, AuthorizationService $authorization): JsonResponse|RedirectResponse
    {
        $this->authorizePayment($request, $payment, PermissionCode::CustomerPaymentsReverse, $authorization);
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        return $this->operate($request, fn () => $payments->reverse($request->user(), $payment, $data['reason']),
            'Customer payment reversed.', fn (int $id) => ['reversal_id' => $id], route('payments.show', $payment));
    }

    private function authorizePayment(Request $request, int $paymentId, PermissionCode $permission, AuthorizationService $authorization): object
    {
        $payment = DB::table('customer_payments')->where('id', $paymentId)->first();
        abort_if($payment === null, 404);
        abort_unless($authorization->allows($request->user(), $permission, $payment->location_id === null ? null : (int) $payment->location_id), 403);

        return $payment;
    }

    private function customers(): Collection
    {
        return DB::table('customers as customer')->join('parties as party', 'party.id', '=', 'customer.party_id')
            ->where('customer.active', true)->orderBy('party.display_name')
            ->get(['customer.id', 'customer.account_number', 'party.display_name']);
    }
}
