<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('credit_notes', function (Blueprint $table) {
            $table->foreignId('customer_id')->nullable()->change();
        });
        Schema::table('customer_return_lines', function (Blueprint $table) {
            $table->unsignedBigInteger('credited_minor')->default(0)->after('rejected_quantity');
            $table->json('sellable_serial_holding_ids')->nullable()->after('serial_holding_ids');
            $table->json('damaged_serial_holding_ids')->nullable()->after('sellable_serial_holding_ids');
            $table->foreignId('received_by')->nullable()->after('damaged_serial_holding_ids')->constrained('users')->restrictOnDelete();
            $table->timestamp('received_at')->nullable()->after('received_by');
        });
        $keepsAllocationIndex = Schema::hasIndex('return_cost_restorations', 'return_cost_allocation_index');
        Schema::table('return_cost_restorations', function (Blueprint $table) use ($keepsAllocationIndex) {
            $table->string('condition', 16)->default('sellable')->after('cost_minor');
            $table->index('customer_return_line_id', 'return_cost_return_line_index');
            if (! $keepsAllocationIndex) {
                $table->index('inventory_cost_allocation_id', 'return_cost_allocation_index');
            }
        });
        Schema::table('return_cost_restorations', function (Blueprint $table) {
            $table->dropUnique('return_cost_once');
            $table->unique(['customer_return_line_id', 'inventory_cost_allocation_id', 'condition'], 'return_cost_condition_once');
        });
    }

    public function down(): void
    {
        Schema::table('return_cost_restorations', function (Blueprint $table) {
            $table->dropUnique('return_cost_condition_once');
            $table->unique(['customer_return_line_id', 'inventory_cost_allocation_id'], 'return_cost_once');
            $table->dropIndex('return_cost_return_line_index');
            // return_cost_allocation_index is kept: MariaDB/MySQL removed the implicit foreign-key index
            // on inventory_cost_allocation_id when it was added, so the foreign key now depends on it.
            $table->dropColumn('condition');
        });
        Schema::table('customer_return_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('received_by');
            $table->dropColumn(['credited_minor', 'sellable_serial_holding_ids', 'damaged_serial_holding_ids', 'received_at']);
        });
        Schema::table('credit_notes', function (Blueprint $table) {
            $table->foreignId('customer_id')->nullable(false)->change();
        });
    }
};
