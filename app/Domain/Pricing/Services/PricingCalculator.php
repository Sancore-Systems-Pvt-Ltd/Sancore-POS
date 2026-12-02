<?php

namespace App\Domain\Pricing\Services;

use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class PricingCalculator
{
    public function __construct(
        private readonly PriceResolver $prices,
        private readonly TaxResolver $taxes,
    ) {}

    /**
     * @param array{
     *   currency?:string,effective_date?:string,lines:list<array<string,mixed>>,
     *   document_discount?:array<string,mixed>|null,document_charges?:list<string>,
     *   allow_override?:bool,allow_discount?:bool,allow_charge?:bool
     * } $input
     * @return array<string,mixed>
     */
    public function calculate(array $input): array
    {
        $settings = DB::table('business_settings')->where('id', 1)->first();
        $pricingSettings = DB::table('pricing_settings')->where('id', 1)->first();
        $currency = strtoupper((string) ($input['currency'] ?? $settings?->currency ?? 'LKR'));
        $effectiveDate = (string) ($input['effective_date'] ?? now()->toDateString());
        $roundingIncrement = max(1, (int) ($settings?->rounding_increment_minor ?: 1));
        $maxDiscountRate = ExactMath::percentageToRate((string) ($settings?->max_discount_percent ?? '100'));
        $lines = [];

        if (($input['lines'] ?? []) === []) {
            throw new BusinessRuleException('Add at least one item to calculate a price.', 'pricing_lines_required');
        }

        foreach (array_values($input['lines']) as $position => $submitted) {
            try {
                $quantityScaled = ExactMath::parseQuantity($submitted['quantity']);
            } catch (InvalidArgumentException $exception) {
                throw new BusinessRuleException($exception->getMessage(), 'invalid_quantity');
            }
            if ($quantityScaled < 1) {
                throw new BusinessRuleException('Quantity must be greater than zero.', 'invalid_quantity');
            }
            $price = $this->prices->resolve(
                (int) $submitted['item_variant_id'],
                $effectiveDate,
                array_map('intval', $submitted['eligible_price_list_ids'] ?? []),
            );
            if (! in_array($price->tax_basis, ['inclusive', 'exclusive'], true)) {
                throw new BusinessRuleException('The resolved price has an invalid tax basis.', 'invalid_tax_basis');
            }
            if ($price->price_list_currency !== $currency) {
                throw new BusinessRuleException('The resolved price list uses a different currency.', 'price_currency_mismatch');
            }

            $resolvedUnitPrice = (int) $price->unit_price_minor;
            $unitPrice = array_key_exists('override_unit_price_minor', $submitted)
                ? (int) $submitted['override_unit_price_minor']
                : $resolvedUnitPrice;
            if ($unitPrice < 0 || $unitPrice > 1_000_000_000) {
                throw new BusinessRuleException('Unit price is outside the supported range.', 'invalid_price');
            }
            $overridden = $unitPrice !== $resolvedUnitPrice;
            if ($overridden && ! ($input['allow_override'] ?? false)) {
                throw new BusinessRuleException('A price override requires authorization.', 'price_override_not_authorized');
            }

            $base = ExactMath::multiplyDivideHalfUp($quantityScaled, $unitPrice, ExactMath::QUANTITY_SCALE);
            $lineDiscount = $this->discountAmount(
                $submitted['line_discount'] ?? null,
                $base,
                $maxDiscountRate,
                (bool) ($input['allow_discount'] ?? false),
            );
            $tax = $this->taxes->resolve(
                $price->tax_profile_id === null ? null : (int) $price->tax_profile_id,
                $price->variant_tax_code,
                $effectiveDate,
                $submitted['tax_exemption_code'] ?? null,
            );

            $lines[] = [
                'position' => $position,
                'line_key' => (string) ($submitted['line_key'] ?? 'line-'.($position + 1)),
                'item_variant_id' => (int) $price->item_variant_id,
                'sku' => $price->sku,
                'item_name' => $price->item_name,
                'quantity' => ExactMath::formatQuantity($quantityScaled),
                'price_entry_id' => (int) $price->price_entry_id,
                'price_list_code' => $price->price_list_code,
                'price_list_name' => $price->price_list_name,
                'resolved_unit_price_minor' => $resolvedUnitPrice,
                'unit_price_minor' => $unitPrice,
                'price_overridden' => $overridden,
                'override_reason' => $submitted['override_reason'] ?? null,
                'override_approval_id' => $submitted['override_approval_id'] ?? null,
                'tax_basis' => $price->tax_basis,
                'base_minor' => $base,
                'line_discount_minor' => $lineDiscount,
                'document_discount_minor' => 0,
                'charge_minor' => 0,
                'taxable_charge_minor' => 0,
                'tax_profile_code' => $tax->profile_code,
                'tax_profile_name' => $tax->profile_name,
                'tax_rate_ppm' => $tax->rate_ppm,
                'tax_exemption_code' => $tax->exemption_code,
                'taxable_minor' => 0,
                'tax_minor' => 0,
                'total_minor' => 0,
                'line_discount_request' => $submitted['line_discount'] ?? null,
                'line_charges' => $submitted['charges'] ?? [],
                'adjustments' => [],
            ];
        }

        $eligibleWeights = array_map(
            static fn (array $line): int => $line['base_minor'] - $line['line_discount_minor'],
            $lines,
        );
        $eligibleTotal = array_sum($eligibleWeights);
        $documentDiscount = $this->discountAmount(
            $input['document_discount'] ?? null,
            $eligibleTotal,
            $maxDiscountRate,
            (bool) ($input['allow_discount'] ?? false),
        );
        $allocations = ExactMath::allocate($documentDiscount, $eligibleWeights);
        foreach ($lines as $position => &$line) {
            $line['document_discount_minor'] = $allocations[$position];
        }
        unset($line);

        foreach ($lines as &$line) {
            foreach ($line['line_charges'] as $chargeCode) {
                $charge = $this->charge((string) $chargeCode, 'line', (bool) ($input['allow_charge'] ?? false));
                $basis = $line['base_minor'] - $line['line_discount_minor'] - $line['document_discount_minor'];
                $amount = $charge->method === 'percentage'
                    ? ExactMath::multiplyDivideHalfUp($basis, (int) $charge->rate_ppm, ExactMath::RATE_SCALE)
                    : (int) $charge->amount_minor;
                $line['charge_minor'] += $amount;
                $line['taxable_charge_minor'] += $charge->taxable ? $amount : 0;
                $line['adjustments'][] = $this->chargeAdjustment($charge, $amount, 'line');
            }
        }
        unset($line);

        foreach ($input['document_charges'] ?? [] as $chargeCode) {
            $charge = $this->charge((string) $chargeCode, 'document', (bool) ($input['allow_charge'] ?? false));
            $netWeights = array_map(static fn (array $line): int => $line['base_minor'] - $line['line_discount_minor'] - $line['document_discount_minor'], $lines);
            $netTotal = array_sum($netWeights);
            $amount = $charge->method === 'percentage'
                ? ExactMath::multiplyDivideHalfUp($netTotal, (int) $charge->rate_ppm, ExactMath::RATE_SCALE)
                : (int) $charge->amount_minor;
            $chargeAllocations = $netTotal === 0
                ? array_replace(array_fill(0, count($lines), 0), count($lines) > 0 ? [0 => $amount] : [])
                : ExactMath::allocate($amount, $netWeights);
            foreach ($lines as $position => &$line) {
                $allocated = $chargeAllocations[$position];
                $line['charge_minor'] += $allocated;
                $line['taxable_charge_minor'] += $charge->taxable ? $allocated : 0;
                if ($allocated > 0) {
                    $line['adjustments'][] = $this->chargeAdjustment($charge, $allocated, 'document');
                }
            }
            unset($line);
        }

        foreach ($lines as &$line) {
            $net = $line['base_minor'] - $line['line_discount_minor'] - $line['document_discount_minor'];
            $taxable = $net + $line['taxable_charge_minor'];
            $tax = $line['tax_exemption_code'] !== null || $line['tax_rate_ppm'] === 0
                ? 0
                : ($line['tax_basis'] === 'inclusive'
                    ? ExactMath::multiplyDivideHalfUp($taxable, $line['tax_rate_ppm'], ExactMath::RATE_SCALE + $line['tax_rate_ppm'])
                    : ExactMath::multiplyDivideHalfUp($taxable, $line['tax_rate_ppm'], ExactMath::RATE_SCALE));
            $line['taxable_minor'] = $taxable;
            $line['tax_minor'] = $tax;
            $line['total_minor'] = $net + $line['charge_minor'] + ($line['tax_basis'] === 'exclusive' ? $tax : 0);

            if ($line['price_overridden']) {
                $line['adjustments'][] = [
                    'scope' => 'line', 'kind' => 'override', 'method' => 'amount', 'code' => null,
                    'requested_rate_ppm' => null, 'requested_amount_minor' => $line['unit_price_minor'],
                    'applied_amount_minor' => $line['unit_price_minor'] - $line['resolved_unit_price_minor'],
                    'approval_id' => $line['override_approval_id'], 'reason' => $line['override_reason'],
                ];
            }
            if ($line['line_discount_minor'] > 0) {
                $line['adjustments'][] = $this->discountAdjustment(
                    $line['line_discount_request'], $line['line_discount_minor'], 'line',
                );
            }
            if ($line['document_discount_minor'] > 0) {
                $line['adjustments'][] = [
                    'scope' => 'document', 'kind' => 'discount', 'method' => 'allocation', 'code' => null,
                    'requested_rate_ppm' => null, 'requested_amount_minor' => null,
                    'applied_amount_minor' => $line['document_discount_minor'], 'approval_id' => null, 'reason' => null,
                ];
            }
            unset($line['taxable_charge_minor'], $line['line_discount_request'], $line['line_charges']);
        }
        unset($line);

        $subtotal = array_sum(array_column($lines, 'base_minor'));
        $lineDiscountTotal = array_sum(array_column($lines, 'line_discount_minor'));
        $chargeTotal = array_sum(array_column($lines, 'charge_minor'));
        $taxTotal = array_sum(array_column($lines, 'tax_minor'));
        $beforeRounding = array_sum(array_column($lines, 'total_minor'));
        $payable = ExactMath::roundToIncrement($beforeRounding, $roundingIncrement);

        $result = [
            'calculation_version' => $pricingSettings?->calculation_version ?? 'prc-v1',
            'currency' => $currency,
            'effective_date' => $effectiveDate,
            'subtotal_minor' => $subtotal,
            'line_discount_minor' => $lineDiscountTotal,
            'document_discount_minor' => $documentDiscount,
            'charge_minor' => $chargeTotal,
            'tax_minor' => $taxTotal,
            'rounding_adjustment_minor' => $payable - $beforeRounding,
            'payable_minor' => $payable,
            'rounding_increment_minor' => $roundingIncrement,
            'document_discount_request' => $input['document_discount'] ?? null,
            'lines' => $lines,
        ];
        $result['input_hash'] = hash('sha256', json_encode($result, JSON_THROW_ON_ERROR));

        return $result;
    }

    private function discountAmount(?array $discount, int $basis, int $maxRate, bool $authorized): int
    {
        if ($discount === null || $basis === 0) {
            return 0;
        }
        if (! $authorized) {
            throw new BusinessRuleException('A discount requires authorization.', 'discount_not_authorized');
        }
        $method = $discount['method'] ?? null;
        if ($method === 'percentage') {
            $rate = isset($discount['rate_ppm'])
                ? (int) $discount['rate_ppm']
                : ExactMath::percentageToRate((string) ($discount['percentage'] ?? '0'));
            if ($rate < 0 || $rate > $maxRate) {
                throw new BusinessRuleException('The discount exceeds the configured percentage limit.', 'discount_limit_exceeded');
            }
            $amount = ExactMath::multiplyDivideHalfUp($basis, $rate, ExactMath::RATE_SCALE);
        } elseif ($method === 'amount') {
            $amount = (int) ($discount['amount_minor'] ?? -1);
        } else {
            throw new BusinessRuleException('Choose an amount or percentage discount.', 'invalid_discount');
        }
        if ($amount < 0 || $amount > $basis) {
            throw new BusinessRuleException('Combined discounts cannot make an item charge negative.', 'discount_exceeds_charge');
        }

        return $amount;
    }

    private function charge(string $code, string $scope, bool $authorized): object
    {
        if (! $authorized) {
            throw new BusinessRuleException('A manual charge requires authorization.', 'charge_not_authorized');
        }
        $charge = DB::table('charge_definitions')->where('code', $code)->where('scope', $scope)->where('active', true)->first();
        if ($charge === null) {
            throw new BusinessRuleException('Choose an active permitted charge.', 'invalid_charge');
        }

        return $charge;
    }

    private function chargeAdjustment(object $charge, int $amount, string $scope): array
    {
        return [
            'scope' => $scope, 'kind' => 'charge', 'method' => $charge->method, 'code' => $charge->code,
            'requested_rate_ppm' => $charge->rate_ppm, 'requested_amount_minor' => $charge->amount_minor,
            'applied_amount_minor' => $amount, 'approval_id' => null, 'reason' => null,
        ];
    }

    private function discountAdjustment(array $request, int $amount, string $scope): array
    {
        return [
            'scope' => $scope, 'kind' => 'discount', 'method' => $request['method'], 'code' => null,
            'requested_rate_ppm' => $request['rate_ppm'] ?? null,
            'requested_amount_minor' => $request['amount_minor'] ?? null,
            'applied_amount_minor' => $amount, 'approval_id' => $request['approval_id'] ?? null,
            'reason' => $request['reason'] ?? null,
        ];
    }
}
