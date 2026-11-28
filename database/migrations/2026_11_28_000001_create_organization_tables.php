<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_settings', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('business_name', 150)->nullable();
            $table->string('email')->nullable();
            $table->string('phone', 40)->nullable();
            $table->text('address')->nullable();
            $table->string('logo_path')->nullable();
            $table->string('tax_reference', 100)->nullable();
            $table->date('reporting_year_start')->nullable();
            $table->text('document_footer')->nullable();
            $table->char('currency', 3)->nullable();
            $table->string('timezone', 100)->nullable();
            $table->string('date_format', 12)->nullable();
            $table->unsignedTinyInteger('quantity_precision')->nullable();
            $table->date('inventory_start_date')->nullable();
            $table->string('valuation_method', 20)->default('fifo');
            $table->unsignedSmallInteger('payment_terms_days')->nullable();
            $table->string('tax_basis', 12)->nullable();
            $table->decimal('max_discount_percent', 5, 2)->nullable();
            $table->unsignedInteger('rounding_increment_minor')->nullable();
            $table->unsignedSmallInteger('return_window_days')->nullable();
            $table->unsignedBigInteger('approval_threshold_minor')->nullable();
            $table->timestamps();
        });

        DB::table('business_settings')->insert([
            'id' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Schema::create('locations', function (Blueprint $table) {
            $table->id();
            $table->string('code', 24)->unique();
            $table->string('name', 120);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('registers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->string('code', 24);
            $table->string('name', 120);
            $table->boolean('active')->default(true);
            $table->string('receipt_header', 500)->nullable();
            $table->string('receipt_footer', 500)->nullable();
            $table->timestamps();

            $table->unique(['location_id', 'code']);
        });

        Schema::create('document_sequences', function (Blueprint $table) {
            $table->foreignId('register_id')->constrained()->restrictOnDelete();
            $table->string('document_type', 12);
            $table->unsignedBigInteger('next_number')->default(1);
            $table->primary(['register_id', 'document_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_sequences');
        Schema::dropIfExists('registers');
        Schema::dropIfExists('locations');
        Schema::dropIfExists('business_settings');
    }
};
