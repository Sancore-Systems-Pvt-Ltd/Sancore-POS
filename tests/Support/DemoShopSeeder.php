<?php

namespace Tests\Support;

use App\Domain\Identity\Enums\RoleCode;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Acceptance\Concerns\ComputerShopFixture;

/**
 * Local demo data for manual UI testing: the same computer shop the acceptance tests use.
 * Run only against a throwaway database, for example:
 *   DB_DATABASE=sancore_pos_demo php artisan migrate:fresh --seed
 *   DB_DATABASE=sancore_pos_demo php artisan db:seed --class="Tests\Support\DemoShopSeeder"
 *
 * Every demo login uses the password "password".
 */
final class DemoShopSeeder extends Seeder
{
    use ComputerShopFixture;

    public function run(): void
    {
        $shop = $this->shop();
        $logins = [
            'cashier' => ['Chamari Cashier (Front counter 1)', 'cashier@sancore.test'],
            'cashier2' => ['Kasun Cashier (Front counter 2)', 'cashier2@sancore.test'],
            'manager' => ['Dilani Store Manager', 'manager@sancore.test'],
            'manager2' => ['Ruwan Store Manager', 'manager2@sancore.test'],
            'inventory' => ['Isuru Inventory Officer', 'inventory@sancore.test'],
            'accounts' => ['Anoma Accounts Officer', 'accounts@sancore.test'],
            'auditor' => ['Tharindu Auditor', 'auditor@sancore.test'],
        ];
        foreach ($logins as $key => [$name, $email]) {
            /** @var User $user */
            $user = $shop[$key];
            DB::table('users')->where('id', $user->id)->update([
                'name' => $name, 'email' => $email, 'password' => Hash::make('password'), 'active' => true,
            ]);
        }

        // An owner account for business setup, team and access, and the audit log.
        if (! DB::table('users')->where('email', 'admin@sancore.test')->exists()) {
            $admin = User::factory()->create([
                'name' => 'Shop Owner (Administrator)', 'email' => 'admin@sancore.test', 'password' => Hash::make('password'), 'active' => true,
            ]);
            DB::table('role_assignments')->insert([
                'user_id' => $admin->id, 'role_id' => DB::table('roles')->where('code', RoleCode::Administrator->value)->value('id'),
                'assigned_by' => null, 'assigned_at' => now(),
            ]);
        }

        $this->call(DemoCatalogueSeeder::class);
    }
}
