<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Allocations are reversed (unapplied) rather than deleted, so the same payment may be applied to
 * the same invoice again later, and an advance may be applied to one invoice in several steps.
 * The one-row-per-pair unique keys are replaced by plain indexes.
 */
return new class extends Migration
{
    public function up(): void
    {
        $keepsInvoiceIndex = Schema::hasIndex('customer_payment_allocations', 'customer_payment_allocations_invoice_index');
        Schema::table('customer_payment_allocations', function (Blueprint $table) use ($keepsInvoiceIndex) {
            $table->index('customer_payment_id', 'customer_payment_allocations_payment_index');
            if (! $keepsInvoiceIndex) {
                $table->index('sales_invoice_id', 'customer_payment_allocations_invoice_index');
            }
        });
        Schema::table('customer_payment_allocations', function (Blueprint $table) {
            $table->dropUnique('customer_payment_invoice_once');
            $table->foreignId('reversed_by')->nullable()->after('reversed_at')->constrained('users')->restrictOnDelete();
            $table->text('reversal_reason')->nullable()->after('reversed_by');
        });
        Schema::table('customer_receivable_allocations', function (Blueprint $table) {
            $table->index('debit_entry_id', 'customer_receivable_allocations_debit_index');
        });
        Schema::table('customer_receivable_allocations', function (Blueprint $table) {
            $table->dropUnique('customer_receivable_allocation_unique');
        });
        Schema::table('customer_payments', function (Blueprint $table) {
            $table->foreignId('location_id')->nullable()->after('customer_id')->constrained()->restrictOnDelete();
        });
        foreach (DB::table('customer_payments')->whereNull('location_id')->get(['id', 'register_id']) as $payment) {
            $location = $payment->register_id
                ? DB::table('registers')->where('id', $payment->register_id)->value('location_id')
                : DB::table('customer_payment_allocations as allocation')->join('sales_invoices as invoice', 'invoice.id', '=', 'allocation.sales_invoice_id')
                    ->where('allocation.customer_payment_id', $payment->id)->value('invoice.location_id');
            DB::table('customer_payments')->where('id', $payment->id)->update(['location_id' => $location]);
        }
    }

    public function down(): void
    {
        Schema::table('customer_payments', fn (Blueprint $table) => $table->dropConstrainedForeignId('location_id'));
        Schema::table('customer_receivable_allocations', function (Blueprint $table) {
            $table->unique(['debit_entry_id', 'credit_entry_id'], 'customer_receivable_allocation_unique');
            $table->dropIndex('customer_receivable_allocations_debit_index');
        });
        Schema::table('customer_payment_allocations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reversed_by');
            $table->dropColumn('reversal_reason');
            $table->unique(['customer_payment_id', 'sales_invoice_id'], 'customer_payment_invoice_once');
            $table->dropIndex('customer_payment_allocations_payment_index');
            // customer_payment_allocations_invoice_index is kept: the sales_invoice_id foreign key now depends on it.
        });
    }
};
