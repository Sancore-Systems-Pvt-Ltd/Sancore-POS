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
        Schema::create('parties', function (Blueprint $table) {
            $table->id();
            $table->string('type', 16); // individual|business
            $table->string('display_name', 160);
            $table->string('legal_name', 200)->nullable();
            $table->string('normalized_name', 160)->index();
            $table->boolean('active')->default(true);
            $table->timestamp('deactivated_at')->nullable();
            $table->foreignId('deactivated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('party_contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('party_id')->constrained()->restrictOnDelete();
            $table->string('type', 16); // email|phone|other
            $table->string('label', 50)->nullable();
            $table->string('value', 190);
            $table->string('normalized_value', 190)->index();
            $table->boolean('primary')->default(false);
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->index(['party_id', 'type', 'active']);
        });

        Schema::create('party_addresses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('party_id')->constrained()->restrictOnDelete();
            $table->string('type', 16); // billing|shipping|general
            $table->string('label', 50)->nullable();
            $table->string('line_1', 190);
            $table->string('line_2', 190)->nullable();
            $table->string('city', 100)->nullable();
            $table->string('region', 100)->nullable();
            $table->string('postal_code', 24)->nullable();
            $table->char('country_code', 2)->default('LK');
            $table->boolean('primary')->default(false);
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->index(['party_id', 'type', 'active']);
        });

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('party_id')->constrained()->restrictOnDelete();
            $table->string('account_number', 40)->unique();
            $table->unsignedSmallInteger('terms_days')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->index(['party_id', 'active']);
        });

        Schema::table('suppliers', function (Blueprint $table) {
            $table->foreignId('party_id')->nullable()->after('id')->constrained('parties')->restrictOnDelete();
            $table->unsignedSmallInteger('payment_terms_days')->default(0)->after('name');
            $table->string('tax_reference', 80)->nullable()->after('payment_terms_days');
        });

        $this->backfillSupplierParties();

        Schema::create('customer_credit_policies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->boolean('eligible')->default(false);
            $table->unsignedBigInteger('credit_limit_minor')->default(0);
            $table->unsignedSmallInteger('due_period_days')->default(0);
            $table->boolean('on_hold')->default(false);
            $table->string('hold_reason', 255)->nullable();
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['customer_id', 'effective_from', 'effective_to'], 'customer_credit_policy_resolution');
        });

        Schema::create('party_duplicate_warnings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('party_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('candidate_party_id')->constrained('parties')->restrictOnDelete();
            $table->json('signals');
            $table->string('status', 24)->default('open');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_reason', 255)->nullable();
            $table->dateTime('created_at');
        });

        Schema::create('customer_price_list_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('price_list_id')->constrained()->restrictOnDelete();
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['customer_id', 'active', 'effective_from'], 'customer_price_list_resolution');
        });

        $this->createReceivableLedger();
        $this->createPayableLedger();

        Schema::create('party_audit_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('action', 80);
            $table->string('subject_type', 40);
            $table->unsignedBigInteger('subject_id');
            $table->json('details');
            $table->dateTime('created_at');
            $table->index(['subject_type', 'subject_id', 'created_at'], 'party_audit_subject_index');
        });

        Schema::table('setup_sales', function (Blueprint $table) {
            $table->foreignId('customer_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('settlement_type', 16)->default('tender');
            $table->date('due_date')->nullable();
            $table->foreignId('delivery_address_id')->nullable()->constrained('party_addresses')->restrictOnDelete();
        });

        (new IdentitySeeder)->run();
    }

    public function down(): void
    {
        Schema::table('setup_sales', function (Blueprint $table) {
            $table->dropConstrainedForeignId('delivery_address_id');
            $table->dropColumn('due_date');
            $table->dropColumn('settlement_type');
            $table->dropConstrainedForeignId('customer_id');
        });
        Schema::dropIfExists('party_audit_events');
        Schema::dropIfExists('supplier_payable_allocations');
        Schema::dropIfExists('supplier_payable_entries');
        Schema::dropIfExists('customer_receivable_allocations');
        Schema::dropIfExists('customer_receivable_entries');
        Schema::dropIfExists('customer_price_list_assignments');
        Schema::dropIfExists('party_duplicate_warnings');
        Schema::dropIfExists('customer_credit_policies');
        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('party_id');
            $table->dropColumn(['payment_terms_days', 'tax_reference']);
        });
        Schema::dropIfExists('customers');
        Schema::dropIfExists('party_addresses');
        Schema::dropIfExists('party_contacts');
        Schema::dropIfExists('parties');
    }

    private function backfillSupplierParties(): void
    {
        foreach (DB::table('suppliers')->orderBy('id')->get() as $supplier) {
            $partyId = DB::table('parties')->insertGetId([
                'type' => 'business',
                'display_name' => $supplier->name,
                'legal_name' => $supplier->name,
                'normalized_name' => mb_strtolower(trim((string) $supplier->name)),
                'active' => $supplier->active,
                'created_at' => $supplier->created_at ?? now(),
                'updated_at' => $supplier->updated_at ?? now(),
            ]);
            DB::table('suppliers')->where('id', $supplier->id)->update(['party_id' => $partyId]);
        }
    }

    private function createReceivableLedger(): void
    {
        Schema::create('customer_receivable_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->string('kind', 20); // invoice|payment|credit|advance|opening
            $table->string('direction', 8); // debit|credit
            $table->string('document_number', 64);
            $table->string('source_type', 50)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->date('effective_date');
            $table->date('due_date')->nullable();
            $table->char('currency', 3);
            $table->unsignedBigInteger('amount_minor');
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('created_at');
            $table->index(['customer_id', 'effective_date']);
            $table->unique(['source_type', 'source_id', 'kind'], 'customer_receivable_source_unique');
        });
        Schema::create('customer_receivable_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('debit_entry_id')->constrained('customer_receivable_entries')->restrictOnDelete();
            $table->foreignId('credit_entry_id')->constrained('customer_receivable_entries')->restrictOnDelete();
            $table->unsignedBigInteger('amount_minor');
            $table->date('effective_date');
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('created_at');
            $table->unique(['debit_entry_id', 'credit_entry_id'], 'customer_receivable_allocation_unique');
        });
    }

    private function createPayableLedger(): void
    {
        Schema::create('supplier_payable_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->string('kind', 20); // bill|payment|credit|advance|opening
            $table->string('direction', 8); // debit|credit
            $table->string('document_number', 64);
            $table->string('source_type', 50)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->date('effective_date');
            $table->date('due_date')->nullable();
            $table->char('currency', 3);
            $table->unsignedBigInteger('amount_minor');
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('created_at');
            $table->index(['supplier_id', 'effective_date']);
            $table->unique(['source_type', 'source_id', 'kind'], 'supplier_payable_source_unique');
        });
        Schema::create('supplier_payable_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('debit_entry_id')->constrained('supplier_payable_entries')->restrictOnDelete();
            $table->foreignId('credit_entry_id')->constrained('supplier_payable_entries')->restrictOnDelete();
            $table->unsignedBigInteger('amount_minor');
            $table->date('effective_date');
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('created_at');
            $table->unique(['debit_entry_id', 'credit_entry_id'], 'supplier_payable_allocation_unique');
        });
    }
};
