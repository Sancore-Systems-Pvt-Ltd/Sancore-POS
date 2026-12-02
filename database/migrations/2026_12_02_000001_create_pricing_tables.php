<?php

use Database\Seeders\IdentitySeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('price_lists', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 120);
            $table->string('kind', 16); // default|customer
            $table->integer('priority')->default(0);
            $table->char('currency', 3);
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['kind', 'active', 'priority']);
            $table->index(['effective_from', 'effective_to']);
        });

        Schema::create('price_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('price_list_id')->constrained()->restrictOnDelete();
            $table->foreignId('item_variant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('unit_price_minor');
            $table->string('tax_basis', 12); // inclusive|exclusive
            $table->foreignId('tax_profile_id')->nullable()->constrained('tax_profiles')->restrictOnDelete();
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['item_variant_id', 'active', 'effective_from'], 'price_entry_resolution_index');
            $table->index(['price_list_id', 'item_variant_id']);
        });

        Schema::create('tax_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tax_profile_id')->constrained('tax_profiles')->restrictOnDelete();
            $table->unsignedInteger('rate_ppm'); // 1.0 = 1,000,000; 15% = 150,000
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['tax_profile_id', 'active', 'effective_from'], 'tax_rate_resolution_index');
        });

        Schema::create('tax_exemptions', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 120);
            $table->string('reason', 255);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('charge_definitions', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 120);
            $table->string('scope', 16); // line|document
            $table->string('method', 16); // amount|percentage
            $table->unsignedInteger('rate_ppm')->nullable();
            $table->unsignedBigInteger('amount_minor')->nullable();
            $table->boolean('taxable')->default(false);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('pricing_settings', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->foreignId('default_price_list_id')->constrained('price_lists')->restrictOnDelete();
            $table->string('calculation_version', 24)->default('prc-v1');
            $table->timestamps();
        });

        Schema::create('pricing_calculations', function (Blueprint $table) {
            $table->id();
            $table->string('calculation_version', 24);
            $table->char('currency', 3);
            $table->date('effective_date');
            $table->unsignedBigInteger('subtotal_minor');
            $table->unsignedBigInteger('line_discount_minor')->default(0);
            $table->unsignedBigInteger('document_discount_minor')->default(0);
            $table->unsignedBigInteger('charge_minor')->default(0);
            $table->unsignedBigInteger('tax_minor')->default(0);
            $table->bigInteger('rounding_adjustment_minor')->default(0);
            $table->unsignedBigInteger('payable_minor');
            $table->unsignedInteger('rounding_increment_minor');
            $table->char('input_hash', 64);
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
        });

        Schema::create('pricing_calculation_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pricing_calculation_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('line_key', 64);
            $table->foreignId('item_variant_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('sku', 64);
            $table->string('item_name', 160);
            $table->decimal('quantity', 18, 6);
            $table->foreignId('price_entry_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('price_list_code', 40)->nullable();
            $table->string('price_list_name', 120)->nullable();
            $table->unsignedBigInteger('resolved_unit_price_minor');
            $table->unsignedBigInteger('unit_price_minor');
            $table->boolean('price_overridden')->default(false);
            $table->string('tax_basis', 12);
            $table->unsignedBigInteger('base_minor');
            $table->unsignedBigInteger('line_discount_minor')->default(0);
            $table->unsignedBigInteger('document_discount_minor')->default(0);
            $table->unsignedBigInteger('charge_minor')->default(0);
            $table->string('tax_profile_code', 50)->nullable();
            $table->string('tax_profile_name', 120)->nullable();
            $table->unsignedInteger('tax_rate_ppm')->default(0);
            $table->string('tax_exemption_code', 40)->nullable();
            $table->unsignedBigInteger('taxable_minor')->default(0);
            $table->unsignedBigInteger('tax_minor')->default(0);
            $table->unsignedBigInteger('total_minor');

            $table->unique(['pricing_calculation_id', 'line_key'], 'pricing_calculation_line_key_unique');
            $table->index(['pricing_calculation_id', 'position'], 'pricing_calculation_line_order_index');
        });

        Schema::create('pricing_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pricing_calculation_id')->constrained()->restrictOnDelete();
            $table->foreignId('pricing_calculation_line_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('scope', 16);
            $table->string('kind', 16); // discount|charge|override
            $table->string('method', 16); // amount|percentage|allocation
            $table->string('code', 40)->nullable();
            $table->unsignedInteger('requested_rate_ppm')->nullable();
            $table->unsignedBigInteger('requested_amount_minor')->nullable();
            $table->bigInteger('applied_amount_minor');
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('approval_id')->nullable()->constrained('approvals')->restrictOnDelete();
            $table->string('reason', 255)->nullable();
        });

        Schema::create('pricing_audit_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('action', 80);
            $table->string('subject_type', 40);
            $table->unsignedBigInteger('subject_id');
            $table->json('details');
            $table->timestamp('created_at');

            $table->index(['subject_type', 'subject_id', 'created_at'], 'pricing_audit_subject_index');
            $table->index(['action', 'created_at']);
        });

        Schema::table('setup_sales', function (Blueprint $table) {
            $table->foreignId('pricing_calculation_id')->nullable()
                ->constrained('pricing_calculations')->restrictOnDelete();
        });

        $this->seedBaselinePricing();
        $this->backfillLegacyCalculations();
        (new IdentitySeeder)->run();
    }

    private function seedBaselinePricing(): void
    {
        $now = now();
        $settings = DB::table('business_settings')->where('id', 1)->first();
        $currency = strtoupper((string) ($settings?->currency ?: 'LKR'));
        $taxBasis = in_array($settings?->tax_basis, ['inclusive', 'exclusive'], true)
            ? $settings->tax_basis
            : 'exclusive';

        $defaultListId = DB::table('price_lists')->insertGetId([
            'code' => 'RETAIL',
            'name' => 'Default retail',
            'kind' => 'default',
            'priority' => 0,
            'currency' => $currency,
            'effective_from' => '1970-01-01',
            'active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('pricing_settings')->insert([
            'id' => 1,
            'default_price_list_id' => $defaultListId,
            'calculation_version' => 'prc-v1',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $taxProfiles = DB::table('tax_profiles')->orderBy('id')->get();
        foreach ($taxProfiles as $profile) {
            DB::table('tax_rates')->insert([
                'tax_profile_id' => $profile->id,
                'rate_ppm' => 0,
                'effective_from' => '1970-01-01',
                'active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        foreach (DB::table('item_variants')->orderBy('id')->get() as $variant) {
            $taxProfileId = $variant->tax_code === null
                ? null
                : DB::table('tax_profiles')->where('code', $variant->tax_code)->value('id');
            DB::table('price_entries')->insert([
                'price_list_id' => $defaultListId,
                'item_variant_id' => $variant->id,
                'unit_price_minor' => $variant->sales_price_minor,
                'tax_basis' => $taxBasis,
                'tax_profile_id' => $taxProfileId,
                'effective_from' => '1970-01-01',
                'active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    private function backfillLegacyCalculations(): void
    {
        $settings = DB::table('business_settings')->where('id', 1)->first();
        $roundingIncrement = max(1, (int) ($settings?->rounding_increment_minor ?: 1));

        foreach (DB::table('setup_sales')->whereNull('pricing_calculation_id')->orderBy('id')->get() as $sale) {
            $variantId = DB::table('setup_sale_stock_movements as movement')
                ->join('opening_stock as stock', 'stock.id', '=', 'movement.opening_stock_id')
                ->where('movement.sale_id', $sale->id)
                ->value('stock.item_variant_id');
            $priceEntry = $variantId === null ? null : DB::table('price_entries')
                ->join('price_lists', 'price_lists.id', '=', 'price_entries.price_list_id')
                ->where('price_entries.item_variant_id', $variantId)
                ->where('price_lists.kind', 'default')
                ->first(['price_entries.id', 'price_entries.tax_basis', 'price_lists.code', 'price_lists.name']);
            $postedAt = $sale->posted_at ?? now();
            $calculationId = DB::table('pricing_calculations')->insertGetId([
                'calculation_version' => 'legacy-v1',
                'currency' => $sale->currency,
                'effective_date' => substr((string) $postedAt, 0, 10),
                'subtotal_minor' => $sale->total_minor,
                'payable_minor' => $sale->total_minor,
                'rounding_increment_minor' => $roundingIncrement,
                'input_hash' => hash('sha256', 'legacy-setup-sale:'.$sale->id),
                'created_by' => $sale->posted_by,
                'created_at' => $postedAt,
            ]);
            DB::table('pricing_calculation_lines')->insert([
                'pricing_calculation_id' => $calculationId,
                'position' => 0,
                'line_key' => 'legacy-'.$sale->id,
                'item_variant_id' => $variantId,
                'sku' => $sale->sku,
                'item_name' => $sale->item_name,
                'quantity' => number_format((float) $sale->quantity, 6, '.', ''),
                'price_entry_id' => $priceEntry?->id,
                'price_list_code' => $priceEntry?->code,
                'price_list_name' => $priceEntry?->name,
                'resolved_unit_price_minor' => $sale->unit_price_minor,
                'unit_price_minor' => $sale->unit_price_minor,
                'tax_basis' => $priceEntry?->tax_basis ?? 'exclusive',
                'base_minor' => $sale->total_minor,
                'total_minor' => $sale->total_minor,
            ]);
            DB::table('setup_sales')->where('id', $sale->id)->update([
                'pricing_calculation_id' => $calculationId,
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('setup_sales', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pricing_calculation_id');
        });
        Schema::dropIfExists('pricing_audit_events');
        Schema::dropIfExists('pricing_adjustments');
        Schema::dropIfExists('pricing_calculation_lines');
        Schema::dropIfExists('pricing_calculations');
        Schema::dropIfExists('pricing_settings');
        Schema::dropIfExists('charge_definitions');
        Schema::dropIfExists('tax_exemptions');
        Schema::dropIfExists('tax_rates');
        Schema::dropIfExists('price_entries');
        Schema::dropIfExists('price_lists');
    }
};
