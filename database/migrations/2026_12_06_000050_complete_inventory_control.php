<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_serial_holdings', function (Blueprint $table) {
            $table->foreignId('receipt_serial_id')->nullable()->change();
        });
        Schema::table('stock_count_lines', function (Blueprint $table) {
            $table->json('serial_resolution')->nullable()->after('reason');
        });
        Schema::table('stock_counts', function (Blueprint $table) {
            $table->unsignedBigInteger('snapshot_movement_id')->nullable()->after('snapshot_at');
        });
        Schema::table('stock_adjustments', function (Blueprint $table) {
            $table->decimal('before_quantity', 18, 6)->nullable()->after('quantity');
            $table->decimal('after_quantity', 18, 6)->nullable()->after('before_quantity');
        });
        Schema::create('stock_condition_changes', function (Blueprint $table) {
            $table->id();
            $table->uuid('posting_key')->unique();
            $table->string('number', 64)->unique();
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->foreignId('item_variant_id')->constrained()->restrictOnDelete();
            $table->string('action', 20);
            $table->string('from_condition', 20);
            $table->string('to_condition', 20)->nullable();
            $table->decimal('quantity', 18, 6);
            $table->bigInteger('value_minor')->nullable();
            $table->json('serial_holding_ids')->nullable();
            $table->text('reason');
            $table->foreignId('approval_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('stock_adjustment_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('posted_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('posted_at')->useCurrent();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['location_id', 'item_variant_id', 'posted_at'], 'condition_change_history');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_condition_changes');
        Schema::table('stock_adjustments', fn (Blueprint $table) => $table->dropColumn(['before_quantity', 'after_quantity']));
        Schema::table('stock_count_lines', fn (Blueprint $table) => $table->dropColumn('serial_resolution'));
        Schema::table('stock_counts', fn (Blueprint $table) => $table->dropColumn('snapshot_movement_id'));
        Schema::table('stock_serial_holdings', function (Blueprint $table) {
            $table->foreignId('receipt_serial_id')->nullable(false)->change();
        });
    }
};
