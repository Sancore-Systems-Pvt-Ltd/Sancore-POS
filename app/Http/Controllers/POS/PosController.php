<?php

namespace App\Http\Controllers\POS;

use App\Domain\Identity\Enums\PermissionCode;
use App\Domain\Identity\Services\AuthorizationService;
use App\Domain\Inventory\Services\InventoryLedger;
use App\Domain\Parties\Actions\QuickCustomerRegistration;
use App\Domain\Parties\Queries\CustomerDirectory;
use App\Domain\Payments\Services\CustomerFunds;
use App\Domain\POS\Actions\PosService;
use App\Domain\POS\Queries\PosCatalogue;
use App\Domain\Pricing\Services\ExactMath;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class PosController extends Controller
{
    public function __construct(private readonly AuthorizationService $authorization) {}

    public function index(Request $request, InventoryLedger $inventory, PosCatalogue $catalogue): View
    {
        $user = $request->user();
        $registerIds = DB::table('register_staff')->where('user_id', $user->id)->pluck('register_id');
        $registers = DB::table('registers')->whereIn('id', $registerIds)->where('active', true)->orderBy('name')
            ->get(['id', 'name', 'code', 'location_id']);
        $bootstrap = [
            'currency' => DB::table('business_settings')->where('id', 1)->value('currency') ?: 'LKR',
            'registers' => $registers,
            'sessions' => DB::table('cash_sessions')->where('cashier_id', $user->id)->where('status', 'open')
                ->get(['id', 'register_id', 'opened_at', 'opening_cash_minor']),
            'customers' => DB::table('customers as customer')->join('parties as party', 'party.id', '=', 'customer.party_id')
                ->where('customer.active', true)->where('party.active', true)->orderBy('party.display_name')
                ->select(['customer.id', 'party.display_name', 'customer.account_number'])
                ->selectSub(DB::table('party_contacts')->select('value')->whereColumn('party_id', 'party.id')->where('type', 'phone')
                    ->where('active', true)->orderByDesc('primary')->orderBy('id')->limit(1), 'phone')->get(),
            'tenders' => DB::table('tenders')->where('active', true)->where('register_enabled', true)
                ->whereNotNull('payment_account_id')->orderBy('name')->get(['id', 'name', 'type', 'reference_required']),
            'permissions' => $this->permissions($user) + [
                'can_reprint' => $this->authorization->allows($user, PermissionCode::ReceiptsReprint),
                'can_register_customer' => $this->authorization->allows($user, PermissionCode::PosCustomersRegister),
            ],
            'routes' => [
                'quote' => route('pos.quote'), 'complete' => route('pos.complete'), 'carts' => route('pos.carts.index'),
                'hold' => route('pos.carts.hold'), 'completions' => url('/pos/completions'), 'customers' => url('/pos/customers'),
                'credit_notes' => route('pos.credit-notes'), 'receipts' => url('/pos/receipts'), 'sessions' => route('sessions.index'),
                'approvals' => route('approvals.index'), 'items' => route('pos.items'),
                'customer_search' => route('pos.customers.search'), 'customer_register' => route('pos.customers.register'),
                'customer_pages' => url('/customers'),
            ],
            'categories' => $catalogue->categories(),
            'items' => DB::table('item_variants as variant')->join('items as item', 'item.id', '=', 'variant.item_id')
                ->where('variant.active', true)->where('item.active', true)->where('item.type', 'goods')
                ->orderBy('variant.sku')->get(['variant.id', 'variant.sku', 'variant.tracking_mode', 'variant.sales_price_minor', 'item.name'])
                ->map(function ($item) use ($registers, $inventory) {
                    $item->identifiers = DB::table('item_identifiers')->where('item_variant_id', $item->id)->where('active', true)->pluck('value')->all();
                    $item->availability = $registers->mapWithKeys(fn ($register): array => [
                        $register->id => ExactMath::formatQuantity($inventory->available((int) $register->location_id, (int) $item->id)),
                    ])->all();
                    $item->serials = DB::table('stock_serial_holdings')->where('item_variant_id', $item->id)->where('active', true)
                        ->where('condition', 'sellable')->whereIn('location_id', $registers->pluck('location_id'))->get(['id', 'location_id', 'serial']);

                    return $item;
                }),
        ];

        return view('pos.index', compact('bootstrap'));
    }

    /** Item picker and live search, priced and stocked for the chosen register's location. */
    public function items(Request $request, PosCatalogue $catalogue): JsonResponse
    {
        $data = $request->validate([
            'register_id' => ['required', 'integer'],
            'q' => ['sometimes', 'nullable', 'string', 'max:120'],
            'category_id' => ['sometimes', 'nullable', 'integer', 'exists:categories,id'],
            'in_stock' => ['sometimes', 'boolean'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.PosCatalogue::MAX_LIMIT],
        ]);
        $register = DB::table('registers as register')
            ->join('register_staff as staff', 'staff.register_id', '=', 'register.id')
            ->where('register.id', $data['register_id'])->where('staff.user_id', $request->user()->id)
            ->where('register.active', true)->first(['register.id', 'register.location_id']);
        abort_if($register === null, 404);

        $result = $catalogue->search($register, (string) ($data['q'] ?? ''), isset($data['category_id']) ? (int) $data['category_id'] : null,
            (bool) ($data['in_stock'] ?? false), (int) ($data['limit'] ?? 24));

        return response()->json(['data' => $result['items'], 'meta' => ['has_more' => $result['has_more']]]);
    }

    public function carts(Request $request, PosService $pos): JsonResponse
    {
        $registerId = $request->integer('register_id') ?: null;

        return response()->json(['data' => $pos->heldCarts($request->user(), $registerId)]);
    }

    public function hold(Request $request, PosService $pos): JsonResponse
    {
        $data = $this->cart($request) + $request->validate(['cart_key' => ['sometimes', 'nullable', 'uuid']]);

        return response()->json(['data' => ['cart_id' => $pos->hold($request->user(), $data, $this->permissions($request->user()))]], 201);
    }

    public function recall(Request $request, int $cart, PosService $pos): JsonResponse
    {
        return response()->json(['data' => $pos->recall($request->user(), $cart, $this->permissions($request->user()))]);
    }

    public function discard(Request $request, int $cart, PosService $pos): JsonResponse
    {
        $pos->discard($request->user(), $cart);

        return response()->json(['message' => 'Held cart discarded.']);
    }

    public function quote(Request $request, PosService $pos): JsonResponse
    {
        $data = $this->cart($request) + $request->validate($this->approvalRules());
        $this->assertRegister($request->user(), (int) $data['register_id']);

        return response()->json(['data' => $pos->quote($request->user(), $data, $this->permissions($request->user()))]);
    }

    public function complete(Request $request, PosService $pos): JsonResponse
    {
        $data = $this->cart($request) + $request->validate([
            'request_key' => ['required', 'uuid'], 'cash_session_id' => ['required', 'integer', 'exists:cash_sessions,id'],
            'held_cart_id' => ['sometimes', 'nullable', 'integer', 'exists:held_carts,id'],
            'expected_payable_minor' => ['sometimes', 'integer', 'min:0'],
            'credit_minor' => ['sometimes', 'integer', 'min:0'],
            'credit_approval_id' => ['sometimes', 'nullable', 'integer', 'exists:approvals,id'],
            'tenders' => ['sometimes', 'array', 'max:8'],
            'tenders.*.tender_id' => ['required', 'integer', 'exists:tenders,id'],
            'tenders.*.amount_minor' => ['required', 'integer', 'min:1'],
            'tenders.*.tendered_minor' => ['sometimes', 'integer', 'min:1'],
            'tenders.*.external_reference' => ['sometimes', 'nullable', 'string', 'max:160'],
            'advance_applications' => ['sometimes', 'array', 'max:10'],
            'advance_applications.*.customer_payment_id' => ['required', 'integer', 'distinct', 'exists:customer_payments,id'],
            'advance_applications.*.amount_minor' => ['required', 'integer', 'min:1'],
            'credit_note_applications' => ['sometimes', 'array', 'max:10'],
            'credit_note_applications.*.credit_note_id' => ['required', 'integer', 'distinct', 'exists:credit_notes,id'],
            'credit_note_applications.*.amount_minor' => ['required', 'integer', 'min:1'],
            'exchange_return_id' => ['sometimes', 'nullable', 'integer', 'exists:customer_returns,id'],
        ] + $this->approvalRules());
        $this->assertRegister($request->user(), (int) $data['register_id']);

        return response()->json(['data' => $pos->complete($request->user(), $data, $this->permissions($request->user()))]);
    }

    public function completion(Request $request, string $key, PosService $pos): JsonResponse
    {
        $status = $pos->completionStatus($request->user(), $key);

        return response()->json(['data' => $status === null ? ['status' => 'not_found'] : ['status' => 'completed'] + $status]);
    }

    /** Live customer lookup by name, account number or mobile number. */
    public function searchCustomers(Request $request, CustomerDirectory $directory): JsonResponse
    {
        $term = (string) ($request->validate(['q' => ['sometimes', 'nullable', 'string', 'max:120']])['q'] ?? '');

        return response()->json(['data' => $directory->search($term, 8)->map(fn ($customer): array => $this->customerSummary($customer))]);
    }

    /** Registers a walk-in customer with a name and mobile number so the receipt carries both. */
    public function registerCustomer(Request $request, QuickCustomerRegistration $registration): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:160'],
            'phone' => ['required', 'string', 'max:30', 'regex:/^[0-9+()\-\s]+$/'],
            'email' => ['sometimes', 'nullable', 'email', 'max:190'],
        ], ['phone.regex' => 'Use only digits, spaces, +, - or brackets in the mobile number.']);

        return response()->json(['data' => $this->customerSummary($registration->register($request->user(), $data))], 201);
    }

    private function customerSummary(object $customer): array
    {
        return [
            'id' => (int) $customer->id, 'display_name' => $customer->display_name, 'account_number' => $customer->account_number,
            'phone' => $customer->phone, 'email' => $customer->email, 'purchase_count' => (int) $customer->purchase_count,
            'last_purchase_at' => $customer->last_purchase_at, 'history_url' => route('customers.show', $customer->id),
        ];
    }

    public function customerFunds(Request $request, int $customer, CustomerFunds $funds): JsonResponse
    {
        abort_unless(DB::table('customers')->where('id', $customer)->where('active', true)->exists(), 404);

        return response()->json(['data' => $funds->forCustomer($customer)]);
    }

    /** Credit-note lookup by number so walk-in store credit can be used at the counter. */
    public function creditNote(Request $request, CustomerFunds $funds): JsonResponse
    {
        $number = trim((string) $request->validate(['number' => ['required', 'string', 'max:40']])['number']);
        $credit = DB::table('credit_notes')->where('number', $number)->where('status', 'posted')->first(['id', 'number', 'customer_id', 'amount_minor']);
        if ($credit === null) {
            throw new BusinessRuleException('No posted credit note has that number.', 'credit_note_not_found');
        }
        $customerId = $request->integer('customer_id') ?: null;
        if ($credit->customer_id !== null && (int) $credit->customer_id !== $customerId) {
            throw new BusinessRuleException('This credit note belongs to another customer. Select that customer first.', 'credit_customer_mismatch');
        }

        return response()->json(['data' => ['id' => (int) $credit->id, 'number' => $credit->number,
            'customer_id' => $credit->customer_id, 'available_minor' => $funds->creditAvailable((int) $credit->id)]]);
    }

    public function receipt(Request $request, int $invoice, PosService $pos): View|JsonResponse
    {
        $this->assertReceiptScope($request->user(), $invoice);
        $receipt = $pos->receipt($invoice) + [
            'canReprint' => $this->authorization->allows($request->user(), PermissionCode::ReceiptsReprint),
            'autoPrint' => $request->boolean('print'),
        ];
        if ($request->expectsJson()) {
            return response()->json(['data' => $receipt]);
        }

        return view('pos.receipt', $receipt);
    }

    public function print(Request $request, int $invoice, PosService $pos): JsonResponse|RedirectResponse
    {
        $this->assertReceiptScope($request->user(), $invoice);
        $data = $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:240']]);
        $canReprint = $this->authorization->allows($request->user(), PermissionCode::ReceiptsReprint);
        try {
            $result = $pos->recordPrint($request->user(), $invoice, $data['reason'] ?? null, $canReprint);
        } catch (BusinessRuleException $exception) {
            if ($request->expectsJson()) {
                throw $exception;
            }

            return back()->withInput()->withErrors(['business' => $exception->getMessage()]);
        }
        if ($request->expectsJson()) {
            return response()->json(['data' => $result], 201);
        }

        return redirect()->route('pos.receipts.show', ['invoice' => $invoice, 'print' => 1])
            ->with('status', $result['kind'] === 'original' ? 'Receipt sent to the printer.' : 'Reprint recorded as copy '.$result['copy_number'].'.');
    }

    private function permissions(User $user): array
    {
        return [
            'allow_override' => $this->authorization->allows($user, PermissionCode::PricesOverride),
            'allow_discount' => $this->authorization->allows($user, PermissionCode::DiscountsApply),
            'allow_charge' => $this->authorization->allows($user, PermissionCode::ChargesApply),
            'allow_credit' => $this->authorization->allows($user, PermissionCode::CreditSalesPost),
        ];
    }

    private function assertRegister(User $user, int $registerId): void
    {
        if (! DB::table('register_staff')->where('user_id', $user->id)->where('register_id', $registerId)->exists()) {
            throw new BusinessRuleException('You are not assigned to this register.', 'register_not_assigned');
        }
    }

    /** Receipts are visible to staff of the selling register, or to auditors and store supervisors at that location. */
    private function assertReceiptScope(User $user, int $invoiceId): void
    {
        $invoice = DB::table('sales_invoices')->where('id', $invoiceId)->first(['register_id', 'location_id']);
        abort_if($invoice === null, 404);
        $allowed = ($invoice->register_id !== null && DB::table('register_staff')->where('user_id', $user->id)->where('register_id', $invoice->register_id)->exists())
            || $this->authorization->allows($user, PermissionCode::AuditView)
            || $this->authorization->allows($user, PermissionCode::SessionsReconcile, (int) $invoice->location_id);
        abort_unless($allowed, 403);
    }

    private function approvalRules(): array
    {
        return [
            'lines.*.override_approval_id' => ['sometimes', 'nullable', 'integer', 'exists:approvals,id'],
            'lines.*.override_reason' => ['required_with:lines.*.override_unit_price_minor', 'nullable', 'string', 'max:240'],
            'discount_approval_id' => ['sometimes', 'nullable', 'integer', 'exists:approvals,id'],
        ];
    }

    private function cart(Request $request): array
    {
        return $request->validate([
            'register_id' => ['required', 'integer', 'exists:registers,id'],
            'customer_id' => ['sometimes', 'nullable', 'integer', 'exists:customers,id'],
            'lines' => ['required', 'array', 'between:1,100'],
            'lines.*.item_variant_id' => ['required', 'integer', 'exists:item_variants,id'],
            'lines.*.quantity' => ['required', 'decimal:0,6'],
            'lines.*.serial_holding_ids' => ['sometimes', 'array'],
            'lines.*.serial_holding_ids.*' => ['integer', 'distinct', 'exists:stock_serial_holdings,id'],
            'lines.*.override_unit_price_minor' => ['sometimes', 'integer', 'min:0'],
            'lines.*.override_reason' => ['sometimes', 'nullable', 'string', 'max:240'],
            'lines.*.override_approval_id' => ['sometimes', 'nullable', 'integer'],
            'lines.*.line_discount' => ['sometimes', 'nullable', 'array'],
            'document_discount' => ['sometimes', 'nullable', 'array'],
        ]);
    }
}
