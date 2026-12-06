<?php

namespace Tests\Feature;

use App\Domain\Identity\Enums\RoleCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_administrator_lands_on_an_operational_overview(): void
    {
        $admin = User::factory()->create(['name' => 'Admin User']);
        DB::table('role_assignments')->insert([
            'user_id' => $admin->id,
            'role_id' => DB::table('roles')->where('code', RoleCode::Administrator->value)->value('id'),
            'assigned_by' => null,
            'assigned_at' => now(),
        ]);

        $this->withoutVite()->actingAs($admin)->get('/')
            ->assertOk()
            ->assertSee('Good')
            ->assertSee('At a glance')
            ->assertSee('Business settings')
            ->assertSee('Settings')
            ->assertSee('data-theme-select', false)
            ->assertSee('<option value="system">System</option>', false)
            ->assertSee('<option value="light">Light</option>', false)
            ->assertSee('<option value="dark">Dark</option>', false);
    }
}
