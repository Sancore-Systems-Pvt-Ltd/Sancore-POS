<?php

namespace App\Domain\Pricing\Actions;

use App\Domain\Pricing\Services\PricingAudit;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class PreservePricingSnapshot
{
    public function __construct(private readonly PricingAudit $audit) {}

    /** @param array<string,mixed> $calculation */
    public function handle(User $actor, array $calculation): int
    {
        $calculationId = DB::table('pricing_calculations')->insertGetId([
            'calculation_version' => $calculation['calculation_version'],
            'currency' => $calculation['currency'],
            'effective_date' => $calculation['effective_date'],
            'subtotal_minor' => $calculation['subtotal_minor'],
            'line_discount_minor' => $calculation['line_discount_minor'],
            'document_discount_minor' => $calculation['document_discount_minor'],
            'charge_minor' => $calculation['charge_minor'],
            'tax_minor' => $calculation['tax_minor'],
            'rounding_adjustment_minor' => $calculation['rounding_adjustment_minor'],
            'payable_minor' => $calculation['payable_minor'],
            'rounding_increment_minor' => $calculation['rounding_increment_minor'],
            'input_hash' => $calculation['input_hash'],
            'created_by' => $actor->id,
            'created_at' => now(),
        ]);

        foreach ($calculation['lines'] as $line) {
            $lineId = DB::table('pricing_calculation_lines')->insertGetId([
                'pricing_calculation_id' => $calculationId,
                'position' => $line['position'],
                'line_key' => $line['line_key'],
                'item_variant_id' => $line['item_variant_id'],
                'sku' => $line['sku'],
                'item_name' => $line['item_name'],
                'quantity' => $line['quantity'],
                'price_entry_id' => $line['price_entry_id'],
                'price_list_code' => $line['price_list_code'],
                'price_list_name' => $line['price_list_name'],
                'resolved_unit_price_minor' => $line['resolved_unit_price_minor'],
                'unit_price_minor' => $line['unit_price_minor'],
                'price_overridden' => $line['price_overridden'],
                'tax_basis' => $line['tax_basis'],
                'base_minor' => $line['base_minor'],
                'line_discount_minor' => $line['line_discount_minor'],
                'document_discount_minor' => $line['document_discount_minor'],
                'charge_minor' => $line['charge_minor'],
                'tax_profile_code' => $line['tax_profile_code'],
                'tax_profile_name' => $line['tax_profile_name'],
                'tax_rate_ppm' => $line['tax_rate_ppm'],
                'tax_exemption_code' => $line['tax_exemption_code'],
                'taxable_minor' => $line['taxable_minor'],
                'tax_minor' => $line['tax_minor'],
                'total_minor' => $line['total_minor'],
            ]);
            foreach ($line['adjustments'] as $adjustment) {
                DB::table('pricing_adjustments')->insert([
                    'pricing_calculation_id' => $calculationId,
                    'pricing_calculation_line_id' => $lineId,
                    'scope' => $adjustment['scope'],
                    'kind' => $adjustment['kind'],
                    'method' => $adjustment['method'],
                    'code' => $adjustment['code'],
                    'requested_rate_ppm' => $adjustment['requested_rate_ppm'],
                    'requested_amount_minor' => $adjustment['requested_amount_minor'],
                    'applied_amount_minor' => $adjustment['applied_amount_minor'],
                    'actor_id' => $actor->id,
                    'approval_id' => $adjustment['approval_id'],
                    'reason' => $adjustment['reason'],
                ]);
                if ($adjustment['kind'] === 'override') {
                    $this->audit->record($actor->id, 'price_override_applied', 'pricing_calculation', $calculationId, [
                        'line_key' => $line['line_key'],
                        'resolved_unit_price_minor' => $line['resolved_unit_price_minor'],
                        'unit_price_minor' => $line['unit_price_minor'],
                        'approval_id' => $adjustment['approval_id'],
                        'reason' => $adjustment['reason'],
                    ]);
                }
            }
        }

        $this->audit->record($actor->id, 'calculation_snapshot_preserved', 'pricing_calculation', $calculationId, [
            'calculation_version' => $calculation['calculation_version'],
            'input_hash' => $calculation['input_hash'],
            'payable_minor' => $calculation['payable_minor'],
        ]);

        return $calculationId;
    }
}
