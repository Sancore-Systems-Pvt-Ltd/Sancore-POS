<?php

namespace Tests\Feature\Ops;

use App\Domain\Identity\Enums\RoleCode;
use App\Models\User;
use App\Shared\Exceptions\BusinessRuleException;
use Database\Seeders\IdentitySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PDOException;
use Tests\TestCase;

/** NFR-18: rejected postings reach administrators, are resolved with an audited note, and show on /health. */
final class PostingConflictTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(IdentitySeeder::class);
        // Stand-in posting endpoints that fail the way real postings do.
        Route::middleware('web')->group(function (): void {
            Route::post('/__test/posting/{code}', fn (string $code) => throw new BusinessRuleException('Rejected: '.$code, $code));
            Route::get('/__test/posting/{code}', fn (string $code) => throw new BusinessRuleException('Rejected: '.$code, $code));
            Route::post('/__test/deadlock', function (): never {
                $pdo = new PDOException('SQLSTATE[40001]: Deadlock found; secret=row-values');
                $pdo->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock'];
                throw new QueryException('mariadb', 'update stock set qty = ?', [5], $pdo);
            });
        });
    }

    public function test_nfr18_only_conflict_rules_and_deadlocks_on_write_requests_are_recorded(): void
    {
        $cashier = $this->user(RoleCode::Cashier);

        $this->actingAs($cashier)->postJson('/__test/posting/pos_request_conflict', ['request_key' => 'abc-123'])->assertStatus(409);
        $this->postJson('/__test/posting/named_customer_required')->assertStatus(409);
        $this->getJson('/__test/posting/insufficient_stock')->assertStatus(409);
        $this->postJson('/__test/deadlock', ['posting_key' => 'key-9'])->assertStatus(500);

        $this->assertDatabaseCount('posting_conflicts', 2);
        $this->assertDatabaseHas('posting_conflicts', ['rule_code' => 'pos_request_conflict', 'category' => 'idempotency',
            'request_key' => 'abc-123', 'actor_id' => $cashier->id, 'message' => 'Rejected: pos_request_conflict']);
        $this->assertDatabaseHas('posting_conflicts', ['rule_code' => 'database_lock_conflict', 'category' => 'database',
            'request_key' => 'key-9', 'message' => 'The posting was rejected by a database lock conflict after retries.']);
        $this->assertStringNotContainsString('secret', (string) DB::table('posting_conflicts')->pluck('message')->implode(' '));
    }

    public function test_nfr18_administrators_see_and_resolve_conflicts_once_with_an_audited_note(): void
    {
        $cashier = $this->user(RoleCode::Cashier);
        $admin = $this->user(RoleCode::Administrator);
        $this->actingAs($cashier)->postJson('/__test/posting/insufficient_stock')->assertStatus(409);
        $id = (int) DB::table('posting_conflicts')->value('id');

        $this->actingAs($cashier)->getJson('/notifications')->assertOk()->assertJsonMissing(['kind' => 'posting_conflict']);
        $this->get("/notifications/posting-conflicts/{$id}")->assertForbidden();

        $this->actingAs($admin)->getJson('/notifications')->assertOk()
            ->assertJsonFragment(['kind' => 'posting_conflict', 'title' => 'Posting rejected: insufficient stock']);
        $this->withoutVite()->get("/notifications/posting-conflicts/{$id}")->assertOk()
            ->assertSee('Rejected: insufficient_stock')->assertSee('Record resolution');

        $this->post("/notifications/posting-conflicts/{$id}/resolve", ['resolution_note' => ''])->assertSessionHasErrors('resolution_note');
        $this->post("/notifications/posting-conflicts/{$id}/resolve", ['resolution_note' => 'Sale re-entered after stock transfer.'])
            ->assertRedirect(route('notifications.posting-conflicts.show', $id));
        $this->assertDatabaseHas('posting_conflicts', ['id' => $id, 'resolved_by' => $admin->id,
            'resolution_note' => 'Sale re-entered after stock transfer.']);
        $this->assertDatabaseHas('operations_audit_events', ['action' => 'posting_conflict_resolved',
            'subject_type' => 'posting_conflict', 'subject_id' => $id, 'actor_id' => $admin->id]);

        $this->postJson("/notifications/posting-conflicts/{$id}/resolve", ['resolution_note' => 'Second attempt'])
            ->assertStatus(409)->assertJsonPath('code', 'posting_conflict_resolved');
        $this->getJson('/notifications')->assertOk()->assertJsonMissing(['kind' => 'posting_conflict']);
    }

    public function test_nfr18_health_turns_degraded_only_for_conflicts_left_unresolved_too_long(): void
    {
        config(['pos.health.token' => 'tok-0123456789', 'pos.health.conflict_max_age_hours' => 24]);
        $this->actingAs($this->user(RoleCode::Cashier))->postJson('/__test/posting/insufficient_cost_layers')->assertStatus(409);
        auth()->logout();

        $this->getJson('/health', ['Authorization' => 'Bearer tok-0123456789'])->assertOk()
            ->assertJsonPath('checks.postings.status', 'ok')
            ->assertJsonPath('checks.postings.message', '1 recent rejected posting(s) awaiting review.');

        DB::table('posting_conflicts')->update(['occurred_at' => now()->subHours(30)]);
        $this->getJson('/health', ['Authorization' => 'Bearer tok-0123456789'])->assertOk()
            ->assertJsonPath('status', 'degraded')->assertJsonPath('checks.postings.status', 'warn')
            ->assertJsonPath('checks.postings.message', '1 rejected posting(s) unresolved for over 24 hours.');
    }

    private function user(RoleCode $role): User
    {
        $user = User::factory()->create(['active' => true]);
        DB::table('role_assignments')->insert(['user_id' => $user->id,
            'role_id' => DB::table('roles')->where('code', $role->value)->value('id'), 'assigned_at' => now()]);

        return $user;
    }
}
