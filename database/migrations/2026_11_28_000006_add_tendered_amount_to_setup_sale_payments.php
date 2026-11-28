<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('setup_sale_payments', function (Blueprint $table) {
            $table->unsignedBigInteger('tendered_minor')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('setup_sale_payments', function (Blueprint $table) {
            $table->dropColumn('tendered_minor');
        });
    }
};
