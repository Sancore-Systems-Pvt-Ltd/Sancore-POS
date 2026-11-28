<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cashier_roles', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained()->restrictOnDelete();
            $table->foreignId('assigned_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('assigned_at');
        });

        Schema::create('opening_stock', function (Blueprint $table) {
            $table->id();
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->string('sku', 32);
            $table->string('name', 100);
            $table->unsignedInteger('quantity');
            $table->unsignedInteger('available_quantity');
            $table->unsignedBigInteger('unit_cost_minor');
            $table->date('inventory_start_date');
            $table->char('currency', 3);
            $table->string('valuation_method', 20);
            $table->foreignId('posted_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('posted_at');
            $table->unique(['location_id', 'sku']);
        });

        Schema::create('setup_sales', function (Blueprint $table) {
            $table->id();
            $table->uuid('request_id')->unique();
            $table->char('request_hash', 64);
            $table->string('document_number', 64)->unique();
            $table->foreignId('register_id')->constrained()->restrictOnDelete();
            $table->foreignId('posted_by')->constrained('users')->restrictOnDelete();
            $table->char('currency', 3);
            $table->string('sku', 32);
            $table->string('item_name', 100);
            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('unit_price_minor');
            $table->unsignedBigInteger('total_minor');
            $table->timestamp('posted_at');
        });

        Schema::create('setup_sale_payments', function (Blueprint $table) {
            $table->foreignId('sale_id')->primary()->constrained('setup_sales')->restrictOnDelete();
            $table->foreignId('tender_id')->constrained()->restrictOnDelete();
            $table->string('tender_name', 80);
            $table->unsignedBigInteger('amount_minor');
        });

        Schema::create('setup_sale_stock_movements', function (Blueprint $table) {
            $table->foreignId('sale_id')->primary()->constrained('setup_sales')->restrictOnDelete();
            $table->foreignId('opening_stock_id')->constrained('opening_stock')->restrictOnDelete();
            $table->integer('quantity_delta');
            $table->unsignedBigInteger('unit_cost_minor');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('setup_sale_stock_movements');
        Schema::dropIfExists('setup_sale_payments');
        Schema::dropIfExists('setup_sales');
        Schema::dropIfExists('opening_stock');
        Schema::dropIfExists('cashier_roles');
    }
};
