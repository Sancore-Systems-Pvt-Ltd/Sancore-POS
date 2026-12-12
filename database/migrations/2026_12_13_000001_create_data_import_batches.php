<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('data_import_batches', function (Blueprint $table): void {
            $table->id();
            $table->char('sha256', 64)->unique();
            $table->string('kind', 32);
            $table->unsignedInteger('row_count');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
        Schema::create('data_import_rows', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('data_import_batch_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('row_number');
            $table->string('status', 24);
            $table->string('source_key', 120);
            $table->timestamps();
            $table->unique(['data_import_batch_id', 'row_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_import_rows');
        Schema::dropIfExists('data_import_batches');
    }
};
