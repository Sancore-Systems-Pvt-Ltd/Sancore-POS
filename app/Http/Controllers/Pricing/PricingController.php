<?php

namespace App\Http\Controllers\Pricing;

use App\Domain\Identity\Enums\PermissionCode;
use App\Domain\Identity\Services\AuthorizationService;
use App\Domain\Pricing\Actions\PricingWriter;
use App\Domain\Pricing\Services\PricingCalculator;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class PricingController extends Controller
{
    public function index(Request $request, AuthorizationService $authorization): View
    {
        return view('pricing.index', [
            'priceLists' => DB::table('price_lists')->orderByDesc('kind')->orderByDesc('priority')->get(),
            'priceEntries' => DB::table('price_entries as entry')
                ->join('price_lists as list', 'list.id', '=', 'entry.price_list_id')
                ->join('item_variants as variant', 'variant.id', '=', 'entry.item_variant_id')
                ->join('items as item', 'item.id', '=', 'variant.item_id')
                ->leftJoin('tax_profiles as tax', 'tax.id', '=', 'entry.tax_profile_id')
                ->orderBy('item.name')->orderBy('variant.sku')
                ->get(['entry.*', 'list.name as list_name', 'variant.sku', 'item.name as item_name', 'tax.code as tax_code']),
            'variants' => DB::table('item_variants as variant')->join('items as item', 'item.id', '=', 'variant.item_id')
                ->where('variant.active', true)->where('item.active', true)->orderBy('item.name')
                ->get(['variant.id', 'variant.sku', 'item.name as item_name']),
            'taxProfiles' => DB::table('tax_profiles')->orderBy('code')->get(),
            'taxRates' => DB::table('tax_rates as rate')->join('tax_profiles as profile', 'profile.id', '=', 'rate.tax_profile_id')
                ->orderBy('profile.code')->orderByDesc('rate.effective_from')
                ->get(['rate.*', 'profile.code as profile_code']),
            'taxExemptions' => DB::table('tax_exemptions')->orderBy('code')->get(),
            'charges' => DB::table('charge_definitions')->orderBy('code')->get(),
            'auditEvents' => $authorization->allows($request->user(), PermissionCode::AuditView)
                ? DB::table('pricing_audit_events')->latest('id')->limit(50)->get()
                : collect(),
            'currency' => DB::table('business_settings')->where('id', 1)->value('currency') ?? 'LKR',
            'canManagePrices' => $authorization->allows($request->user(), PermissionCode::PricingPriceListsManage),
            'canManageTaxes' => $authorization->allows($request->user(), PermissionCode::PricingTaxesManage),
            'canManageCharges' => $authorization->allows($request->user(), PermissionCode::PricingChargesManage),
            'canViewAudit' => $authorization->allows($request->user(), PermissionCode::AuditView),
        ]);
    }

    public function quote(Request $request, PricingCalculator $calculator, AuthorizationService $authorization): JsonResponse
    {
        $data = $request->validate([
            'effective_date' => ['sometimes', 'date_format:Y-m-d'],
            'customer_id' => ['sometimes', 'nullable', 'integer', 'exists:customers,id'],
            'lines' => ['required', 'array', 'between:1,100'],
            'lines.*.line_key' => ['sometimes', 'string', 'max:64', 'distinct'],
            'lines.*.item_variant_id' => ['required', 'integer', 'exists:item_variants,id'],
            'lines.*.quantity' => ['required', 'decimal:0,6'],
            'lines.*.override_unit_price_minor' => ['sometimes', 'integer', 'between:0,1000000000'],
            'lines.*.override_reason' => ['required_with:lines.*.override_unit_price_minor', 'string', 'max:255'],
            'lines.*.tax_exemption_code' => ['sometimes', 'nullable', 'string', 'max:40'],
            'lines.*.line_discount' => ['sometimes', 'nullable', 'array'],
            'lines.*.line_discount.method' => ['required_with:lines.*.line_discount', Rule::in(['amount', 'percentage'])],
            'lines.*.line_discount.amount_minor' => ['required_if:lines.*.line_discount.method,amount', 'integer', 'min:0'],
            'lines.*.line_discount.percentage' => ['required_if:lines.*.line_discount.method,percentage', 'numeric', 'between:0,100'],
            'lines.*.charges' => ['sometimes', 'array'],
            'lines.*.charges.*' => ['string', 'max:40'],
            'document_discount' => ['sometimes', 'nullable', 'array'],
            'document_discount.method' => ['required_with:document_discount', Rule::in(['amount', 'percentage'])],
            'document_discount.amount_minor' => ['required_if:document_discount.method,amount', 'integer', 'min:0'],
            'document_discount.percentage' => ['required_if:document_discount.method,percentage', 'numeric', 'between:0,100'],
            'document_charges' => ['sometimes', 'array'],
            'document_charges.*' => ['string', 'max:40'],
        ]);

        foreach ($data['lines'] as &$line) {
            if (($line['line_discount']['method'] ?? null) === 'percentage') {
                $line['line_discount']['percentage'] = (string) $line['line_discount']['percentage'];
            }
        }
        unset($line);
        $customerPriceLists = empty($data['customer_id']) ? [] : DB::table('customer_price_list_assignments')
            ->where('customer_id', $data['customer_id'])->where('active', true)
            ->where('effective_from', '<=', $data['effective_date'] ?? now()->toDateString())
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $data['effective_date'] ?? now()->toDateString()))
            ->pluck('price_list_id')->map(fn ($id): int => (int) $id)->all();
        foreach ($data['lines'] as &$line) {
            $line['eligible_price_list_ids'] = $customerPriceLists;
        }
        unset($line);
        if (($data['document_discount']['method'] ?? null) === 'percentage') {
            $data['document_discount']['percentage'] = (string) $data['document_discount']['percentage'];
        }

        $hasExemption = collect($data['lines'])->contains(fn (array $line): bool => ! empty($line['tax_exemption_code']));
        abort_if($hasExemption && ! $authorization->allows($request->user(), PermissionCode::PricingTaxExemptionsApply), 403);
        $data['allow_override'] = $authorization->allows($request->user(), PermissionCode::PricesOverride);
        $data['allow_discount'] = $authorization->allows($request->user(), PermissionCode::DiscountsApply);
        $data['allow_charge'] = $authorization->allows($request->user(), PermissionCode::ChargesApply);

        return response()->json(['data' => $calculator->calculate($data)]);
    }

    public function storeList(Request $request, PricingWriter $writer): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:40', 'regex:/\A[A-Za-z0-9_-]+\z/', Rule::unique('price_lists', 'code')],
            'name' => ['required', 'string', 'max:120'], 'kind' => ['required', Rule::in(['default', 'customer'])],
            'priority' => ['required', 'integer', 'between:-100000,100000'],
            'currency' => ['required', 'string', 'size:3'], 'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d'], 'active' => ['sometimes', 'boolean'],
        ]);
        $id = $writer->createPriceList($request->user(), $data);

        return $this->saved($request, 'Price list created.', $id, 201);
    }

    public function updateList(Request $request, int $priceList, PricingWriter $writer): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'], 'priority' => ['sometimes', 'integer', 'between:-100000,100000'],
            'effective_from' => ['sometimes', 'date_format:Y-m-d'], 'effective_to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'active' => ['sometimes', 'boolean'],
        ]);
        $writer->updatePriceList($request->user(), $priceList, $data);

        return $this->saved($request, 'Price list updated.', $priceList);
    }

    public function storeEntry(Request $request, PricingWriter $writer): JsonResponse|RedirectResponse
    {
        $data = $this->validateEntry($request);
        $id = $writer->createPriceEntry($request->user(), $data);

        return $this->saved($request, 'Effective price created.', $id, 201);
    }

    public function updateEntry(Request $request, int $priceEntry, PricingWriter $writer): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'unit_price_minor' => ['sometimes', 'integer', 'between:0,1000000000'],
            'tax_basis' => ['sometimes', Rule::in(['inclusive', 'exclusive'])],
            'tax_profile_id' => ['sometimes', 'nullable', 'integer', 'exists:tax_profiles,id'],
            'effective_from' => ['sometimes', 'date_format:Y-m-d'], 'effective_to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'active' => ['sometimes', 'boolean'],
        ]);
        $writer->updatePriceEntry($request->user(), $priceEntry, $data);

        return $this->saved($request, 'Effective price updated.', $priceEntry);
    }

    public function storeTaxProfile(Request $request, PricingWriter $writer): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:50', 'regex:/\A[A-Za-z0-9_-]+\z/', Rule::unique('tax_profiles', 'code')],
            'name' => ['required', 'string', 'max:120'], 'active' => ['sometimes', 'boolean'],
        ]);
        $id = $writer->createTaxProfile($request->user(), $data);

        return $this->saved($request, 'Tax profile created.', $id, 201);
    }

    public function storeTaxRate(Request $request, int $taxProfile, PricingWriter $writer): JsonResponse|RedirectResponse
    {
        abort_unless(DB::table('tax_profiles')->where('id', $taxProfile)->exists(), 404);
        $data = $request->validate([
            'rate_percent' => ['required', 'numeric', 'decimal:0,4', 'between:0,100'],
            'effective_from' => ['required', 'date_format:Y-m-d'], 'effective_to' => ['nullable', 'date_format:Y-m-d'],
            'active' => ['sometimes', 'boolean'],
        ]);
        $id = $writer->createTaxRate($request->user(), $taxProfile, $data);

        return $this->saved($request, 'Tax rate created.', $id, 201);
    }

    public function updateTaxProfile(Request $request, int $taxProfile, PricingWriter $writer): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'], 'active' => ['sometimes', 'boolean'],
        ]);
        $writer->updateTaxProfile($request->user(), $taxProfile, $data);

        return $this->saved($request, 'Tax profile updated.', $taxProfile);
    }

    public function updateTaxRate(Request $request, int $taxRate, PricingWriter $writer): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'rate_percent' => ['sometimes', 'numeric', 'decimal:0,4', 'between:0,100'],
            'effective_from' => ['sometimes', 'date_format:Y-m-d'], 'effective_to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'active' => ['sometimes', 'boolean'],
        ]);
        $writer->updateTaxRate($request->user(), $taxRate, $data);

        return $this->saved($request, 'Tax rate updated.', $taxRate);
    }

    public function storeExemption(Request $request, PricingWriter $writer): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:40', 'regex:/\A[A-Za-z0-9_-]+\z/', Rule::unique('tax_exemptions', 'code')],
            'name' => ['required', 'string', 'max:120'], 'reason' => ['required', 'string', 'max:255'],
            'active' => ['sometimes', 'boolean'],
        ]);
        $id = $writer->createTaxExemption($request->user(), $data);

        return $this->saved($request, 'Tax exemption created.', $id, 201);
    }

    public function updateExemption(Request $request, int $taxExemption, PricingWriter $writer): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'reason' => ['sometimes', 'required', 'string', 'max:255'], 'active' => ['sometimes', 'boolean'],
        ]);
        $writer->updateTaxExemption($request->user(), $taxExemption, $data);

        return $this->saved($request, 'Tax exemption updated.', $taxExemption);
    }

    public function storeCharge(Request $request, PricingWriter $writer): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:40', 'regex:/\A[A-Za-z0-9_-]+\z/', Rule::unique('charge_definitions', 'code')],
            'name' => ['required', 'string', 'max:120'], 'scope' => ['required', Rule::in(['line', 'document'])],
            'method' => ['required', Rule::in(['amount', 'percentage'])],
            'rate_percent' => ['required_if:method,percentage', 'nullable', 'numeric', 'decimal:0,4', 'between:0,100'],
            'amount_minor' => ['required_if:method,amount', 'nullable', 'integer', 'between:0,1000000000'],
            'taxable' => ['sometimes', 'boolean'], 'active' => ['sometimes', 'boolean'],
        ]);
        $id = $writer->createCharge($request->user(), $data);

        return $this->saved($request, 'Permitted charge created.', $id, 201);
    }

    public function updateCharge(Request $request, int $charge, PricingWriter $writer): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'scope' => ['sometimes', Rule::in(['line', 'document'])], 'method' => ['sometimes', Rule::in(['amount', 'percentage'])],
            'rate_percent' => ['sometimes', 'nullable', 'numeric', 'decimal:0,4', 'between:0,100'],
            'amount_minor' => ['sometimes', 'nullable', 'integer', 'between:0,1000000000'],
            'taxable' => ['sometimes', 'boolean'], 'active' => ['sometimes', 'boolean'],
        ]);
        $writer->updateCharge($request->user(), $charge, $data);

        return $this->saved($request, 'Permitted charge updated.', $charge);
    }

    private function validateEntry(Request $request): array
    {
        return $request->validate([
            'price_list_id' => ['required', 'integer', 'exists:price_lists,id'],
            'item_variant_id' => ['required', 'integer', 'exists:item_variants,id'],
            'unit_price_minor' => ['required', 'integer', 'between:0,1000000000'],
            'tax_basis' => ['required', Rule::in(['inclusive', 'exclusive'])],
            'tax_profile_id' => ['nullable', 'integer', 'exists:tax_profiles,id'],
            'effective_from' => ['required', 'date_format:Y-m-d'], 'effective_to' => ['nullable', 'date_format:Y-m-d'],
            'active' => ['sometimes', 'boolean'],
        ]);
    }

    private function saved(Request $request, string $message, int $id, int $status = 200): JsonResponse|RedirectResponse
    {
        return $request->expectsJson()
            ? response()->json(['data' => ['id' => $id]], $status)
            : redirect()->route('pricing.index', [], 303)->with('status', $message);
    }
}
