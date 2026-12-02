<?php

use Database\Seeders\IdentitySeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchasing_document_sequences', function (Blueprint $table) {
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->string('document_type', 12);
            $table->unsignedBigInteger('next_number')->default(1);
            $table->primary(['location_id', 'document_type']);
        });

        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->string('number', 64)->nullable()->unique();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->foreignId('destination_location_id')->constrained('locations')->restrictOnDelete();
            $table->string('status', 24)->default('draft');
            $table->date('order_date');
            $table->date('expected_date')->nullable();
            $table->unsignedSmallInteger('terms_days')->default(0);
            $table->text('terms')->nullable();
            $table->text('notes')->nullable();
            $table->char('currency', 3);
            $table->unsignedBigInteger('subtotal_minor')->default(0);
            $table->unsignedBigInteger('tax_minor')->default(0);
            $table->unsignedBigInteger('total_minor')->default(0);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('issued_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('issued_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->string('closure_reason', 255)->nullable();
            $table->timestamps();
            $table->index(['supplier_id', 'status', 'order_date']);
            $table->index(['destination_location_id', 'status']);
        });

        Schema::create('purchase_order_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_order_id')->constrained()->restrictOnDelete();
            $table->foreignId('item_variant_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('line_number');
            $table->decimal('ordered_quantity', 18, 6);
            $table->decimal('received_quantity', 18, 6)->default(0);
            $table->decimal('cancelled_quantity', 18, 6)->default(0);
            $table->unsignedBigInteger('unit_rate_minor');
            $table->foreignId('tax_profile_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedInteger('tax_rate_ppm')->default(0);
            $table->unsignedBigInteger('subtotal_minor');
            $table->unsignedBigInteger('tax_minor');
            $table->unsignedBigInteger('total_minor');
            $table->string('notes', 500)->nullable();
            $table->timestamps();
            $table->unique(['purchase_order_id', 'line_number']);
            $table->index(['item_variant_id', 'purchase_order_id']);
        });

        Schema::create('purchase_order_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_order_id')->constrained()->restrictOnDelete();
            $table->string('disk', 32);
            $table->string('path', 500);
            $table->string('original_name', 255);
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('bytes');
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->dateTime('created_at');
        });

        Schema::create('goods_receipts', function (Blueprint $table) {
            $table->id();
            $table->string('number', 64)->unique();
            $table->foreignId('purchase_order_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->foreignId('destination_location_id')->constrained('locations')->restrictOnDelete();
            $table->string('status', 20)->default('draft');
            $table->date('receipt_date');
            $table->string('delivery_reference', 120)->nullable();
            $table->string('standalone_reason', 500)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('received_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('posted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->string('posting_key', 100)->nullable()->unique();
            $table->timestamps();
            $table->index(['supplier_id', 'receipt_date']);
            $table->index(['purchase_order_id', 'status']);
        });

        Schema::create('goods_receipt_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('goods_receipt_id')->constrained()->restrictOnDelete();
            $table->foreignId('purchase_order_line_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('item_variant_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('line_number');
            $table->decimal('sellable_quantity', 18, 6)->default(0);
            $table->decimal('quarantined_quantity', 18, 6)->default(0);
            $table->decimal('damaged_quantity', 18, 6)->default(0);
            $table->decimal('rejected_quantity', 18, 6)->default(0);
            $table->decimal('shortage_quantity', 18, 6)->default(0);
            $table->decimal('over_receipt_quantity', 18, 6)->default(0);
            $table->unsignedBigInteger('unit_cost_minor');
            $table->string('notes', 500)->nullable();
            $table->timestamps();
            $table->unique(['goods_receipt_id', 'line_number']);
            $table->index(['purchase_order_line_id', 'goods_receipt_id'], 'receipt_order_line_index');
        });

        Schema::create('receipt_overage_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('goods_receipt_line_id')->unique()->constrained()->restrictOnDelete();
            $table->decimal('outstanding_quantity', 18, 6);
            $table->decimal('requested_quantity', 18, 6);
            $table->decimal('overage_quantity', 18, 6);
            $table->unsignedInteger('configured_tolerance_ppm')->default(0);
            $table->string('reason', 500);
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('status', 16)->default('pending');
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
        });

        Schema::create('goods_receipt_serials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('goods_receipt_line_id')->constrained()->restrictOnDelete();
            $table->foreignId('item_variant_id')->constrained()->restrictOnDelete();
            $table->string('serial', 160);
            $table->string('normalized_serial', 160);
            $table->string('condition', 20);
            $table->timestamps();
            $table->unique(['item_variant_id', 'normalized_serial'], 'receipt_variant_serial_unique');
            $table->index(['goods_receipt_line_id', 'condition']);
        });

        Schema::create('goods_receipt_reversals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('goods_receipt_id')->unique()->constrained()->restrictOnDelete();
            $table->string('reason', 500);
            $table->foreignId('reversed_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('reversed_at');
            $table->string('reversal_key', 100)->unique();
        });

        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->foreignId('item_variant_id')->constrained()->restrictOnDelete();
            $table->decimal('quantity', 18, 6);
            $table->string('condition', 20);
            $table->string('movement_kind', 24);
            $table->string('source_type', 40);
            $table->unsignedBigInteger('source_id');
            $table->unsignedBigInteger('source_line_id');
            $table->foreignId('reversal_of_id')->nullable()->constrained('stock_movements')->restrictOnDelete();
            $table->foreignId('operator_id')->constrained('users')->restrictOnDelete();
            $table->date('effective_date');
            $table->dateTime('created_at');
            $table->unique(['source_type', 'source_line_id', 'movement_kind', 'condition'], 'stock_source_once');
            $table->index(['location_id', 'item_variant_id', 'condition', 'effective_date'], 'stock_balance_lookup');
            $table->index(['source_type', 'source_id']);
        });

        Schema::create('stock_serial_holdings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('item_variant_id')->constrained()->restrictOnDelete();
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->foreignId('receipt_serial_id')->unique()->constrained('goods_receipt_serials')->restrictOnDelete();
            $table->string('serial', 160);
            $table->string('normalized_serial', 160);
            $table->string('condition', 20);
            $table->string('active_lookup_key', 340)->nullable()->unique();
            $table->boolean('active')->default(true);
            $table->timestamp('released_at')->nullable();
            $table->timestamps();
            $table->index(['location_id', 'item_variant_id', 'condition', 'active'], 'serial_holding_lookup');
        });

        Schema::create('stock_serial_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_serial_holding_id')->constrained()->restrictOnDelete();
            $table->string('event', 32);
            $table->string('source_type', 40);
            $table->unsignedBigInteger('source_id');
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('from_condition', 20)->nullable();
            $table->string('to_condition', 20)->nullable();
            $table->dateTime('created_at');
            $table->unique(['stock_serial_holding_id', 'event', 'source_type', 'source_id'], 'serial_event_once');
        });

        Schema::create('inventory_cost_layers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->foreignId('item_variant_id')->constrained()->restrictOnDelete();
            $table->foreignId('goods_receipt_line_id')->unique()->constrained()->restrictOnDelete();
            $table->decimal('received_quantity', 18, 6);
            $table->decimal('remaining_quantity', 18, 6);
            $table->unsignedBigInteger('unit_cost_minor');
            $table->boolean('provisional')->default(true);
            $table->timestamp('reversed_at')->nullable();
            $table->date('effective_date');
            $table->timestamps();
            $table->index(['location_id', 'item_variant_id', 'effective_date'], 'cost_layer_fifo_lookup');
        });

        Schema::create('purchasing_audit_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('action', 80);
            $table->string('subject_type', 40);
            $table->unsignedBigInteger('subject_id');
            $table->json('details');
            $table->dateTime('created_at');
            $table->index(['subject_type', 'subject_id', 'created_at'], 'purchasing_audit_subject');
        });

        (new IdentitySeeder)->run();
    }

    public function down(): void
    {
        Schema::dropIfExists('purchasing_audit_events');
        Schema::dropIfExists('inventory_cost_layers');
        Schema::dropIfExists('stock_serial_events');
        Schema::dropIfExists('stock_serial_holdings');
        Schema::dropIfExists('stock_movements');
        Schema::dropIfExists('goods_receipt_reversals');
        Schema::dropIfExists('goods_receipt_serials');
        Schema::dropIfExists('receipt_overage_approvals');
        Schema::dropIfExists('goods_receipt_lines');
        Schema::dropIfExists('goods_receipts');
        Schema::dropIfExists('purchase_order_attachments');
        Schema::dropIfExists('purchase_order_lines');
        Schema::dropIfExists('purchase_orders');
        Schema::dropIfExists('purchasing_document_sequences');
    }
};
