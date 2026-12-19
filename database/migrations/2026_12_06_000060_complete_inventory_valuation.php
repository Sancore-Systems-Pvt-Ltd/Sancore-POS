<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('valuation_adjustments', function (Blueprint $table) {
            $table->foreignId('supplier_bill_line_id')->nullable()->after('inventory_cost_layer_id')->constrained()->restrictOnDelete();
            $table->date('effective_date')->nullable()->after('reason');
        });
        Schema::table('reporting_periods', function (Blueprint $table) {
            $table->string('name', 100)->nullable()->after('id');
            $table->text('closing_note')->nullable()->after('closed_at');
        });
    }

    public function down(): void
    {
        Schema::table('reporting_periods', fn (Blueprint $table) => $table->dropColumn(['name', 'closing_note']));
        Schema::table('valuation_adjustments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('supplier_bill_line_id');
            $table->dropColumn('effective_date');
        });
    }
};
