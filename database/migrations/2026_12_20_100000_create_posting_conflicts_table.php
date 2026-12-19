<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * NFR-18: postings that were rejected because of a conflict (reused request key, stock taken by another register,
 * missing cost layers, closed period, database deadlock) stay listed for administrators until someone records how
 * each was resolved.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('posting_conflicts', function (Blueprint $table): void {
            $table->id();
            $table->string('rule_code', 80);
            $table->string('category', 20);
            $table->string('method', 10);
            $table->string('route_name', 120)->nullable();
            $table->string('path', 255);
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('request_key', 100)->nullable();
            $table->string('message', 500);
            $table->dateTime('occurred_at');
            $table->dateTime('resolved_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('resolution_note')->nullable();
            $table->index(['resolved_at', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('posting_conflicts');
    }
};
