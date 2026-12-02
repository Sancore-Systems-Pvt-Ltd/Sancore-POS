<?php

namespace App\Organization\Http;

use App\Domain\Identity\Actions\AssignRole;
use App\Domain\Identity\Enums\PermissionCode;
use App\Domain\Identity\Enums\RoleCode;
use App\Domain\Identity\Services\AuthorizationService;
use App\Domain\Pricing\Actions\MaintainDefaultPrice;
use App\Domain\Pricing\Services\PriceResolver;
use App\Organization\AllocateDocumentNumber;
use App\Organization\SetupAudit;
use App\Organization\SetupPosting;
use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class SetupPostingController
{
    public function role(Request $request, AssignRole $assignRole): RedirectResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'enabled' => ['required', 'boolean'],
            'role' => ['sometimes', 'required', 'in:cashier,store_manager'],
        ]);
        $roleName = $data['role'] ?? 'cashier';
        abort_if($roleName === 'store_manager' && ! $request->user()->can('administer-organization'), 403);

        $assignRole->handle($request->user(), (int) $data['user_id'], $roleName, $request->boolean('enabled'));
        SetupAudit::record(
            $request->user()->id,
            $request->boolean('enabled') ? 'granted' : 'revoked',
            'staff_role',
            (int) $data['user_id'],
            ['role' => $roleName],
        );

        return redirect()->route('organization.show', [], 303)->withFragment('setup-readiness')
            ->with('status', 'Staff role updated.');
    }

    public function opening(Request $request, SetupPosting $posting): RedirectResponse
    {
        if (is_string($request->input('sku'))) {
            $request->merge(['sku' => strtoupper($request->input('sku'))]);
        }

        $data = $request->validate([
            'location_id' => ['required', 'integer', 'exists:locations,id'],
            'item_variant_id' => ['nullable', 'integer', 'exists:item_variants,id'],
            'sku' => ['required_without:item_variant_id', 'nullable', 'string', 'regex:/\A[A-Z0-9-]{1,32}\z/'],
            'name' => ['required_without:item_variant_id', 'nullable', 'string', 'max:100'],
            'quantity' => ['required', 'integer', 'between:1,1000000'],
            'unit_cost_minor' => ['required', 'integer', 'between:0,1000000000'],
            'selling_price_minor' => ['sometimes', 'required', 'integer', 'between:1,1000000000'],
        ]);
        $posting->openStock($request->user(), $data);

        return redirect()->route('setup-sales.show', [], 303)->with('status', 'Opening stock posted.');
    }

    public function price(
        Request $request,
        int $stock,
        AuthorizationService $authorization,
        MaintainDefaultPrice $defaultPrice,
    ): RedirectResponse {
        $data = $request->validate(['selling_price_minor' => ['required', 'integer', 'between:1,1000000000']]);
        DB::transaction(function () use ($request, $stock, $data, $authorization, $defaultPrice) {
            $item = DB::table('opening_stock')->where('id', $stock);
            $previous = $item->lockForUpdate()->first(['selling_price_minor', 'location_id', 'item_variant_id']);
            abort_if($previous === null, 404);
            abort_unless(
                $authorization->allows(
                    $request->user(),
                    PermissionCode::OpeningStockPriceEdit,
                    (int) $previous->location_id,
                ),
                403,
            );
            $item->update($data);
            if ($previous->item_variant_id !== null) {
                DB::table('item_variants')->where('id', $previous->item_variant_id)->update([
                    'sales_price_minor' => $data['selling_price_minor'],
                    'updated_at' => now(),
                ]);
                $taxCode = DB::table('item_variants')->where('id', $previous->item_variant_id)->value('tax_code');
                $defaultPrice->syncCurrent(
                    $request->user(),
                    (int) $previous->item_variant_id,
                    (int) $data['selling_price_minor'],
                    $taxCode,
                );
            }
            SetupAudit::record($request->user()->id, 'price_updated', 'opening_stock', $stock, [
                'previous_minor' => $previous->selling_price_minor,
                'new_minor' => (int) $data['selling_price_minor'],
            ]);
        }, 3);

        return redirect()->route('setup-sales.show', [], 303)->withFragment('sample-sale')
            ->with('status', 'Selling price saved.');
    }

    public function show(Request $request, AuthorizationService $authorization, PriceResolver $priceResolver): View
    {
        $admin = $authorization->allows($request->user(), PermissionCode::OrganizationView);
        $globalAccess = $authorization->hasRole($request->user(), RoleCode::Administrator);
        $registers = DB::table('registers')
            ->join('locations', 'locations.id', '=', 'registers.location_id')
            ->where('locations.active', true)->where('registers.active', true)
            ->select('registers.*', 'locations.name as location_name');
        if (! $globalAccess) {
            $registers->join('register_staff', 'register_staff.register_id', '=', 'registers.id')
                ->where('register_staff.user_id', $request->user()->id);
        }
        $registers = $registers->orderBy('registers.name')->get();

        $stock = DB::table('opening_stock')
            ->join('item_variants', 'item_variants.id', '=', 'opening_stock.item_variant_id')
            ->join('items', 'items.id', '=', 'item_variants.item_id')
            ->whereIn('opening_stock.location_id', $registers->pluck('location_id'))
            ->where('opening_stock.available_quantity', '>', 0)
            ->where('item_variants.active', true)->where('items.active', true)
            ->orderBy('opening_stock.sku')
            ->get([
                'opening_stock.id', 'opening_stock.location_id', 'opening_stock.item_variant_id',
                'opening_stock.sku', 'opening_stock.name', 'opening_stock.available_quantity',
            ]);
        foreach ($stock as $row) {
            try {
                $row->selling_price_minor = $priceResolver->resolve((int) $row->item_variant_id, now()->toDateString())->unit_price_minor;
            } catch (BusinessRuleException) {
                $row->selling_price_minor = null;
            }
        }

        return view('organization.setup-sales', [
            'admin' => $admin,
            'registers' => $registers,
            'locations' => $globalAccess
                ? DB::table('locations')->where('active', true)->orderBy('name')->get()
                : DB::table('locations')->join('location_staff', 'location_staff.location_id', '=', 'locations.id')
                    ->where('location_staff.user_id', $request->user()->id)->where('locations.active', true)
                    ->orderBy('locations.name')->get(['locations.*']),
            'catalogueVariants' => DB::table('item_variants')
                ->join('items', 'items.id', '=', 'item_variants.item_id')
                ->where('items.active', true)->where('item_variants.active', true)
                ->where('items.type', 'goods')->where('item_variants.tracking_mode', 'quantity')
                ->orderBy('items.name')->orderBy('item_variants.sku')
                ->get(['item_variants.id', 'item_variants.sku', 'items.name']),
            'stock' => $stock,
            'tenders' => DB::table('tenders')->where('active', true)->orderBy('name')->get(),
            'customers' => DB::table('customers as customer')->join('parties as party', 'party.id', '=', 'customer.party_id')
                ->where('customer.active', true)->where('party.active', true)->orderBy('party.display_name')
                ->get(['customer.id', 'customer.account_number', 'party.display_name']),
            'shippingAddresses' => DB::table('party_addresses as address')->join('customers as customer', 'customer.party_id', '=', 'address.party_id')
                ->where('address.type', 'shipping')->where('address.active', true)
                ->get(['address.id', 'customer.id as customer_id', 'address.line_1', 'address.city']),
            'canPostCredit' => $authorization->allows($request->user(), PermissionCode::CreditSalesPost),
            'requestId' => (string) Str::uuid(),
            'sales' => $admin
                ? DB::table('setup_sales')->whereIn('register_id', $registers->pluck('id'))
                    ->latest('id')->limit(20)->get(['id', 'document_number'])
                : collect(),
            'canOverridePrice' => $authorization->allows($request->user(), PermissionCode::PricesOverride),
            'canApplyDiscounts' => $authorization->allows($request->user(), PermissionCode::DiscountsApply),
            'canApplyCharges' => $authorization->allows($request->user(), PermissionCode::ChargesApply),
            'canApplyTaxExemptions' => $authorization->allows($request->user(), PermissionCode::PricingTaxExemptionsApply),
            'chargeDefinitions' => DB::table('charge_definitions')->where('active', true)->orderBy('name')->get(),
            'taxExemptions' => DB::table('tax_exemptions')->where('active', true)->orderBy('name')->get(),
            'canRequestApproval' => $authorization->allows($request->user(), PermissionCode::ApprovalsRequest),
            'approvedPriceOverrides' => DB::table('approvals')
                ->join('permissions', 'permissions.id', '=', 'approvals.permission_id')
                ->where('approvals.requester_id', $request->user()->id)
                ->where('permissions.code', PermissionCode::PricesOverride->value)
                ->where('approvals.status', 'approved')
                ->whereNull('approvals.consumed_at')
                ->where(fn ($query) => $query->whereNull('approvals.expires_at')->orWhere('approvals.expires_at', '>', now()))
                ->get(['approvals.id', 'approvals.register_id', 'approvals.amount_minor']),
        ]);
    }

    public function store(Request $request, SetupPosting $posting, AllocateDocumentNumber $allocate): RedirectResponse
    {
        if (! $request->has('settlement_type')) {
            $request->merge(['settlement_type' => 'tender']);
        }
        $input = $request->all();
        foreach (['line_discount', 'document_discount'] as $discount) {
            if (array_key_exists($discount, $input) && blank($input[$discount]['method'] ?? null)) {
                unset($input[$discount]);
            }
        }
        $request->replace($input);
        $data = $request->validate([
            'request_id' => ['required', 'uuid'],
            'register_id' => ['required', 'integer'],
            'opening_stock_id' => ['required', 'integer'],
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'settlement_type' => ['required', 'in:tender,credit'],
            'delivery_address_id' => ['nullable', 'integer', 'exists:party_addresses,id'],
            'tender_id' => ['required_if:settlement_type,tender', 'nullable', 'integer'],
            'quantity' => ['required', 'integer', 'between:1,1000000'],
            'unit_price_minor' => ['sometimes', 'required', 'integer', 'between:1,1000000000'],
            'override_price' => ['sometimes', 'boolean'],
            'amount_minor' => ['sometimes', 'required', 'integer', 'between:1,1000000000000000'],
            'approval_id' => ['sometimes', 'nullable', 'integer', 'exists:approvals,id'],
            'override_reason' => ['sometimes', 'nullable', 'string', 'max:255'],
            'tax_exemption_code' => ['sometimes', 'nullable', 'string', 'max:40'],
            'line_discount' => ['sometimes', 'nullable', 'array'],
            'line_discount.method' => ['required_with:line_discount', 'in:amount,percentage'],
            'line_discount.amount_minor' => ['required_if:line_discount.method,amount', 'integer', 'min:0'],
            'line_discount.percentage' => ['required_if:line_discount.method,percentage', 'numeric', 'between:0,100'],
            'document_discount' => ['sometimes', 'nullable', 'array'],
            'document_discount.method' => ['required_with:document_discount', 'in:amount,percentage'],
            'document_discount.amount_minor' => ['required_if:document_discount.method,amount', 'integer', 'min:0'],
            'document_discount.percentage' => ['required_if:document_discount.method,percentage', 'numeric', 'between:0,100'],
            'charges' => ['sometimes', 'array'], 'charges.*' => ['string', 'max:40'],
            'document_charges' => ['sometimes', 'array'], 'document_charges.*' => ['string', 'max:40'],
        ]);
        if ($request->boolean('override_price')) {
            $request->validate(['unit_price_minor' => ['required', 'integer', 'between:1,1000000000']]);
        }
        $sale = $posting->postSale($request->user(), $data, $allocate);

        return redirect()->route('setup-sales.receipt', $sale, 303);
    }

    public function receipt(Request $request, int $sale, AuthorizationService $authorization): View
    {
        $document = DB::table('setup_sales')->find($sale);
        abort_if($document === null, 404);
        $user = $request->user();
        $register = DB::table('registers')->find($document->register_id);
        abort_unless($register !== null && $authorization->allows(
            $user,
            PermissionCode::SetupSalesView,
            (int) $register->location_id,
            (int) $register->id,
        ), 403);

        return view('organization.sample-sale-receipt', [
            'sale' => $document,
            'pricing' => $document->pricing_calculation_id === null
                ? null
                : DB::table('pricing_calculations')->find($document->pricing_calculation_id),
            'pricingLines' => $document->pricing_calculation_id === null
                ? collect()
                : DB::table('pricing_calculation_lines')->where('pricing_calculation_id', $document->pricing_calculation_id)
                    ->orderBy('position')->get(),
            'payment' => DB::table('setup_sale_payments')->where('sale_id', $sale)->first(),
            'movement' => DB::table('setup_sale_stock_movements')->where('sale_id', $sale)->first(['quantity_delta']),
            'reconciled' => SetupPosting::reconciledSales()->where('sale.id', $sale)->exists(),
        ]);
    }
}
