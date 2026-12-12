<?php

use Database\Seeders\IdentitySeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * Adds receipt reprint and reporting-period permissions and lets store managers approve the
 * sales exceptions they supervise (RS 2.5): discounts, price overrides, credit sales and reprints.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new IdentitySeeder)->run();
    }

    public function down(): void
    {
        // Permission rows are reference data; reverting the code reverts the role mapping on the next seed.
    }
};
