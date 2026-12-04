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
        Schema::create('payment_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('code', 32)->unique();
            $table->string('name', 120);
            $table->string('type', 20);
            $table->char('currency', 3);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::table('customer_receivable_allocations', function (Blueprint $table) {
            $table->timestamp('reversed_at')->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('reversal_reason')->nullable();
        });

        Schema::table('tenders', function (Blueprint $table) {
            $table->foreignId('payment_account_id')->nullable()->after('type')->constrained()->restrictOnDelete();
            $table->boolean('reference_required')->default(false)->after('payment_account_id');
            $table->boolean('register_enabled')->default(true)->after('reference_required');
        });

        $currency = DB::table('business_settings')->where('id', 1)->value('currency') ?: 'LKR';
        $cashAccount = DB::table('payment_accounts')->insertGetId([
            'code' => 'CASH', 'name' => 'Register cash', 'type' => 'cash', 'currency' => $currency,
            'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $cardAccount = DB::table('payment_accounts')->insertGetId([
            'code' => 'CARD', 'name' => 'Manual card clearing', 'type' => 'card', 'currency' => $currency,
            'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $bankAccount = DB::table('payment_accounts')->insertGetId([
            'code' => 'BANK', 'name' => 'Manual bank account', 'type' => 'bank', 'currency' => $currency,
            'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('tenders')->where('type', 'cash')->update(['payment_account_id' => $cashAccount]);
        DB::table('tenders')->where('type', 'card')->update(['payment_account_id' => $cardAccount, 'reference_required' => true]);
        DB::table('tenders')->whereIn('type', ['bank', 'bank_transfer'])->update(['payment_account_id' => $bankAccount, 'reference_required' => true]);

        Schema::create('sales_document_sequences', function (Blueprint $table) {
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->string('document_type', 16);
            $table->unsignedBigInteger('next_number')->default(1);
            $table->primary(['location_id', 'document_type']);
        });

        Schema::create('cash_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('register_id')->constrained()->restrictOnDelete();
            $table->foreignId('cashier_id')->constrained('users')->restrictOnDelete();
            $table->string('status', 16)->default('open');
            $table->unsignedBigInteger('opening_cash_minor');
            $table->unsignedBigInteger('expected_cash_minor')->nullable();
            $table->unsignedBigInteger('actual_cash_minor')->nullable();
            $table->bigInteger('variance_minor')->nullable();
            $table->string('active_register_key', 40)->nullable()->unique();
            $table->timestamp('opened_at');
            $table->timestamp('counted_at')->nullable();
            $table->foreignId('counted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('variance_reason')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('reconciled_at')->nullable();
            $table->foreignId('reconciled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('reconciliation_note')->nullable();
            $table->timestamps();
            $table->index(['register_id', 'status']);
        });

        Schema::create('cash_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cash_session_id')->constrained()->restrictOnDelete();
            $table->string('direction', 8);
            $table->string('category', 32);
            $table->unsignedBigInteger('amount_minor');
            $table->string('source_type', 40);
            $table->unsignedBigInteger('source_id');
            $table->string('reference', 160)->nullable();
            $table->text('reason')->nullable();
            $table->foreignId('approval_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('operator_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('confirmed_at');
            $table->foreignId('reversal_of_id')->nullable()->constrained('cash_movements')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['source_type', 'source_id', 'direction', 'category'], 'cash_source_once');
        });

        Schema::create('sales_orders', function (Blueprint $table) {
            $table->id();
            $table->string('number', 64)->nullable()->unique();
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->string('status', 24)->default('draft');
            $table->date('order_date');
            $table->date('expected_date')->nullable();
            $table->char('currency', 3);
            $table->string('customer_reference', 120)->nullable();
            $table->text('delivery_details')->nullable();
            $table->unsignedBigInteger('total_minor')->default(0);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('sales_order_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_order_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('line_number');
            $table->foreignId('item_variant_id')->constrained()->restrictOnDelete();
            $table->string('description', 255);
            $table->decimal('ordered_quantity', 18, 6);
            $table->decimal('reserved_quantity', 18, 6)->default(0);
            $table->decimal('invoiced_quantity', 18, 6)->default(0);
            $table->decimal('dispatched_quantity', 18, 6)->default(0);
            $table->decimal('returned_quantity', 18, 6)->default(0);
            $table->decimal('cancelled_quantity', 18, 6)->default(0);
            $table->unsignedBigInteger('unit_price_minor');
            $table->unsignedBigInteger('line_total_minor');
            $table->json('pricing_snapshot')->nullable();
            $table->unique(['sales_order_id', 'line_number']);
        });

        Schema::create('stock_reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->foreignId('item_variant_id')->constrained()->restrictOnDelete();
            $table->foreignId('sales_order_line_id')->constrained()->restrictOnDelete();
            $table->decimal('quantity', 18, 6);
            $table->decimal('consumed_quantity', 18, 6)->default(0);
            $table->decimal('released_quantity', 18, 6)->default(0);
            $table->string('status', 16)->default('active');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->timestamp('updated_at')->nullable();
            $table->unique('sales_order_line_id');
            $table->index(['location_id', 'item_variant_id', 'status'], 'reservation_balance_lookup');
        });

        Schema::create('sales_invoices', function (Blueprint $table) {
            $table->id();
            $table->uuid('posting_key')->unique();
            $table->string('number', 64)->unique();
            $table->foreignId('sales_order_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->foreignId('register_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('status', 16)->default('posted');
            $table->date('invoice_date');
            $table->date('due_date')->nullable();
            $table->char('currency', 3);
            $table->unsignedBigInteger('subtotal_minor');
            $table->unsignedBigInteger('discount_minor')->default(0);
            $table->unsignedBigInteger('tax_minor')->default(0);
            $table->bigInteger('rounding_minor')->default(0);
            $table->unsignedBigInteger('total_minor');
            $table->foreignId('receivable_entry_id')->nullable()->constrained('customer_receivable_entries')->restrictOnDelete();
            $table->foreignId('posted_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('posted_at');
            $table->timestamps();
        });

        Schema::create('sales_invoice_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_invoice_id')->constrained()->restrictOnDelete();
            $table->foreignId('sales_order_line_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('line_number');
            $table->foreignId('item_variant_id')->constrained()->restrictOnDelete();
            $table->string('sku', 64);
            $table->string('description', 255);
            $table->decimal('quantity', 18, 6);
            $table->unsignedBigInteger('unit_price_minor');
            $table->unsignedBigInteger('base_minor');
            $table->unsignedBigInteger('discount_minor')->default(0);
            $table->unsignedBigInteger('tax_minor')->default(0);
            $table->unsignedBigInteger('total_minor');
            $table->json('pricing_snapshot');
            $table->unique(['sales_invoice_id', 'line_number']);
        });

        Schema::create('sales_fulfillments', function (Blueprint $table) {
            $table->id();
            $table->uuid('posting_key')->unique();
            $table->string('number', 64)->unique();
            $table->foreignId('sales_order_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('sales_invoice_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->string('status', 16)->default('dispatched');
            $table->date('dispatch_date');
            $table->string('recipient', 160)->nullable();
            $table->string('carrier_reference', 160)->nullable();
            $table->text('delivery_evidence')->nullable();
            $table->foreignId('posted_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('posted_at');
            $table->timestamps();
        });

        Schema::create('sales_fulfillment_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_fulfillment_id')->constrained()->restrictOnDelete();
            $table->foreignId('sales_order_line_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('sales_invoice_line_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('item_variant_id')->constrained()->restrictOnDelete();
            $table->decimal('quantity', 18, 6);
            $table->json('serial_holding_ids')->nullable();
            $table->unique(['sales_fulfillment_id', 'item_variant_id', 'sales_order_line_id'], 'fulfillment_line_once');
        });

        Schema::create('customer_payments', function (Blueprint $table) {
            $table->id();
            $table->uuid('posting_key')->unique();
            $table->string('number', 64)->unique();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('tender_id')->constrained()->restrictOnDelete();
            $table->foreignId('payment_account_id')->constrained()->restrictOnDelete();
            $table->foreignId('register_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('cash_session_id')->nullable()->constrained()->restrictOnDelete();
            $table->char('currency', 3);
            $table->unsignedBigInteger('amount_minor');
            $table->string('external_reference', 160)->nullable();
            $table->string('status', 16)->default('recorded');
            $table->foreignId('receivable_entry_id')->nullable()->constrained('customer_receivable_entries')->restrictOnDelete();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('recorded_at');
            $table->foreignId('reversal_of_id')->nullable()->constrained('customer_payments')->restrictOnDelete();
            $table->text('reversal_reason')->nullable();
            $table->timestamps();
        });

        Schema::create('customer_payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_payment_id')->constrained()->restrictOnDelete();
            $table->foreignId('sales_invoice_id')->constrained()->restrictOnDelete();
            $table->foreignId('receivable_allocation_id')->constrained('customer_receivable_allocations')->restrictOnDelete();
            $table->unsignedBigInteger('amount_minor');
            $table->timestamp('created_at');
            $table->timestamp('reversed_at')->nullable();
            $table->unique(['customer_payment_id', 'sales_invoice_id'], 'customer_payment_invoice_once');
        });

        Schema::create('sales_invoice_tenders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_invoice_id')->constrained()->restrictOnDelete();
            $table->foreignId('tender_id')->constrained()->restrictOnDelete();
            $table->foreignId('payment_account_id')->constrained()->restrictOnDelete();
            $table->foreignId('cash_session_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('tendered_minor');
            $table->unsignedBigInteger('received_minor');
            $table->unsignedBigInteger('change_minor')->default(0);
            $table->string('external_reference', 160)->nullable();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('recorded_at');
            $table->unique(['sales_invoice_id', 'tender_id'], 'sales_invoice_tender_once');
        });

        Schema::create('held_carts', function (Blueprint $table) {
            $table->id();
            $table->uuid('cart_key')->unique();
            $table->foreignId('register_id')->constrained()->restrictOnDelete();
            $table->foreignId('operator_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('status', 16)->default('active');
            $table->timestamp('held_at')->nullable();
            $table->timestamp('converted_at')->nullable();
            $table->timestamps();
        });

        Schema::create('held_cart_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('held_cart_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_variant_id')->constrained()->restrictOnDelete();
            $table->decimal('quantity', 18, 6);
            $table->json('price_request')->nullable();
            $table->json('serial_holding_ids')->nullable();
            $table->unique(['held_cart_id', 'item_variant_id']);
        });

        Schema::create('pos_completion_requests', function (Blueprint $table) {
            $table->id();
            $table->uuid('request_key')->unique();
            $table->char('request_hash', 64);
            $table->foreignId('invoice_id')->constrained('sales_invoices')->restrictOnDelete();
            $table->foreignId('fulfillment_id')->constrained('sales_fulfillments')->restrictOnDelete();
            $table->json('payment_ids');
            $table->timestamp('completed_at');
        });

        Schema::create('customer_returns', function (Blueprint $table) {
            $table->id();
            $table->string('number', 64)->unique();
            $table->foreignId('sales_invoice_id')->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('status', 24)->default('requested');
            $table->text('reason');
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
        });

        Schema::create('customer_return_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_return_id')->constrained()->restrictOnDelete();
            $table->foreignId('sales_invoice_line_id')->constrained()->restrictOnDelete();
            $table->decimal('expected_quantity', 18, 6);
            $table->decimal('sellable_quantity', 18, 6)->default(0);
            $table->decimal('damaged_quantity', 18, 6)->default(0);
            $table->decimal('rejected_quantity', 18, 6)->default(0);
            $table->json('serial_holding_ids')->nullable();
            $table->unique(['customer_return_id', 'sales_invoice_line_id'], 'customer_return_invoice_line_once');
        });

        Schema::create('credit_notes', function (Blueprint $table) {
            $table->id();
            $table->uuid('posting_key')->unique();
            $table->string('number', 64)->unique();
            $table->foreignId('customer_return_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('sales_invoice_id')->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->char('currency', 3);
            $table->unsignedBigInteger('amount_minor');
            $table->string('status', 16)->default('posted');
            $table->text('reason');
            $table->foreignId('receivable_entry_id')->nullable()->constrained('customer_receivable_entries')->restrictOnDelete();
            $table->foreignId('posted_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('posted_at');
            $table->timestamps();
        });

        Schema::create('credit_note_uses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('credit_note_id')->constrained()->restrictOnDelete();
            $table->string('use_type', 16);
            $table->unsignedBigInteger('source_id');
            $table->unsignedBigInteger('amount_minor');
            $table->timestamp('created_at');
            $table->timestamp('reversed_at')->nullable();
            $table->unique(['credit_note_id', 'use_type', 'source_id']);
        });

        Schema::create('customer_refunds', function (Blueprint $table) {
            $table->id();
            $table->uuid('posting_key')->unique();
            $table->string('number', 64)->unique();
            $table->foreignId('credit_note_id')->constrained()->restrictOnDelete();
            $table->foreignId('tender_id')->constrained()->restrictOnDelete();
            $table->foreignId('payment_account_id')->constrained()->restrictOnDelete();
            $table->foreignId('cash_session_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('amount_minor');
            $table->string('status', 16);
            $table->string('reference', 160)->nullable();
            $table->foreignId('approval_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('recorded_at');
            $table->timestamps();
        });

        Schema::create('sales_exchanges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_return_id')->constrained()->restrictOnDelete();
            $table->foreignId('replacement_invoice_id')->constrained('sales_invoices')->restrictOnDelete();
            $table->bigInteger('difference_minor');
            $table->timestamp('created_at');
            $table->unique('customer_return_id');
        });

        Schema::create('stock_counts', function (Blueprint $table) {
            $table->id();
            $table->string('number', 64)->unique();
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->string('status', 16)->default('draft');
            $table->timestamp('snapshot_at');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
        });

        Schema::create('stock_count_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_count_id')->constrained()->restrictOnDelete();
            $table->foreignId('item_variant_id')->constrained()->restrictOnDelete();
            $table->string('condition', 20)->default('sellable');
            $table->decimal('book_quantity', 18, 6);
            $table->decimal('counted_quantity', 18, 6)->nullable();
            $table->decimal('movement_after_snapshot', 18, 6)->default(0);
            $table->decimal('difference_quantity', 18, 6)->nullable();
            $table->text('reason')->nullable();
            $table->unique(['stock_count_id', 'item_variant_id', 'condition'], 'stock_count_variant_condition_once');
        });

        Schema::create('stock_adjustments', function (Blueprint $table) {
            $table->id();
            $table->uuid('posting_key')->unique();
            $table->string('number', 64)->unique();
            $table->foreignId('stock_count_line_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->foreignId('item_variant_id')->constrained()->restrictOnDelete();
            $table->string('condition', 20);
            $table->decimal('quantity', 18, 6);
            $table->bigInteger('value_minor')->nullable();
            $table->text('reason');
            $table->foreignId('approved_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('posted_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('posted_at');
        });

        Schema::create('inventory_opening_cost_layers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('opening_stock_id')->unique()->constrained('opening_stock')->restrictOnDelete();
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->foreignId('item_variant_id')->constrained()->restrictOnDelete();
            $table->decimal('received_quantity', 18, 6);
            $table->decimal('remaining_quantity', 18, 6);
            $table->unsignedBigInteger('unit_cost_minor');
            $table->date('effective_date');
            $table->timestamps();
        });

        DB::table('opening_stock')->whereNotNull('item_variant_id')->orderBy('id')->each(function ($stock): void {
            DB::table('inventory_opening_cost_layers')->insert([
                'opening_stock_id' => $stock->id, 'location_id' => $stock->location_id,
                'item_variant_id' => $stock->item_variant_id, 'received_quantity' => number_format($stock->quantity, 6, '.', ''),
                'remaining_quantity' => number_format($stock->available_quantity, 6, '.', ''),
                'unit_cost_minor' => $stock->unit_cost_minor, 'effective_date' => $stock->inventory_start_date,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        Schema::create('inventory_cost_allocations', function (Blueprint $table) {
            $table->id();
            $table->string('layer_type', 16);
            $table->unsignedBigInteger('layer_id');
            $table->foreignId('sales_fulfillment_line_id')
                ->constrained(indexName: 'cost_allocation_fulfillment_line_fk')->restrictOnDelete();
            $table->decimal('quantity', 18, 6);
            $table->unsignedBigInteger('unit_cost_minor');
            $table->unsignedBigInteger('cost_minor');
            $table->timestamp('created_at');
            $table->unique(['layer_type', 'layer_id', 'sales_fulfillment_line_id'], 'cost_layer_fulfillment_once');
        });

        Schema::create('inventory_adjustment_cost_layers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_adjustment_id')->unique()
                ->constrained(indexName: 'adjustment_cost_layer_adjustment_fk')->restrictOnDelete();
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->foreignId('item_variant_id')->constrained()->restrictOnDelete();
            $table->decimal('received_quantity', 18, 6);
            $table->decimal('remaining_quantity', 18, 6);
            $table->unsignedBigInteger('unit_cost_minor');
            $table->date('effective_date');
            $table->timestamps();
        });

        Schema::create('inventory_adjustment_cost_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_adjustment_id')
                ->constrained(indexName: 'adjustment_cost_allocation_adjustment_fk')->restrictOnDelete();
            $table->string('layer_type', 16);
            $table->unsignedBigInteger('layer_id');
            $table->decimal('quantity', 18, 6);
            $table->unsignedBigInteger('unit_cost_minor');
            $table->unsignedBigInteger('cost_minor');
            $table->timestamp('created_at');
            $table->unique(['stock_adjustment_id', 'layer_type', 'layer_id'], 'adjustment_cost_layer_once');
        });

        Schema::create('return_cost_restorations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_return_line_id')->constrained()->restrictOnDelete();
            $table->foreignId('inventory_cost_allocation_id')
                ->constrained(indexName: 'return_cost_allocation_fk')->restrictOnDelete();
            $table->decimal('quantity', 18, 6);
            $table->unsignedBigInteger('cost_minor');
            $table->timestamp('created_at');
            $table->unique(['customer_return_line_id', 'inventory_cost_allocation_id'], 'return_cost_once');
        });

        Schema::create('reporting_periods', function (Blueprint $table) {
            $table->id();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('status', 16)->default('open');
            $table->foreignId('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->unique(['starts_on', 'ends_on']);
        });

        Schema::create('valuation_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventory_cost_layer_id')->constrained('inventory_cost_layers')->restrictOnDelete();
            $table->bigInteger('unit_cost_difference_minor');
            $table->bigInteger('remaining_stock_effect_minor');
            $table->bigInteger('consumed_cost_effect_minor');
            $table->text('reason');
            $table->foreignId('approved_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
        });

        Schema::create('operations_audit_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('module', 16);
            $table->string('action', 80);
            $table->string('subject_type', 50);
            $table->unsignedBigInteger('subject_id');
            $table->json('details');
            $table->timestamp('created_at');
            $table->index(['subject_type', 'subject_id', 'created_at'], 'operations_subject_history');
        });

        (new IdentitySeeder)->run();
    }

    public function down(): void
    {
        Schema::dropIfExists('operations_audit_events');
        Schema::dropIfExists('valuation_adjustments');
        Schema::dropIfExists('reporting_periods');
        Schema::dropIfExists('return_cost_restorations');
        Schema::dropIfExists('inventory_adjustment_cost_allocations');
        Schema::dropIfExists('inventory_adjustment_cost_layers');
        Schema::dropIfExists('inventory_cost_allocations');
        Schema::dropIfExists('inventory_opening_cost_layers');
        Schema::dropIfExists('stock_adjustments');
        Schema::dropIfExists('stock_count_lines');
        Schema::dropIfExists('stock_counts');
        Schema::dropIfExists('sales_exchanges');
        Schema::dropIfExists('customer_refunds');
        Schema::dropIfExists('credit_note_uses');
        Schema::dropIfExists('credit_notes');
        Schema::dropIfExists('customer_return_lines');
        Schema::dropIfExists('customer_returns');
        Schema::dropIfExists('pos_completion_requests');
        Schema::dropIfExists('held_cart_lines');
        Schema::dropIfExists('held_carts');
        Schema::dropIfExists('sales_invoice_tenders');
        Schema::dropIfExists('customer_payment_allocations');
        Schema::dropIfExists('customer_payments');
        Schema::dropIfExists('sales_fulfillment_lines');
        Schema::dropIfExists('sales_fulfillments');
        Schema::dropIfExists('sales_invoice_lines');
        Schema::dropIfExists('sales_invoices');
        Schema::dropIfExists('stock_reservations');
        Schema::dropIfExists('sales_order_lines');
        Schema::dropIfExists('sales_orders');
        Schema::dropIfExists('cash_movements');
        Schema::dropIfExists('cash_sessions');
        Schema::dropIfExists('sales_document_sequences');
        Schema::table('tenders', function (Blueprint $table) {
            $table->dropForeign(['payment_account_id']);
            $table->dropColumn(['payment_account_id', 'reference_required', 'register_enabled']);
        });
        Schema::dropIfExists('payment_accounts');
        Schema::table('customer_receivable_allocations', function (Blueprint $table) {
            $table->dropForeign(['reversed_by']);
            $table->dropColumn(['reversed_at', 'reversed_by', 'reversal_reason']);
        });
    }
};
