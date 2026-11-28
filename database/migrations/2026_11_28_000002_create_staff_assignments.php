<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('registers', function (Blueprint $table) {
            $table->unique(['id', 'location_id']);
        });

        Schema::create('location_staff', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->primary(['user_id', 'location_id']);
        });

        Schema::create('register_staff', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('location_id');
            $table->unsignedBigInteger('register_id');
            $table->primary(['user_id', 'register_id']);
            $table->foreign(['user_id', 'location_id'])->references(['user_id', 'location_id'])
                ->on('location_staff')->cascadeOnDelete();
            $table->foreign(['register_id', 'location_id'])->references(['id', 'location_id'])
                ->on('registers')->restrictOnDelete()->restrictOnUpdate();
        });

        Schema::create('staff_assignment_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('actor_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('location_id');
            $table->unsignedBigInteger('register_id')->nullable();
            $table->string('action', 12);
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_assignment_events');
        Schema::dropIfExists('register_staff');
        Schema::dropIfExists('location_staff');

        Schema::table('registers', function (Blueprint $table) {
            $table->dropUnique(['id', 'location_id']);
        });
    }
};
