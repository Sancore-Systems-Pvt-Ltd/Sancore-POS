<?php

use Database\Seeders\IdentitySeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Lets store managers, inventory and purchasing officers print shelf stickers. */
return new class extends Migration
{
    public function up(): void
    {
        (new IdentitySeeder)->run();
    }

    public function down(): void
    {
        $permission = DB::table('permissions')->where('code', 'catalogue.stickers.print')->value('id');
        if ($permission !== null) {
            DB::table('role_permissions')->where('permission_id', $permission)->delete();
            DB::table('permissions')->where('id', $permission)->delete();
        }
    }
};
