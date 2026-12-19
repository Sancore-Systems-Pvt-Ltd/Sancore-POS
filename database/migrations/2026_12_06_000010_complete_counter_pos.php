<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #8 Counter POS: held-cart quote snapshots for recall review, receipt print/reprint history,
 * and the operator who owns each idempotent completion request (for status recovery).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('held_carts', function (Blueprint $table) {
            $table->unsignedBigInteger('quote_total_minor')->nullable()->after('status');
            $table->json('quote_snapshot')->nullable()->after('quote_total_minor');
            $table->json('document_discount')->nullable()->after('quote_snapshot');
            $table->timestamp('abandoned_at')->nullable()->after('converted_at');
        });

        Schema::table('pos_completion_requests', function (Blueprint $table) {
            $table->foreignId('operator_id')->nullable()->after('request_hash')->constrained('users')->restrictOnDelete();
        });

        Schema::create('receipt_print_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_invoice_id')->constrained()->restrictOnDelete();
            $table->string('print_kind', 16); // original | reprint
            $table->unsignedInteger('copy_number');
            $table->text('reason')->nullable();
            $table->foreignId('register_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('printed_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['sales_invoice_id', 'copy_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('receipt_print_events');
        Schema::table('pos_completion_requests', function (Blueprint $table) {
            $table->dropForeign(['operator_id']);
            $table->dropColumn('operator_id');
        });
        Schema::table('held_carts', function (Blueprint $table) {
            $table->dropColumn(['quote_total_minor', 'quote_snapshot', 'document_discount', 'abandoned_at']);
        });
    }
};
