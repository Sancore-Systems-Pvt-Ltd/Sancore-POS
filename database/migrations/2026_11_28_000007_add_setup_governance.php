<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('registers', function (Blueprint $table) {
            $table->string('number_prefix', 12)->nullable();
            $table->unsignedInteger('first_document_number')->default(1);
        });

        Schema::create('store_manager_roles', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained()->restrictOnDelete();
        });

        Schema::create('setup_audit_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 40);
            $table->string('subject_type', 30);
            $table->unsignedBigInteger('subject_id');
            $table->json('details');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('setup_audit_events');
        Schema::dropIfExists('store_manager_roles');

        Schema::table('registers', function (Blueprint $table) {
            $table->dropColumn(['number_prefix', 'first_document_number']);
        });
    }
};
