<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('data_recovery_verifications', function (Blueprint $table): void {
            $table->id();
            $table->char('archive_sha256', 64);
            $table->unsignedInteger('table_count');
            $table->unsignedInteger('private_file_count');
            $table->string('status', 20);
            $table->timestamp('verified_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_recovery_verifications');
    }
};
