<?php

use Database\Seeders\IdentitySeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->createIfMissing('supplier_billing_sequences', function (Blueprint $table) {
            $table->string('document_type', 20)->primary();
            $table->unsignedBigInteger('next_number')->default(1);
        });

        $this->createIfMissing('supplier_bills', function (Blueprint $table) {
            $table->id();
            $table->string('number', 64)->nullable()->unique();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->string('supplier_invoice_number', 120);
            $table->string('normalized_invoice_number', 120);
            $table->date('bill_date');
            $table->date('due_date');
            $table->string('status', 24)->default('draft');
            $table->char('currency', 3);
            $table->unsignedBigInteger('subtotal_minor')->default(0);
            $table->unsignedBigInteger('tax_minor')->default(0);
            $table->bigInteger('adjustment_minor')->default(0);
            $table->unsignedBigInteger('total_minor')->default(0);
            $table->text('notes')->nullable();
            $table->foreignId('duplicate_of_id')->nullable()->constrained('supplier_bills')->restrictOnDelete();
            $table->string('duplicate_resolution', 500)->nullable();
            $table->foreignId('duplicate_resolved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('duplicate_resolved_at')->nullable();
            $table->string('mismatch_resolution', 500)->nullable();
            $table->foreignId('mismatch_resolved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('mismatch_resolved_at')->nullable();
            $table->foreignId('payable_entry_id')->nullable()->constrained('supplier_payable_entries')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('posted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();
            $table->index(['supplier_id', 'normalized_invoice_number'], 'supplier_bill_duplicate_lookup');
            $table->index(['supplier_id', 'status', 'due_date']);
        });

        $this->createIfMissing('supplier_bill_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_bill_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('line_number');
            $table->string('line_type', 16); // item|expense
            $table->foreignId('item_variant_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('expense_account', 80)->nullable();
            $table->string('description', 500);
            $table->decimal('quantity', 18, 6);
            $table->unsignedBigInteger('unit_rate_minor');
            $table->unsignedBigInteger('subtotal_minor');
            $table->unsignedBigInteger('tax_minor')->default(0);
            $table->bigInteger('adjustment_minor')->default(0);
            $table->unsignedBigInteger('total_minor');
            $table->foreignId('purchase_order_line_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('goods_receipt_line_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('match_status', 20)->default('not_applicable');
            $table->json('match_details')->nullable();
            $table->timestamps();
            $table->unique(['supplier_bill_id', 'line_number']);
            $table->index(['goods_receipt_line_id', 'supplier_bill_id'], 'bill_receipt_line_lookup');
        });

        $this->createIfMissing('supplier_bill_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_bill_id')->constrained()->restrictOnDelete();
            $table->string('disk', 32);
            $table->string('path', 500);
            $table->string('original_name', 255);
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('bytes');
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->dateTime('created_at');
        });

        $this->createIfMissing('supplier_payments', function (Blueprint $table) {
            $table->id();
            $table->string('number', 64)->unique();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->date('payment_date');
            $table->string('method', 32);
            $table->string('account', 100);
            $table->string('reference', 120)->nullable();
            $table->char('currency', 3);
            $table->unsignedBigInteger('amount_minor');
            $table->unsignedBigInteger('allocated_minor')->default(0);
            $table->unsignedBigInteger('advance_minor')->default(0);
            $table->string('status', 20)->default('posted');
            $table->foreignId('payment_entry_id')->nullable()->constrained('supplier_payable_entries')->restrictOnDelete();
            $table->foreignId('advance_entry_id')->nullable()->constrained('supplier_payable_entries')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->index(['supplier_id', 'payment_date']);
        });

        $this->createIfMissing('supplier_payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_payment_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_bill_id')->constrained()->restrictOnDelete();
            $table->foreignId('payable_allocation_id')->constrained('supplier_payable_allocations')->restrictOnDelete();
            $table->unsignedBigInteger('amount_minor');
            $table->timestamp('reversed_at')->nullable();
            $table->index(['supplier_payment_id', 'supplier_bill_id'], 'supplier_payment_bill_lookup');
        });

        $this->createIfMissing('supplier_returns', function (Blueprint $table) {
            $table->id();
            $table->string('number', 64)->unique();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->date('return_date');
            $table->string('dispatch_reference', 120);
            $table->string('reason', 500);
            $table->string('status', 20)->default('draft');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('dispatched_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamps();
        });

        $this->createIfMissing('supplier_return_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_return_id')->constrained()->restrictOnDelete();
            $table->foreignId('goods_receipt_line_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('item_variant_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('line_number');
            $table->decimal('quantity', 18, 6);
            $table->string('condition', 20)->default('sellable');
            $table->string('notes', 500)->nullable();
            $table->unique(['supplier_return_id', 'line_number']);
        });

        $this->createIfMissing('vendor_credits', function (Blueprint $table) {
            $table->id();
            $table->string('number', 64)->unique();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_return_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('supplier_reference', 120)->nullable();
            $table->date('credit_date');
            $table->char('currency', 3);
            $table->unsignedBigInteger('amount_minor');
            $table->string('status', 20)->default('open');
            $table->foreignId('payable_entry_id')->nullable()->constrained('supplier_payable_entries')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->index(['supplier_id', 'status']);
        });

        $this->createIfMissing('vendor_credit_uses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_credit_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_bill_id')->constrained()->restrictOnDelete();
            $table->foreignId('payable_allocation_id')->constrained('supplier_payable_allocations')->restrictOnDelete();
            $table->unsignedBigInteger('amount_minor');
            $table->timestamp('reversed_at')->nullable();
            $table->unique(['vendor_credit_id', 'supplier_bill_id'], 'vendor_credit_bill_unique');
        });

        $this->createIfMissing('vendor_credit_refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_credit_id')->constrained()->restrictOnDelete();
            $table->date('refund_date');
            $table->string('method', 32);
            $table->string('account', 100);
            $table->string('reference', 120);
            $table->unsignedBigInteger('amount_minor');
            $table->foreignId('payable_entry_id')->nullable()->constrained('supplier_payable_entries')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
        });

        $this->createIfMissing('supplier_billing_corrections', function (Blueprint $table) {
            $table->id();
            $table->string('number', 64)->unique();
            $table->string('source_type', 32);
            $table->unsignedBigInteger('source_id');
            $table->string('reason', 500);
            $table->foreignId('payable_entry_id')->constrained('supplier_payable_entries')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->unique(['source_type', 'source_id']);
        });

        if (! Schema::hasColumn('supplier_payable_allocations', 'reversed_at')) {
            Schema::table('supplier_payable_allocations', function (Blueprint $table) {
                $table->timestamp('reversed_at')->nullable();
            });
        }
        if (! Schema::hasColumn('supplier_payable_allocations', 'reversed_by_correction_id')) {
            Schema::table('supplier_payable_allocations', function (Blueprint $table) {
                $table->foreignId('reversed_by_correction_id')->nullable()->constrained('supplier_billing_corrections')->restrictOnDelete();
            });
        }

        $this->createIfMissing('supplier_billing_audit_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('action', 80);
            $table->string('subject_type', 40);
            $table->unsignedBigInteger('subject_id');
            $table->json('details');
            $table->dateTime('created_at');
            $table->index(['subject_type', 'subject_id', 'created_at'], 'billing_audit_subject');
        });

        (new IdentitySeeder)->run();

        if (! Schema::hasIndex('supplier_payment_allocations', 'supplier_payment_bill_lookup')) {
            Schema::table('supplier_payment_allocations', function (Blueprint $table) {
                $table->index(['supplier_payment_id', 'supplier_bill_id'], 'supplier_payment_bill_lookup');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_billing_audit_events');
        Schema::table('supplier_payable_allocations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reversed_by_correction_id');
            $table->dropColumn('reversed_at');
        });
        Schema::dropIfExists('supplier_billing_corrections');
        Schema::dropIfExists('vendor_credit_refunds');
        Schema::dropIfExists('vendor_credit_uses');
        Schema::dropIfExists('vendor_credits');
        Schema::dropIfExists('supplier_return_lines');
        Schema::dropIfExists('supplier_returns');
        Schema::dropIfExists('supplier_payment_allocations');
        Schema::dropIfExists('supplier_payments');
        Schema::dropIfExists('supplier_bill_attachments');
        Schema::dropIfExists('supplier_bill_lines');
        Schema::dropIfExists('supplier_bills');
        Schema::dropIfExists('supplier_billing_sequences');
    }

    private function createIfMissing(string $name, Closure $definition): void
    {
        if (! Schema::hasTable($name)) {
            Schema::create($name, $definition);
        }
    }
};
