<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        // Roles and permissions only on a shop install: the demo account has a known password. Create the first
        // administrator there with `php artisan pos:create-admin`.
        if (! app()->environment(['local', 'testing'])) {
            $this->call(IdentitySeeder::class);
            $this->command?->warn('Skipped the demo user outside local/testing. Run "php artisan pos:create-admin <email>".');

            return;
        }

        User::query()->firstOrCreate(
            ['email' => 'maya@example.com'],
            [
                'name' => 'Test User',
                'password' => 'password',
            ],
        );

        $this->call(IdentitySeeder::class);
    }
}
