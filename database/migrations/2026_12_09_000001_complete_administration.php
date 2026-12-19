<?php

use Database\Seeders\IdentitySeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Issue #16 (FR-ADM-01 to FR-ADM-07, NFR-13, NFR-20):
 * - one read-only audit log view over every module's audit table, with the tables made append-only;
 * - recorded reopening of closed reporting periods;
 * - shared, permission-scoped attachments for parties and transactions, with configurable limits.
 */
return new class extends Migration
{
    /** Module audit tables and how each maps onto the unified audit log. */
    private const SOURCES = [
        'setup_audit_events' => ['module' => "'SET'", 'subject_type' => 'subject_type', 'subject_id' => 'subject_id'],
        'identity_audit_events' => ['module' => "'IAM'", 'subject_type' => "'user'", 'subject_id' => 'subject_user_id'],
        'catalogue_audit_events' => ['module' => "'CAT'", 'subject_type' => 'subject_type', 'subject_id' => 'subject_id'],
        'pricing_audit_events' => ['module' => "'PRC'", 'subject_type' => 'subject_type', 'subject_id' => 'subject_id'],
        'party_audit_events' => ['module' => "'PAR'", 'subject_type' => 'subject_type', 'subject_id' => 'subject_id'],
        'purchasing_audit_events' => ['module' => "'PUR'", 'subject_type' => 'subject_type', 'subject_id' => 'subject_id'],
        'supplier_billing_audit_events' => ['module' => "'BIL'", 'subject_type' => 'subject_type', 'subject_id' => 'subject_id'],
        'operations_audit_events' => ['module' => 'module', 'subject_type' => 'subject_type', 'subject_id' => 'subject_id'],
    ];

    public function up(): void
    {
        Schema::table('reporting_periods', function (Blueprint $table) {
            $table->foreignId('reopened_by')->nullable()->after('closing_note')->constrained('users')->restrictOnDelete();
            $table->timestamp('reopened_at')->nullable()->after('reopened_by');
            $table->string('reopen_reason', 500)->nullable()->after('reopened_at');
            $table->unsignedInteger('reopen_count')->default(0)->after('reopen_reason');
            $table->boolean('revaluation_required')->default(false)->after('reopen_count');
        });

        Schema::table('business_settings', function (Blueprint $table) {
            $table->unsignedInteger('attachment_max_kb')->default(10240)->after('cash_variance_threshold_minor');
            $table->string('attachment_types', 255)->default('pdf,jpg,jpeg,png,csv,xlsx,docx,txt')->after('attachment_max_kb');
        });

        Schema::create('attachments', function (Blueprint $table) {
            $table->id();
            $table->string('parent_type', 40);
            $table->unsignedBigInteger('parent_id');
            $table->string('disk', 32);
            $table->string('path', 500);
            $table->string('original_name', 255);
            $table->string('extension', 16);
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('bytes');
            $table->char('sha256', 64);
            $table->string('description', 255)->nullable();
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->foreignId('removed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('removed_at')->nullable();
            $table->string('removal_reason', 255)->nullable();
            $table->index(['parent_type', 'parent_id', 'removed_at'], 'attachment_parent_index');
        });

        $this->createAuditView();
        $this->protectAuditTables();

        (new IdentitySeeder)->run();
    }

    public function down(): void
    {
        foreach (array_keys(self::SOURCES) as $table) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$table}_no_update");
            DB::unprepared("DROP TRIGGER IF EXISTS {$table}_no_delete");
        }
        DB::statement('DROP VIEW IF EXISTS audit_log');
        Schema::dropIfExists('attachments');
        Schema::table('business_settings', fn (Blueprint $table) => $table->dropColumn(['attachment_max_kb', 'attachment_types']));
        Schema::table('reporting_periods', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reopened_by');
            $table->dropColumn(['reopened_at', 'reopen_reason', 'reopen_count', 'revaluation_required']);
        });
    }

    private function createAuditView(): void
    {
        $selects = [];
        foreach (self::SOURCES as $table => $map) {
            $selects[] = "SELECT '{$table}' AS source, id AS event_id, {$map['module']} AS module, actor_id, action, "
                ."{$map['subject_type']} AS subject_type, {$map['subject_id']} AS subject_id, details, created_at FROM {$table}";
        }
        DB::statement('CREATE OR REPLACE VIEW audit_log AS '.implode(' UNION ALL ', $selects));
    }

    /** NFR-20: audit evidence is append-only; ordinary users and the application cannot change or delete it. */
    private function protectAuditTables(): void
    {
        foreach (array_keys(self::SOURCES) as $table) {
            foreach (['update' => 'UPDATE', 'delete' => 'DELETE'] as $suffix => $event) {
                DB::unprepared("DROP TRIGGER IF EXISTS {$table}_no_{$suffix}");
                DB::unprepared("CREATE TRIGGER {$table}_no_{$suffix} BEFORE {$event} ON {$table} FOR EACH ROW "
                    ."SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Audit events are append-only.'");
            }
        }
    }
};
