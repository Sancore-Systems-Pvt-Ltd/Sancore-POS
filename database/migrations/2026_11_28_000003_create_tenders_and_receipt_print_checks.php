<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenders', function (Blueprint $table) {
            $table->id();
            $table->string('code', 24)->unique();
            $table->string('name', 80);
            $table->string('type', 20);
            $table->boolean('active');
            $table->timestamps();
        });

        Schema::create('receipt_print_checks', function (Blueprint $table) {
            $table->foreignId('register_id')->primary()->constrained()->restrictOnDelete();
            $table->foreignId('verified_by')->constrained('users')->restrictOnDelete();
            $table->char('configuration_hash', 64);
            $table->timestamp('verified_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('receipt_print_checks');
        Schema::dropIfExists('tenders');
    }
};
