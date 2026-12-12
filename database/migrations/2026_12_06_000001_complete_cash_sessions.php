<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #12 Cash sessions: immutable count history, variance review, custody handover,
 * a preserved closing report, and corrections that reference an earlier session.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_settings', function (Blueprint $table) {
            $table->unsignedBigInteger('cash_variance_threshold_minor')->nullable()->after('approval_threshold_minor');
        });

        Schema::table('cash_sessions', function (Blueprint $table) {
            $table->boolean('variance_review_required')->default(false)->after('variance_reason');
            $table->unsignedBigInteger('reviewed_cash_minor')->nullable()->after('reconciliation_note');
            $table->foreignId('handover_to')->nullable()->after('reviewed_cash_minor')->constrained('users')->restrictOnDelete();
            $table->string('handover_reference', 160)->nullable()->after('handover_to');
            $table->json('closing_summary')->nullable()->after('handover_reference');
        });

        Schema::table('cash_movements', function (Blueprint $table) {
            $table->foreignId('related_session_id')->nullable()->after('cash_session_id')
                ->constrained('cash_sessions')->restrictOnDelete();
        });

        Schema::create('cash_session_counts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cash_session_id')->constrained()->restrictOnDelete();
            $table->string('count_role', 16); // cashier | reviewer
            $table->unsignedBigInteger('expected_minor');
            $table->unsignedBigInteger('actual_minor');
            $table->bigInteger('variance_minor');
            $table->text('reason')->nullable();
            $table->foreignId('counted_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['cash_session_id', 'count_role']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_session_counts');
        Schema::table('cash_movements', function (Blueprint $table) {
            $table->dropForeign(['related_session_id']);
            $table->dropColumn('related_session_id');
        });
        Schema::table('cash_sessions', function (Blueprint $table) {
            $table->dropForeign(['handover_to']);
            $table->dropColumn(['variance_review_required', 'reviewed_cash_minor', 'handover_to', 'handover_reference', 'closing_summary']);
        });
        Schema::table('business_settings', function (Blueprint $table) {
            $table->dropColumn('cash_variance_threshold_minor');
        });
    }
};
