<?php

namespace App\Organization;

use App\Domain\Catalogue\Services\CatalogueAudit;
use App\Domain\Identity\Enums\PermissionCode;
use App\Domain\Identity\Services\ApprovalService;
use App\Domain\Identity\Services\AuthorizationService;
use App\Domain\Parties\Services\AccountLedger;
use App\Domain\Parties\Services\CustomerCreditGuard;
use App\Domain\Pricing\Actions\MaintainDefaultPrice;
use App\Domain\Pricing\Actions\PreservePricingSnapshot;
use App\Domain\Pricing\Services\PricingCalculator;
use App\Models\User;
use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class SetupPosting
{
    public function __construct(
        private readonly AuthorizationService $authorization,
        private readonly ApprovalService $approvals,
        private readonly CatalogueAudit $catalogueAudit,
        private readonly PricingCalculator $pricing,
        private readonly PreservePricingSnapshot $preservePricing,
        private readonly MaintainDefaultPrice $defaultPrice,
        private readonly CustomerCreditGuard $creditGuard,
        private readonly AccountLedger $ledger,
    ) {}

    public static function reconciledSales(): Builder
    {
        return DB::table('setup_sales as sale')
            ->join('setup_sale_payments as payment', 'payment.sale_id', '=', 'sale.id')
            ->join('setup_sale_stock_movements as movement', 'movement.sale_id', '=', 'sale.id')
            ->join('opening_stock as opening', 'opening.id', '=', 'movement.opening_stock_id')
            ->join('pricing_calculations as pricing', 'pricing.id', '=', 'sale.pricing_calculation_id')
            ->where('sale.settlement_type', 'tender')
            ->whereColumn('sale.total_minor', 'payment.amount_minor')
            ->whereRaw('COALESCE(payment.tendered_minor, payment.amount_minor) >= payment.amount_minor')
            ->whereColumn('sale.total_minor', 'pricing.payable_minor')
            ->whereRaw('movement.quantity_delta = -CAST(sale.quantity AS SIGNED)')
            ->whereColumn('sale.sku', 'opening.sku')
            ->whereColumn('sale.currency', 'opening.currency')
            ->whereColumn('movement.unit_cost_minor', 'opening.unit_cost_minor')
            ->whereRaw('opening.available_quantity = CAST(opening.quantity AS SIGNED) + (select sum(quantity_delta) from setup_sale_stock_movements where opening_stock_id = opening.id)');
    }

    public function openStock(User $actor, array $data): void
    {
        abort_unless(
            $this->authorization->allows($actor, PermissionCode::OpeningStockPost, (int) $data['location_id']),
            403,
        );

        DB::transaction(function () use ($actor, $data) {
            $settings = $this->settings();
            $location = DB::table('locations')->where('id', $data['location_id'])->sharedLock()->first();
            if (! $location?->active) {
                throw new BusinessRuleException('Choose an active location.');
            }

            $variant = $this->catalogueVariant($data, $actor);
            $data['item_variant_id'] = $variant->id;
            $data['sku'] = $variant->sku;
            $data['name'] = $variant->item_name;
            $existing = DB::table('opening_stock')->where('location_id', $location->id)
                ->where('item_variant_id', $variant->id)->lockForUpdate()->first(['id']);
            if ($existing) {
                throw new BusinessRuleException('This SKU already has posted opening stock at this location.');
            }

            $stock = DB::table('opening_stock')->insertGetId($data + [
                'available_quantity' => $data['quantity'],
                'currency' => $settings->currency,
                'valuation_method' => $settings->valuation_method,
                'inventory_start_date' => $settings->inventory_start_date,
                'posted_by' => $actor->id,
                'posted_at' => now(),
            ]);
            DB::table('inventory_opening_cost_layers')->insert([
                'opening_stock_id' => $stock,
                'location_id' => $location->id,
                'item_variant_id' => $variant->id,
                'received_quantity' => number_format((float) $data['quantity'], 6, '.', ''),
                'remaining_quantity' => number_format((float) $data['quantity'], 6, '.', ''),
                'unit_cost_minor' => $data['unit_cost_minor'],
                'effective_date' => $settings->inventory_start_date,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            SetupAudit::record($actor->id, 'posted', 'opening_stock', $stock);
        }, 3);
    }

    public function postSale(User $actor, array $data, AllocateDocumentNumber $allocate): int
    {
        return DB::transaction(function () use ($actor, $data, $allocate) {
            $settings = $this->settings();
            $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
            $register = DB::table('registers')->where('id', $data['register_id'])->lockForUpdate()->first();
            abort_if($register === null, 404);
            $override = (bool) ($data['override_price'] ?? false);
            $settlementType = $data['settlement_type'] ?? 'tender';
            $customerId = isset($data['customer_id']) ? (int) $data['customer_id'] : null;
            abort_unless(
                $this->authorization->allows(
                    $actor,
                    PermissionCode::SetupSalesPost,
                    (int) $register->location_id,
                    (int) $register->id,
                ),
                403,
            );

            $requestHash = hash('sha256', json_encode([
                'actor_id' => $actor->id,
                'register_id' => (int) $data['register_id'],
                'opening_stock_id' => (int) $data['opening_stock_id'],
                'customer_id' => $customerId,
                'settlement_type' => $settlementType,
                'delivery_address_id' => isset($data['delivery_address_id']) ? (int) $data['delivery_address_id'] : null,
                'tender_id' => isset($data['tender_id']) ? (int) $data['tender_id'] : null,
                'quantity' => (int) $data['quantity'],
                'override_price' => $override,
                'unit_price_minor' => $data['unit_price_minor'] ?? null,
                'line_discount' => $data['line_discount'] ?? null,
                'document_discount' => $data['document_discount'] ?? null,
                'charges' => $data['charges'] ?? [],
                'tax_exemption_code' => $data['tax_exemption_code'] ?? null,
                'amount_minor' => $data['amount_minor'] ?? null,
            ], JSON_THROW_ON_ERROR));
            $existing = DB::table('setup_sales')->where('request_id', $data['request_id'])->lockForUpdate()->first();
            if ($existing) {
                if (! hash_equals($existing->request_hash, $requestHash)) {
                    throw new BusinessRuleException('This request was already posted with different details.');
                }

                return (int) $existing->id;
            }
            $stock = DB::table('opening_stock')->where('id', $data['opening_stock_id'])->lockForUpdate()->first();
            if ($stock !== null && $stock->item_variant_id === null) {
                $variant = $this->catalogueVariant((array) $stock, $actor);
                DB::table('opening_stock')->where('id', $stock->id)->update(['item_variant_id' => $variant->id]);
                $stock->item_variant_id = $variant->id;
            }
            if ($stock !== null) {
                $sellable = DB::table('item_variants as variant')
                    ->join('items as item', 'item.id', '=', 'variant.item_id')
                    ->where('variant.id', $stock->item_variant_id)
                    ->lockForUpdate()
                    ->first(['variant.active as variant_active', 'variant.tracking_mode', 'item.active as item_active', 'item.type']);
                if (! $sellable?->item_active || ! $sellable->variant_active) {
                    throw new BusinessRuleException('This item is inactive and cannot enter a new sale.');
                }
                if ($sellable->type === 'service' || $sellable->tracking_mode !== 'quantity') {
                    throw new BusinessRuleException('The setup sale supports quantity-tracked goods only.');
                }
            }
            $customer = null;
            if ($customerId !== null) {
                $customer = DB::table('customers as customer')
                    ->join('parties as party', 'party.id', '=', 'customer.party_id')
                    ->where('customer.id', $customerId)->lockForUpdate()
                    ->first(['customer.id', 'customer.party_id', 'customer.active as customer_active', 'party.active as party_active']);
                if ($customer === null || ! $customer->customer_active || ! $customer->party_active) {
                    throw new BusinessRuleException('Choose an active customer.', 'inactive_customer');
                }
            }
            if ($settlementType === 'credit' && $customer === null) {
                throw new BusinessRuleException('A named customer is required for a credit sale.', 'named_customer_required');
            }
            if ($settlementType === 'credit') {
                abort_unless($this->authorization->allows(
                    $actor, PermissionCode::CreditSalesPost, (int) $register->location_id, (int) $register->id,
                ), 403);
            }
            $deliveryAddressId = isset($data['delivery_address_id']) ? (int) $data['delivery_address_id'] : null;
            if ($deliveryAddressId !== null) {
                if ($customer === null || ! DB::table('party_addresses')->where('id', $deliveryAddressId)
                    ->where('party_id', $customer->party_id)->where('type', 'shipping')->where('active', true)->exists()) {
                    throw new BusinessRuleException('Delivery requires an active shipping address for the named customer.', 'invalid_delivery_address');
                }
            }
            $canOverride = $this->authorization->allows(
                $actor,
                PermissionCode::PricesOverride,
                (int) $register->location_id,
                (int) $register->id,
            );
            if ($override && ! $canOverride) {
                $approvalId = (int) ($data['approval_id'] ?? 0);
                abort_if($approvalId < 1, 403);
                $this->approvals->consume(
                    $actor,
                    $approvalId,
                    PermissionCode::PricesOverride,
                    (int) $register->location_id,
                    (int) $register->id,
                    (int) $data['unit_price_minor'],
                );
                $canOverride = true;
            }
            $hasExemption = ! empty($data['tax_exemption_code']);
            abort_if($hasExemption && ! $this->authorization->allows(
                $actor,
                PermissionCode::PricingTaxExemptionsApply,
                (int) $register->location_id,
                (int) $register->id,
            ), 403);
            $line = [
                'line_key' => 'setup-sale-line',
                'item_variant_id' => (int) $stock?->item_variant_id,
                'quantity' => (string) $data['quantity'],
                'line_discount' => $data['line_discount'] ?? null,
                'charges' => $data['charges'] ?? [],
                'tax_exemption_code' => $data['tax_exemption_code'] ?? null,
                'eligible_price_list_ids' => $customerId === null ? [] : DB::table('customer_price_list_assignments')
                    ->where('customer_id', $customerId)->where('active', true)
                    ->where('effective_from', '<=', now()->toDateString())
                    ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', now()->toDateString()))
                    ->pluck('price_list_id')->map(fn ($id): int => (int) $id)->all(),
            ];
            if ($override) {
                $line['override_unit_price_minor'] = (int) $data['unit_price_minor'];
                $line['override_reason'] = $data['override_reason'] ?? 'Approved setup-sale price override';
                $line['override_approval_id'] = $data['approval_id'] ?? null;
            }
            $calculation = $this->pricing->calculate([
                'currency' => $settings->currency,
                'effective_date' => now()->toDateString(),
                'lines' => [$line],
                'document_discount' => $data['document_discount'] ?? null,
                'document_charges' => $data['document_charges'] ?? [],
                'allow_override' => $canOverride,
                'allow_discount' => $this->authorization->allows(
                    $actor, PermissionCode::DiscountsApply, (int) $register->location_id, (int) $register->id,
                ),
                'allow_charge' => $this->authorization->allows(
                    $actor, PermissionCode::ChargesApply, (int) $register->location_id, (int) $register->id,
                ),
            ]);
            $price = (int) $calculation['lines'][0]['unit_price_minor'];
            if (! $override && isset($data['unit_price_minor']) && $price !== (int) $data['unit_price_minor']) {
                throw new BusinessRuleException('The selling price changed. Refresh the sample sale and try again.');
            }

            $total = (int) $calculation['payable_minor'];
            $credit = $settlementType === 'credit'
                ? $this->creditGuard->authorize((int) $customerId, $total, now()->toDateString())
                : null;
            $received = $settlementType === 'tender' ? (int) ($data['amount_minor'] ?? $total) : 0;
            if ($settlementType === 'tender' && $received < $total) {
                throw new BusinessRuleException('The amount received must cover the sale total.');
            }

            $tender = $settlementType === 'tender'
                ? DB::table('tenders')->where('id', $data['tender_id'])->sharedLock()->first()
                : null;
            if (! $stock || (int) $stock->location_id !== (int) $register->location_id || $stock->available_quantity < $data['quantity']) {
                throw new BusinessRuleException('Choose opening stock at this register’s location with enough units.');
            }
            if ($settlementType === 'tender' && ! $tender?->active) {
                throw new BusinessRuleException('Choose an active payment method.');
            }
            if ($settlementType === 'tender' && $received !== $total && $tender->type !== 'cash') {
                throw new BusinessRuleException('The amount received must equal the sale total for this payment method.');
            }

            $pricingCalculationId = $this->preservePricing->handle($actor, $calculation);
            $sale = DB::table('setup_sales')->insertGetId([
                'request_id' => $data['request_id'],
                'request_hash' => $requestHash,
                'document_number' => $allocate($register->id, 'SMP'),
                'register_id' => $register->id,
                'customer_id' => $customerId,
                'settlement_type' => $settlementType,
                'due_date' => $credit['due_date'] ?? null,
                'delivery_address_id' => $deliveryAddressId,
                'posted_by' => $actor->id,
                'currency' => $settings->currency,
                'sku' => $stock->sku,
                'item_name' => $stock->name,
                'quantity' => $data['quantity'],
                'unit_price_minor' => $price,
                'total_minor' => $total,
                'pricing_calculation_id' => $pricingCalculationId,
                'posted_at' => now(),
            ]);
            if ($settlementType === 'tender') {
                DB::table('setup_sale_payments')->insert([
                    'sale_id' => $sale,
                    'tender_id' => $tender->id,
                    'tender_name' => $tender->name,
                    'amount_minor' => $total,
                    'tendered_minor' => $received,
                ]);
            }
            DB::table('setup_sale_stock_movements')->insert([
                'sale_id' => $sale,
                'opening_stock_id' => $stock->id,
                'quantity_delta' => -$data['quantity'],
                'unit_cost_minor' => $stock->unit_cost_minor,
            ]);
            DB::table('opening_stock')->where('id', $stock->id)->decrement('available_quantity', $data['quantity']);
            DB::table('inventory_opening_cost_layers')->where('opening_stock_id', $stock->id)
                ->decrement('remaining_quantity', $data['quantity'], ['updated_at' => now()]);
            if ($customerId !== null) {
                $documentNumber = (string) DB::table('setup_sales')->where('id', $sale)->value('document_number');
                $invoice = $this->ledger->recordReceivable($actor, $customerId, [
                    'kind' => 'invoice', 'direction' => 'debit', 'document_number' => $documentNumber,
                    'source_type' => 'setup_sale', 'source_id' => $sale,
                    'effective_date' => now()->toDateString(), 'due_date' => $credit['due_date'] ?? now()->toDateString(),
                    'currency' => $settings->currency, 'amount_minor' => $total,
                ]);
                if ($settlementType === 'tender') {
                    $paymentEntry = $this->ledger->recordReceivable($actor, $customerId, [
                        'kind' => 'payment', 'direction' => 'credit', 'document_number' => $documentNumber.'-PAY',
                        'source_type' => 'setup_sale', 'source_id' => $sale,
                        'effective_date' => now()->toDateString(), 'currency' => $settings->currency, 'amount_minor' => $total,
                    ]);
                    $this->ledger->allocateReceivable($actor, $invoice, $paymentEntry, $total, now()->toDateString());
                }
            }
            SetupAudit::record($actor->id, 'posted', 'sample_sale', $sale, [
                'price_overridden' => $override,
                'customer_id' => $customerId,
                'settlement_type' => $settlementType,
            ]);

            return $sale;
        }, 3);
    }

    private function settings(): object
    {
        $settings = DB::table('business_settings')->where('id', 1)->lockForUpdate()->first();
        if (! $settings->currency || ! $settings->inventory_start_date) {
            throw new BusinessRuleException('Save business settings before posting.');
        }

        return $settings;
    }

    private function catalogueVariant(array $data, User $actor): object
    {
        $variantId = isset($data['item_variant_id']) ? (int) $data['item_variant_id'] : 0;
        $query = DB::table('item_variants as variant')
            ->join('items as item', 'item.id', '=', 'variant.item_id')
            ->where('variant.active', true)->where('item.active', true);
        $variant = $variantId > 0
            ? (clone $query)->where('variant.id', $variantId)->lockForUpdate()->first([
                'variant.id', 'variant.sku', 'variant.tracking_mode', 'item.name as item_name', 'item.type',
            ])
            : (clone $query)->where('variant.sku', strtoupper((string) $data['sku']))->lockForUpdate()->first([
                'variant.id', 'variant.sku', 'variant.tracking_mode', 'item.name as item_name', 'item.type',
            ]);
        if ($variant !== null) {
            if ($variant->type === 'service' || $variant->tracking_mode !== 'quantity') {
                throw new BusinessRuleException('Setup opening stock supports quantity-tracked goods only.');
            }

            return $variant;
        }
        if ($variantId > 0) {
            throw new BusinessRuleException('Choose an active stock-tracked catalogue variant.');
        }

        $category = DB::table('categories')->where('root_name_key', 'legacy imports')->value('id');
        $unit = DB::table('units')->where('code', 'EA')->value('id');
        $now = now();
        $item = DB::table('items')->insertGetId([
            'type' => 'goods', 'name' => $data['name'], 'category_id' => $category, 'unit_id' => $unit,
            'default_sales_price_minor' => (int) ($data['selling_price_minor'] ?? 0),
            'default_purchase_price_minor' => (int) $data['unit_cost_minor'], 'default_tax_code' => 'NO_TAX',
            'default_tracking_mode' => 'quantity', 'returnable' => true, 'active' => true,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $id = DB::table('item_variants')->insertGetId([
            'item_id' => $item, 'sku' => strtoupper($data['sku']), 'combination_key' => hash('sha256', 'default'),
            'sales_price_minor' => (int) ($data['selling_price_minor'] ?? 0),
            'purchase_price_minor' => (int) $data['unit_cost_minor'], 'tax_code' => 'NO_TAX',
            'tracking_mode' => 'quantity', 'returnable' => true, 'is_default' => true, 'active' => true,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->defaultPrice->createForVariant(
            $actor,
            $id,
            (int) ($data['selling_price_minor'] ?? 0),
            'NO_TAX',
        );
        $this->catalogueAudit->record($actor->id, 'item_created', 'item', $item, [
            'source' => 'legacy_opening_stock',
        ]);
        $this->catalogueAudit->record($actor->id, 'variant_created', 'item_variant', $id, [
            'item_id' => $item,
            'source' => 'legacy_opening_stock',
        ]);

        return (object) ['id' => $id, 'sku' => strtoupper($data['sku']), 'item_name' => $data['name'], 'tracking_mode' => 'quantity', 'type' => 'goods'];
    }
}
