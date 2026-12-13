<?php

namespace App\Http\Controllers\Parties;

use App\Domain\Identity\Enums\PermissionCode;
use App\Domain\Identity\Services\AuthorizationService;
use App\Domain\Parties\Actions\PartyAnonymizer;
use App\Domain\Parties\Actions\PartyWriter;
use App\Domain\Parties\Services\PartyStatement;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class PartyController extends Controller
{
    public function index(Request $request, AuthorizationService $authorization, PartyStatement $statements): View
    {
        $search = trim((string) $request->query('search', ''));
        $parties = DB::table('parties as party')
            ->when($search !== '', fn ($query) => $query->where(function ($query) use ($search): void {
                $query->where('party.display_name', 'like', '%'.$search.'%')
                    ->orWhereExists(fn ($customer) => $customer->selectRaw('1')->from('customers')
                        ->whereColumn('customers.party_id', 'party.id')->where('customers.account_number', 'like', '%'.$search.'%'))
                    ->orWhereExists(fn ($supplier) => $supplier->selectRaw('1')->from('suppliers')
                        ->whereColumn('suppliers.party_id', 'party.id')->where('suppliers.code', 'like', '%'.$search.'%'))
                    ->orWhereExists(fn ($contact) => $contact->selectRaw('1')->from('party_contacts')
                        ->whereColumn('party_contacts.party_id', 'party.id')->where('party_contacts.value', 'like', '%'.$search.'%'));
            }))
            ->select('party.*')
            ->selectSub(
                DB::table('customers')->selectRaw('GROUP_CONCAT(account_number)')
                    ->whereColumn('customers.party_id', 'party.id'),
                'customer_accounts',
            )
            ->selectSub(
                DB::table('suppliers')->selectRaw('GROUP_CONCAT(code)')
                    ->whereColumn('suppliers.party_id', 'party.id'),
                'supplier_codes',
            )
            ->orderBy('party.display_name')->limit(100)->get();

        $selected = null;
        $receivable = null;
        $payable = null;
        if ($request->integer('party')) {
            $selected = DB::table('parties')->where('id', $request->integer('party'))->first();
            if ($selected !== null) {
                $selected->contacts = DB::table('party_contacts')->where('party_id', $selected->id)->where('active', true)->get();
                $selected->addresses = DB::table('party_addresses')->where('party_id', $selected->id)->where('active', true)->get();
                $selected->customers = DB::table('customers')->where('party_id', $selected->id)->get();
                $selected->suppliers = DB::table('suppliers')->where('party_id', $selected->id)->get();
                $asOf = $request->date('as_of')?->toDateString() ?? now()->toDateString();
                if ($authorization->allows($request->user(), PermissionCode::PartiesStatementsView)) {
                    $receivable = $selected->customers->map(fn ($customer) => $statements->receivable($customer->id, $asOf));
                    $payable = $selected->suppliers->map(fn ($supplier) => $statements->payable($supplier->id, $asOf));
                }
            }
        }

        return view('parties.index', [
            'parties' => $parties, 'selected' => $selected,
            'receivableStatements' => $receivable, 'payableStatements' => $payable,
            'priceLists' => DB::table('price_lists')->where('kind', 'customer')->where('active', true)->orderBy('name')->get(),
            'duplicateWarnings' => $authorization->allows($request->user(), PermissionCode::PartiesDuplicatesReview)
                ? DB::table('party_duplicate_warnings as warning')->join('parties as candidate', 'candidate.id', '=', 'warning.candidate_party_id')
                    ->leftJoin('parties as party', 'party.id', '=', 'warning.party_id')->latest('warning.id')->limit(30)
                    ->get(['warning.*', 'party.display_name as party_name', 'candidate.display_name as candidate_name']) : collect(),
            'auditEvents' => $authorization->allows($request->user(), PermissionCode::AuditView)
                ? DB::table('party_audit_events')->latest('id')->limit(30)->get() : collect(),
            'canManageCustomers' => $authorization->allows($request->user(), PermissionCode::PartiesCustomersManage),
            'canManageSuppliers' => $authorization->allows($request->user(), PermissionCode::PartiesSuppliersManage),
            'canManageCredit' => $authorization->allows($request->user(), PermissionCode::PartiesCreditManage),
            'canAssignPrices' => $authorization->allows($request->user(), PermissionCode::PricingPriceListsManage),
        ]);
    }

    public function store(Request $request, PartyWriter $writer): JsonResponse|RedirectResponse
    {
        $data = $request->validate($this->partyRules());
        $id = $writer->create($request->user(), $data);

        return $this->saved($request, 'Party record created.', $id, 201);
    }

    public function status(Request $request, int $party, PartyWriter $writer): JsonResponse|RedirectResponse
    {
        $data = $request->validate(['active' => ['required', 'boolean']]);
        $writer->setStatus($request->user(), $party, (bool) $data['active']);

        return $this->saved($request, $data['active'] ? 'Party activated.' : 'Party deactivated.', $party);
    }

    public function customer(Request $request, int $party, PartyWriter $writer): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'account_number' => ['required', 'string', 'max:40', 'regex:/\A[A-Za-z0-9_-]+\z/', Rule::unique('customers', 'account_number')],
            'terms_days' => ['required', 'integer', 'between:0,3650'],
        ]);
        $id = $writer->addCustomer($request->user(), $party, $data);

        return $this->saved($request, 'Customer account added.', $party, 201, ['customer_id' => $id]);
    }

    public function anonymize(Request $request, int $customer, PartyAnonymizer $anonymizer): JsonResponse|RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $anonymizer->anonymizeCustomer($request->user(), $customer, $data['reason']);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Customer personal data anonymized.', 'customer_id' => $customer]);
        }

        return back()->with('status', 'Customer personal data anonymized.');
    }

    public function supplier(Request $request, int $party, PartyWriter $writer): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:32', 'regex:/\A[A-Za-z0-9_-]+\z/', Rule::unique('suppliers', 'code')],
            'payment_terms_days' => ['required', 'integer', 'between:0,3650'],
            'tax_reference' => ['nullable', 'string', 'max:80'],
        ]);
        $id = $writer->addSupplier($request->user(), $party, $data);

        return $this->saved($request, 'Supplier account added.', $party, 201, ['supplier_id' => $id]);
    }

    public function contact(Request $request, int $party, PartyWriter $writer): JsonResponse|RedirectResponse
    {
        $data = $request->validate($this->contactRules());
        $id = $writer->addContact($request->user(), $party, $data);

        return $this->saved($request, 'Contact added.', $party, 201, ['contact_id' => $id]);
    }

    public function address(Request $request, int $party, PartyWriter $writer): JsonResponse|RedirectResponse
    {
        $data = $request->validate($this->addressRules());
        $id = $writer->addAddress($request->user(), $party, $data);

        return $this->saved($request, 'Address added.', $party, 201, ['address_id' => $id]);
    }

    public function creditPolicy(Request $request, int $customer, PartyWriter $writer): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'eligible' => ['sometimes', 'boolean'], 'credit_limit_minor' => ['required', 'integer', 'between:0,1000000000000'],
            'due_period_days' => ['required', 'integer', 'between:0,3650'], 'on_hold' => ['sometimes', 'boolean'],
            'hold_reason' => ['nullable', 'string', 'max:255', 'required_if:on_hold,1'],
            'effective_from' => ['required', 'date_format:Y-m-d'], 'effective_to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $id = $writer->setCreditPolicy($request->user(), $customer, $data);

        return $this->saved($request, 'Credit policy saved.', (int) DB::table('customers')->where('id', $customer)->value('party_id'), 201, ['policy_id' => $id]);
    }

    public function assignPriceList(Request $request, int $customer, PartyWriter $writer): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'price_list_id' => ['required', 'integer', 'exists:price_lists,id'],
            'effective_from' => ['required', 'date_format:Y-m-d'], 'effective_to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $id = $writer->assignPriceList($request->user(), $customer, $data);

        return $this->saved($request, 'Customer price list assigned.', (int) DB::table('customers')->where('id', $customer)->value('party_id'), 201, ['assignment_id' => $id]);
    }

    public function receivableStatement(Request $request, int $customer, PartyStatement $statements): JsonResponse
    {
        $data = $request->validate(['as_of' => ['required', 'date_format:Y-m-d']]);
        abort_unless(DB::table('customers')->where('id', $customer)->exists(), 404);

        return response()->json(['data' => $statements->receivable($customer, $data['as_of'])]);
    }

    public function payableStatement(Request $request, int $supplier, PartyStatement $statements): JsonResponse
    {
        $data = $request->validate(['as_of' => ['required', 'date_format:Y-m-d']]);
        abort_unless(DB::table('suppliers')->where('id', $supplier)->exists(), 404);

        return response()->json(['data' => $statements->payable($supplier, $data['as_of'])]);
    }

    private function partyRules(): array
    {
        return [
            'type' => ['required', Rule::in(['individual', 'business'])], 'display_name' => ['required', 'string', 'max:160'],
            'legal_name' => ['nullable', 'string', 'max:200'], 'acknowledge_duplicates' => ['sometimes', 'boolean'],
            'contacts' => ['sometimes', 'array', 'max:10'], 'contacts.*.type' => ['required', Rule::in(['email', 'phone', 'other'])],
            'contacts.*.label' => ['nullable', 'string', 'max:50'], 'contacts.*.value' => ['required', 'string', 'max:190'],
            'contacts.*.primary' => ['sometimes', 'boolean'], 'addresses' => ['sometimes', 'array', 'max:10'],
            'addresses.*.type' => ['required', Rule::in(['billing', 'shipping', 'general'])],
            'addresses.*.label' => ['nullable', 'string', 'max:50'], 'addresses.*.line_1' => ['required', 'string', 'max:190'],
            'addresses.*.line_2' => ['nullable', 'string', 'max:190'], 'addresses.*.city' => ['nullable', 'string', 'max:100'],
            'addresses.*.region' => ['nullable', 'string', 'max:100'], 'addresses.*.postal_code' => ['nullable', 'string', 'max:24'],
            'addresses.*.country_code' => ['nullable', 'string', 'size:2'], 'addresses.*.primary' => ['sometimes', 'boolean'],
        ];
    }

    private function contactRules(): array
    {
        return ['type' => ['required', Rule::in(['email', 'phone', 'other'])], 'label' => ['nullable', 'string', 'max:50'],
            'value' => ['required', 'string', 'max:190'], 'primary' => ['sometimes', 'boolean']];
    }

    private function addressRules(): array
    {
        return ['type' => ['required', Rule::in(['billing', 'shipping', 'general'])], 'label' => ['nullable', 'string', 'max:50'],
            'line_1' => ['required', 'string', 'max:190'], 'line_2' => ['nullable', 'string', 'max:190'],
            'city' => ['nullable', 'string', 'max:100'], 'region' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:24'], 'country_code' => ['nullable', 'string', 'size:2'],
            'primary' => ['sometimes', 'boolean']];
    }

    private function saved(Request $request, string $message, int $partyId, int $status = 200, array $extra = []): JsonResponse|RedirectResponse
    {
        return $request->expectsJson()
            ? response()->json(['data' => ['party_id' => $partyId] + $extra], $status)
            : redirect()->route('parties.index', ['party' => $partyId], 303)->with('status', $message);
    }
}
