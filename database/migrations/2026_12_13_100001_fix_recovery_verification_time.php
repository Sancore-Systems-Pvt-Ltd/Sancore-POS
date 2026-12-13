<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE data_recovery_verifications MODIFY verified_at DATETIME NOT NULL');
    }

    public function down(): void
    {
        // Keep verified event times free of implicit database updates.
    }
};
