<?php

use App\Domain\Identity\Enums\RoleCode;
use Database\Seeders\IdentitySeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Copy every legacy assignment before removing the temporary SET tables.
        (new IdentitySeeder)->run();

        Schema::dropIfExists('cashier_roles');
        Schema::dropIfExists('store_manager_roles');
    }

    public function down(): void
    {
        Schema::create('cashier_roles', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained()->restrictOnDelete();
            $table->foreignId('assigned_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('assigned_at');
        });

        Schema::create('store_manager_roles', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained()->restrictOnDelete();
        });

        $cashierRole = DB::table('roles')->where('code', RoleCode::Cashier->value)->value('id');
        $managerRole = DB::table('roles')->where('code', RoleCode::StoreManager->value)->value('id');

        foreach (DB::table('role_assignments')->where('role_id', $cashierRole)->get() as $assignment) {
            DB::table('cashier_roles')->insert([
                'user_id' => $assignment->user_id,
                'assigned_by' => $assignment->assigned_by ?? $assignment->user_id,
                'assigned_at' => $assignment->assigned_at,
            ]);
        }

        DB::table('store_manager_roles')->insertUsing(
            ['user_id'],
            DB::table('role_assignments')->where('role_id', $managerRole)->select('user_id'),
        );
    }
};
