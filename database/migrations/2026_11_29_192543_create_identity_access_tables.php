<?php

use Database\Seeders\IdentitySeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('active')->default(true)->after('password');
            $table->dateTime('deactivated_at')->nullable()->after('active');
            $table->foreignId('deactivated_by')
                ->nullable()
                ->after('deactivated_at')
                ->constrained('users')
                ->restrictOnDelete();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('code', 50)->unique();
            $table->string('name', 100);
            $table->string('description', 255)->nullable();
            $table->boolean('system')->default(true);
            $table->timestamps();
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('code', 100)->unique();
            $table->string('name', 150);
            $table->string('category', 50)->index();
            $table->timestamps();
        });

        Schema::create('role_permissions', function (Blueprint $table) {
            $table->foreignId('role_id')
                ->constrained()
                ->cascadeOnDelete();

            $table->foreignId('permission_id')
                ->constrained()
                ->cascadeOnDelete();

            $table->primary(['role_id', 'permission_id']);
        });

        Schema::create('role_assignments', function (Blueprint $table) {
            $table->id();

            $table->foreignId('user_id')
                ->constrained()
                ->restrictOnDelete();

            $table->foreignId('role_id')
                ->constrained()
                ->restrictOnDelete();

            $table->foreignId('assigned_by')
                ->nullable()
                ->constrained('users')
                ->restrictOnDelete();

            $table->dateTime('assigned_at');
            $table->unique(['user_id', 'role_id']);
            $table->index(['role_id', 'user_id']);
        });

        Schema::create('auth_sessions', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignId('user_id')
                ->constrained()
                ->restrictOnDelete();

            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 500)->nullable();

            $table->dateTime('last_activity_at');
            $table->dateTime('expires_at');
            $table->dateTime('revoked_at')->nullable();

            $table->foreignId('revoked_by')
                ->nullable()
                ->constrained('users')
                ->restrictOnDelete();

            $table->timestamps();

            $table->index(['user_id', 'revoked_at']);
            $table->index('expires_at');
        });

        Schema::create('approvals', function (Blueprint $table) {
            $table->id();

            $table->foreignId('requester_id')
                ->constrained('users')
                ->restrictOnDelete();

            $table->foreignId('approver_id')
                ->nullable()
                ->constrained('users')
                ->restrictOnDelete();

            $table->foreignId('permission_id')
                ->constrained()
                ->restrictOnDelete();

            $table->foreignId('location_id')
                ->nullable()
                ->constrained()
                ->restrictOnDelete();

            $table->foreignId('register_id')
                ->nullable()
                ->constrained()
                ->restrictOnDelete();

            $table->string('subject_type', 80)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->unsignedBigInteger('amount_minor')->nullable();

            $table->string('status', 20)->default('pending');
            $table->text('reason');

            $table->dateTime('requested_at');
            $table->dateTime('decided_at')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('consumed_at')->nullable();

            $table->timestamps();

            $table->index(['requester_id', 'status']);
            $table->index(['approver_id', 'status']);
            $table->index(['subject_type', 'subject_id']);
        });

        Schema::create('identity_audit_events', function (Blueprint $table) {
            $table->id();

            $table->foreignId('actor_id')
                ->nullable()
                ->constrained('users')
                ->restrictOnDelete();

            $table->foreignId('subject_user_id')
                ->nullable()
                ->constrained('users')
                ->restrictOnDelete();

            $table->string('action', 80);
            $table->json('details');
            $table->dateTime('created_at');

            $table->index(['subject_user_id', 'created_at']);
            $table->index(['action', 'created_at']);
        });

        // System authorization data must exist immediately after a fresh migration.
        (new IdentitySeeder)->run();
    }

    public function down(): void
    {
        Schema::dropIfExists('identity_audit_events');
        Schema::dropIfExists('approvals');
        Schema::dropIfExists('auth_sessions');
        Schema::dropIfExists('role_assignments');
        Schema::dropIfExists('role_permissions');
        Schema::dropIfExists('permissions');
        Schema::dropIfExists('roles');

        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['deactivated_by']);
            $table->dropColumn([
                'active',
                'deactivated_at',
                'deactivated_by',
            ]);
        });
    }
};
