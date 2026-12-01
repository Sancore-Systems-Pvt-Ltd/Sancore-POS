<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->string('code', 32)->unique();
            $table->string('name', 160);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('tax_profiles', function (Blueprint $table) {
            $table->id();
            $table->string('code', 50)->unique();
            $table->string('name', 120);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('categories')->restrictOnDelete();
            $table->string('name', 120);
            $table->string('normalized_name', 120);
            $table->string('root_name_key', 120)->nullable()->unique();
            $table->text('description')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->unique(['parent_id', 'normalized_name']);
            $table->index(['parent_id', 'active', 'name']);
        });

        Schema::create('brands', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('normalized_name', 120)->unique();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('units', function (Blueprint $table) {
            $table->id();
            $table->string('code', 24)->unique();
            $table->string('name', 80);
            $table->boolean('allows_fractional')->default(false);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('catalogue_settings', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedSmallInteger('max_images_per_variant')->default(8);
            $table->unsignedBigInteger('max_image_bytes')->default(5242880);
            $table->json('accepted_image_mime_types');
            $table->timestamps();
        });

        DB::table('catalogue_settings')->insert([
            'id' => 1,
            'accepted_image_mime_types' => json_encode(['image/jpeg', 'image/png', 'image/webp'], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Schema::create('items', function (Blueprint $table) {
            $table->id();
            $table->string('type', 16);
            $table->string('name', 160)->index();
            $table->text('description')->nullable();
            $table->foreignId('category_id')->constrained()->restrictOnDelete();
            $table->foreignId('brand_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('unit_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('default_sales_price_minor');
            $table->unsignedBigInteger('default_purchase_price_minor')->nullable();
            $table->string('default_tax_code', 50)->nullable();
            $table->string('default_tracking_mode', 16);
            $table->decimal('default_reorder_level', 18, 6)->nullable();
            $table->foreignId('preferred_supplier_id')->nullable()->constrained('suppliers')->restrictOnDelete();
            $table->boolean('returnable')->default(true);
            $table->unsignedInteger('warranty_duration_days')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamp('deactivated_at')->nullable();
            $table->foreignId('deactivated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['category_id', 'active']);
        });

        Schema::create('item_attributes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('item_id')->constrained()->restrictOnDelete();
            $table->string('name', 80);
            $table->string('normalized_name', 80);
            $table->unsignedSmallInteger('position');
            $table->timestamps();

            $table->unique(['item_id', 'normalized_name']);
        });

        Schema::create('item_attribute_values', function (Blueprint $table) {
            $table->id();
            $table->foreignId('item_attribute_id')->constrained()->restrictOnDelete();
            $table->string('value', 120);
            $table->string('normalized_value', 120);
            $table->unsignedSmallInteger('position');
            $table->timestamps();

            $table->unique(['item_attribute_id', 'normalized_value']);
        });

        Schema::create('item_variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('item_id')->constrained()->restrictOnDelete();
            $table->string('sku', 64)->unique();
            $table->char('combination_key', 64);
            $table->unsignedBigInteger('sales_price_minor');
            $table->unsignedBigInteger('purchase_price_minor')->nullable();
            $table->string('tax_code', 50)->nullable();
            $table->string('tracking_mode', 16);
            $table->decimal('reorder_level', 18, 6)->nullable();
            $table->foreignId('preferred_supplier_id')->nullable()->constrained('suppliers')->restrictOnDelete();
            $table->boolean('returnable')->default(true);
            $table->unsignedInteger('warranty_duration_days')->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->unique(['item_id', 'combination_key']);
            $table->index(['item_id', 'active']);
        });

        Schema::create('item_variant_values', function (Blueprint $table) {
            $table->foreignId('item_variant_id')->constrained()->restrictOnDelete();
            $table->foreignId('item_attribute_value_id')->constrained()->restrictOnDelete();
            $table->primary(['item_variant_id', 'item_attribute_value_id']);
        });

        Schema::create('item_identifiers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('item_variant_id')->constrained()->restrictOnDelete();
            $table->string('type', 24);
            $table->string('value', 120);
            $table->string('normalized_value', 120);
            $table->string('active_lookup_key', 160)->nullable()->unique();
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->index(['item_variant_id', 'type', 'active']);
            $table->index(['type', 'normalized_value']);
        });

        Schema::create('product_images', function (Blueprint $table) {
            $table->id();
            $table->foreignId('item_variant_id')->constrained()->restrictOnDelete();
            $table->string('disk', 32);
            $table->string('path');
            $table->string('original_name');
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('bytes');
            $table->string('alt_text', 255)->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['item_variant_id', 'sort_order']);
        });

        Schema::create('catalogue_audit_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('action', 80);
            $table->string('subject_type', 50);
            $table->unsignedBigInteger('subject_id');
            $table->json('details');
            $table->timestamp('created_at');

            $table->index(['subject_type', 'subject_id', 'created_at']);
            $table->index(['action', 'created_at']);
        });

        Schema::table('opening_stock', function (Blueprint $table) {
            $table->foreignId('item_variant_id')->nullable()->after('location_id')
                ->constrained('item_variants')->restrictOnDelete();
            $table->index(['item_variant_id', 'location_id']);
        });

        $this->seedFoundationsAndLinkOpeningStock();
    }

    public function down(): void
    {
        Schema::table('opening_stock', function (Blueprint $table) {
            $table->dropForeign(['item_variant_id']);
            $table->dropIndex(['item_variant_id', 'location_id']);
            $table->dropColumn('item_variant_id');
        });

        Schema::dropIfExists('catalogue_audit_events');
        Schema::dropIfExists('product_images');
        Schema::dropIfExists('item_identifiers');
        Schema::dropIfExists('item_variant_values');
        Schema::dropIfExists('item_variants');
        Schema::dropIfExists('item_attribute_values');
        Schema::dropIfExists('item_attributes');
        Schema::dropIfExists('items');
        Schema::dropIfExists('catalogue_settings');
        Schema::dropIfExists('units');
        Schema::dropIfExists('brands');
        Schema::dropIfExists('categories');
        Schema::dropIfExists('tax_profiles');
        Schema::dropIfExists('suppliers');
    }

    private function seedFoundationsAndLinkOpeningStock(): void
    {
        $now = now();
        $categoryId = DB::table('categories')->insertGetId([
            'name' => 'Legacy imports',
            'normalized_name' => 'legacy imports',
            'root_name_key' => 'legacy imports',
            'description' => 'Items migrated from baseline opening stock.',
            'active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $unitId = DB::table('units')->insertGetId([
            'code' => 'EA',
            'name' => 'Each',
            'allows_fractional' => false,
            'active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('tax_profiles')->insert([
            'code' => 'NO_TAX',
            'name' => 'No tax',
            'active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $legacyStock = DB::table('opening_stock')->orderBy('id')->get()
            ->groupBy(fn ($row): string => strtoupper(trim((string) $row->sku)));
        foreach ($legacyStock as $sku => $rows) {
            $first = $rows->first();
            $itemId = DB::table('items')->insertGetId([
                'type' => 'goods',
                'name' => $first->name,
                'category_id' => $categoryId,
                'unit_id' => $unitId,
                'default_sales_price_minor' => (int) ($first->selling_price_minor ?? 0),
                'default_purchase_price_minor' => (int) $first->unit_cost_minor,
                'default_tax_code' => 'NO_TAX',
                'default_tracking_mode' => 'quantity',
                'returnable' => true,
                'active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $variantId = DB::table('item_variants')->insertGetId([
                'item_id' => $itemId,
                'sku' => strtoupper((string) $sku),
                'combination_key' => hash('sha256', 'default'),
                'sales_price_minor' => (int) ($first->selling_price_minor ?? 0),
                'purchase_price_minor' => (int) $first->unit_cost_minor,
                'tax_code' => 'NO_TAX',
                'tracking_mode' => 'quantity',
                'returnable' => true,
                'is_default' => true,
                'active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('opening_stock')->whereIn('id', $rows->pluck('id'))->update(['item_variant_id' => $variantId]);
        }
    }
};
