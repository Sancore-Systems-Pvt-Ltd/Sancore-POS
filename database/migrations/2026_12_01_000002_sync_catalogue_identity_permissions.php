<?php

use Database\Seeders\IdentitySeeder;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        (new IdentitySeeder)->run();
    }

    public function down(): void
    {
        // Keep stable IAM identities because roles may already be assigned and audited.
    }
};
