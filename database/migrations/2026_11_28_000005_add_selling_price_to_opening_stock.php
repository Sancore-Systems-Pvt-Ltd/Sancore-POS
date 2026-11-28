<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('opening_stock', function (Blueprint $table) {
            $table->unsignedBigInteger('selling_price_minor')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('opening_stock', function (Blueprint $table) {
            $table->dropColumn('selling_price_minor');
        });
    }
};
