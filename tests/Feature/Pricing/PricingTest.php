<?php

namespace Tests\Feature\Pricing;

use App\Domain\Identity\Enums\RoleCode;
use App\Domain\Pricing\Actions\PreservePricingSnapshot;
use App\Domain\Pricing\Services\PriceResolver;
use App\Domain\Pricing\Services\PricingCalculator;
use App\Models\User;
use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PricingTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_price_priority_effective_dates_and_overlap_are_enforced(): void
    {
        $admin = $this->userWithRole(RoleCode::Administrator);
        $variant = $this->variant('PRC-001', 1000);

        $standard = $this->actingAs($admin)->postJson('/pricing/price-lists', [
            'code' => 'LOYALTY', 'name' => 'Loyalty customers', 'kind' => 'customer', 'priority' => 100,
            'currency' => 'LKR', 'effective_from' => '2026-01-01', 'active' => true,
        ])->assertCreated()->json('data.id');
        $vip = $this->postJson('/pricing/price-lists', [
            'code' => 'VIP', 'name' => 'VIP customers', 'kind' => 'customer', 'priority' => 200,
            'currency' => 'LKR', 'effective_from' => '2026-01-01', 'active' => true,
        ])->assertCreated()->json('data.id');
        $this->postJson('/pricing/entries', $this->entry($standard, $variant, 900, '2026-01-01'))
            ->assertCreated();
        $this->postJson('/pricing/entries', $this->entry($vip, $variant, 800, '2026-06-01'))
            ->assertCreated();

        $resolver = app(PriceResolver::class);
        self::assertSame(1000, (int) $resolver->resolve($variant, '2026-07-01')->unit_price_minor);
        self::assertSame(900, (int) $resolver->resolve($variant, '2026-05-01', [$standard, $vip])->unit_price_minor);
        $resolved = $resolver->resolve($variant, '2026-07-01', [$standard, $vip]);
        self::assertSame(800, (int) $resolved->unit_price_minor);
        self::assertSame('VIP', $resolved->price_list_code);

        $this->postJson('/pricing/entries', $this->entry($vip, $variant, 750, '2026-06-15'))
            ->assertConflict()->assertJsonPath('code', 'price_period_overlap');
        $this->assertDatabaseCount('price_entries', 3);
    }

    public function test_document_discount_uses_deterministic_allocation_and_snapshot_is_immutable(): void
    {
        $admin = $this->userWithRole(RoleCode::Administrator);
        DB::table('business_settings')->where('id', 1)->update([
            'currency' => 'LKR', 'max_discount_percent' => 100, 'rounding_increment_minor' => 1,
        ]);
        $variant = $this->variant('PRC-ALLOC', 100);
        $calculation = app(PricingCalculator::class)->calculate([
            'lines' => [
                ['line_key' => 'a', 'item_variant_id' => $variant, 'quantity' => '1'],
                ['line_key' => 'b', 'item_variant_id' => $variant, 'quantity' => '1'],
                ['line_key' => 'c', 'item_variant_id' => $variant, 'quantity' => '1'],
            ],
            'document_discount' => ['method' => 'amount', 'amount_minor' => 2],
            'allow_discount' => true,
        ]);

        self::assertSame([1, 1, 0], array_column($calculation['lines'], 'document_discount_minor'));
        self::assertSame(298, $calculation['payable_minor']);
        $snapshot = app(PreservePricingSnapshot::class)->handle($admin, $calculation);
        DB::table('price_entries')->where('item_variant_id', $variant)->update(['unit_price_minor' => 999]);
        $this->assertDatabaseHas('pricing_calculations', ['id' => $snapshot, 'payable_minor' => 298]);
        $this->assertDatabaseHas('pricing_calculation_lines', [
            'pricing_calculation_id' => $snapshot, 'line_key' => 'a',
            'unit_price_minor' => 100, 'document_discount_minor' => 1,
        ]);
    }

    public function test_inclusive_and_exclusive_tax_retain_rate_and_basis(): void
    {
        DB::table('business_settings')->where('id', 1)->update([
            'currency' => 'LKR', 'max_discount_percent' => 100, 'rounding_increment_minor' => 1,
        ]);
        $profile = DB::table('tax_profiles')->insertGetId([
            'code' => 'VAT15', 'name' => 'VAT 15%', 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('tax_rates')->insert([
            'tax_profile_id' => $profile, 'rate_ppm' => 150_000, 'effective_from' => '2026-01-01',
            'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $exclusive = $this->variant('PRC-EX', 1000, 'exclusive', $profile);
        $inclusive = $this->variant('PRC-IN', 1150, 'inclusive', $profile);

        $calculation = app(PricingCalculator::class)->calculate([
            'effective_date' => '2026-12-02',
            'lines' => [
                ['line_key' => 'exclusive', 'item_variant_id' => $exclusive, 'quantity' => '1'],
                ['line_key' => 'inclusive', 'item_variant_id' => $inclusive, 'quantity' => '1'],
            ],
        ]);

        self::assertSame(150, $calculation['lines'][0]['tax_minor']);
        self::assertSame(1150, $calculation['lines'][0]['total_minor']);
        self::assertSame(150, $calculation['lines'][1]['tax_minor']);
        self::assertSame(1150, $calculation['lines'][1]['total_minor']);
        self::assertSame(300, $calculation['tax_minor']);
        self::assertSame(2300, $calculation['payable_minor']);
    }

    public function test_discounts_cannot_make_a_line_negative_and_require_authorization(): void
    {
        DB::table('business_settings')->where('id', 1)->update([
            'currency' => 'LKR', 'max_discount_percent' => 100, 'rounding_increment_minor' => 1,
        ]);
        $variant = $this->variant('PRC-DISC', 100);
        $calculator = app(PricingCalculator::class);

        try {
            $calculator->calculate([
                'lines' => [[
                    'item_variant_id' => $variant, 'quantity' => '1',
                    'line_discount' => ['method' => 'amount', 'amount_minor' => 101],
                ]],
                'allow_discount' => true,
            ]);
            self::fail('An excessive discount should be rejected.');
        } catch (BusinessRuleException $exception) {
            self::assertSame('discount_exceeds_charge', $exception->ruleCode);
        }

        $cashier = $this->userWithRole(RoleCode::Cashier);
        $this->actingAs($cashier)->postJson('/pricing/quote', [
            'lines' => [[
                'item_variant_id' => $variant, 'quantity' => '1',
                'line_discount' => ['method' => 'amount', 'amount_minor' => 1],
            ]],
        ])->assertConflict()->assertJsonPath('code', 'discount_not_authorized');
        $this->postJson('/pricing/price-lists', [
            'code' => 'DENIED', 'name' => 'Denied', 'kind' => 'customer', 'priority' => 1,
            'currency' => 'LKR', 'effective_from' => '2026-01-01',
        ])->assertForbidden();
    }

    public function test_tax_exemption_charges_rounding_and_audit_are_exposed_by_server_quote(): void
    {
        $admin = $this->userWithRole(RoleCode::Administrator);
        DB::table('business_settings')->where('id', 1)->update([
            'currency' => 'LKR', 'max_discount_percent' => 100, 'rounding_increment_minor' => 5,
        ]);
        $variant = $this->variant('PRC-CHARGE', 101);
        $this->actingAs($admin)->postJson('/pricing/tax-exemptions', [
            'code' => 'RELIEF', 'name' => 'Relief', 'reason' => 'Statutory relief',
        ])->assertCreated();
        $this->postJson('/pricing/charges', [
            'code' => 'BAG', 'name' => 'Bag charge', 'scope' => 'line', 'method' => 'amount',
            'amount_minor' => 2, 'taxable' => false,
        ])->assertCreated();
        $quote = $this->postJson('/pricing/quote', [
            'lines' => [[
                'item_variant_id' => $variant, 'quantity' => '1',
                'tax_exemption_code' => 'RELIEF', 'charges' => ['BAG'],
            ]],
        ])->assertOk();

        $quote->assertJsonPath('data.charge_minor', 2)
            ->assertJsonPath('data.tax_minor', 0)
            ->assertJsonPath('data.rounding_adjustment_minor', 2)
            ->assertJsonPath('data.payable_minor', 105)
            ->assertJsonPath('data.lines.0.tax_exemption_code', 'RELIEF');
        $this->assertDatabaseHas('pricing_audit_events', ['action' => 'tax_exemption_created']);
        $this->assertDatabaseHas('pricing_audit_events', ['action' => 'charge_created']);
    }

    private function entry(int $list, int $variant, int $price, string $from): array
    {
        return [
            'price_list_id' => $list, 'item_variant_id' => $variant, 'unit_price_minor' => $price,
            'tax_basis' => 'exclusive', 'effective_from' => $from, 'active' => true,
        ];
    }

    private function variant(string $sku, int $price, string $taxBasis = 'exclusive', ?int $taxProfile = null): int
    {
        $item = DB::table('items')->insertGetId([
            'type' => 'goods', 'name' => $sku, 'category_id' => DB::table('categories')->value('id'),
            'unit_id' => DB::table('units')->value('id'), 'default_sales_price_minor' => $price,
            'default_tracking_mode' => 'quantity', 'returnable' => true, 'active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $variant = DB::table('item_variants')->insertGetId([
            'item_id' => $item, 'sku' => $sku, 'combination_key' => hash('sha256', 'default'),
            'sales_price_minor' => $price, 'tracking_mode' => 'quantity', 'returnable' => true,
            'is_default' => true, 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('price_entries')->insert([
            'price_list_id' => DB::table('pricing_settings')->where('id', 1)->value('default_price_list_id'),
            'item_variant_id' => $variant, 'unit_price_minor' => $price, 'tax_basis' => $taxBasis,
            'tax_profile_id' => $taxProfile, 'effective_from' => '2026-01-01', 'active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $variant;
    }

    private function userWithRole(RoleCode $role): User
    {
        $user = User::factory()->create();
        DB::table('role_assignments')->insert([
            'user_id' => $user->id, 'role_id' => DB::table('roles')->where('code', $role->value)->value('id'),
            'assigned_by' => null, 'assigned_at' => now(),
        ]);

        return $user;
    }
}
