<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Posting a stock count is retry-safe only for the same posting key: a repeat with the key that
 * posted the count succeeds without posting again, and any other repeat is refused.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_counts', function (Blueprint $table) {
            $table->uuid('posting_key')->nullable()->unique()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('stock_counts', function (Blueprint $table) {
            $table->dropUnique(['posting_key']);
            $table->dropColumn('posting_key');
        });
    }
};
