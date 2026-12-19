<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * NFR-01: counter scans and per-item availability run per request at 25,000 SKUs, so the exact-code and
 * per-variant opening balance lookups need their own indexes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('opening_stock', function (Blueprint $table) {
            $table->index(['location_id', 'item_variant_id'], 'opening_stock_variant_lookup');
        });
        Schema::table('item_identifiers', function (Blueprint $table) {
            $table->index(['normalized_value', 'active'], 'item_identifiers_code_lookup');
        });
        Schema::table('stock_serial_holdings', function (Blueprint $table) {
            $table->index(['normalized_serial', 'location_id'], 'serial_holdings_code_lookup');
        });
    }

    public function down(): void
    {
        Schema::table('stock_serial_holdings', fn (Blueprint $table) => $table->dropIndex('serial_holdings_code_lookup'));
        Schema::table('item_identifiers', fn (Blueprint $table) => $table->dropIndex('item_identifiers_code_lookup'));
        Schema::table('opening_stock', fn (Blueprint $table) => $table->dropIndex('opening_stock_variant_lookup'));
    }
};
