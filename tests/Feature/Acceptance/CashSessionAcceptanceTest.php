<?php

namespace Tests\Feature\Acceptance;

use App\Domain\Identity\Enums\PermissionCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Acceptance\Concerns\ComputerShopFixture;
use Tests\TestCase;

/** AT-14: open, record cash in and out, refund, count, close and reconcile a variance; exclude bank and card. */
final class CashSessionAcceptanceTest extends TestCase
{
    use ComputerShopFixture;
    use RefreshDatabase;

    public function test_drawer_equation_excludes_card_and_reconciles_a_reviewed_shortage(): void
    {
        $f = $this->shop();
        $session = $this->openSession($f['cashier'], $f['register'], 500000);

        // Cash sale of two mice and a card sale of one keyboard (card must not enter the drawer).
        $this->cashSale($f, $session, $f['mouse'], '2', 300000);
        $this->actingAs($f['cashier'])->postJson('/pos/complete', [
            'request_key' => (string) Str::uuid(), 'register_id' => $f['register'], 'cash_session_id' => $session,
            'lines' => [['item_variant_id' => $f['keyboard'], 'quantity' => '1']],
            'tenders' => [['tender_id' => $f['card'], 'amount_minor' => 450000, 'external_reference' => 'AUTH-77812']],
        ])->assertOk();

        // Authorised cash out for a delivery float needs a consumed approval for a cashier.
        $approval = $this->approve($f['cashier'], $f['manager'], PermissionCode::CashMovementsManage->value, $f['register'], 50000);
        $this->actingAs($f['cashier'])->postJson("/sessions/{$session}/movements", [
            'direction' => 'out', 'category' => 'delivery_float', 'amount_minor' => 50000,
            'reason' => 'Delivery float for Lanka Traders laptop delivery', 'reference' => 'VCH-001', 'approval_id' => $approval,
        ])->assertCreated();
        $this->assertDatabaseHas('approvals', ['id' => $approval, 'status' => 'consumed']);

        // Expected = 5,000 + 3,000 - 500 = 7,500; count 7,450 = 50 shortage, above the 20.00 review threshold.
        $this->postJson("/sessions/{$session}/count", ['actual_cash_minor' => 745000])->assertConflict()
            ->assertJsonPath('code', 'cash_variance_reason_required');
        $this->postJson("/sessions/{$session}/count", ['actual_cash_minor' => 745000, 'variance_reason' => 'Short change given to customer'])
            ->assertOk()->assertJsonPath('data.expected_minor', 750000)->assertJsonPath('data.variance_minor', -5000)
            ->assertJsonPath('data.review_required', true);
        $this->postJson("/sessions/{$session}/close")->assertOk();
        $closed = DB::table('cash_sessions')->find($session);
        $summary = json_decode($closed->closing_summary, true);
        $this->assertSame(750000, $summary['expected_cash_minor']);
        $this->assertSame([['tender' => 'Card (manual terminal)', 'entries' => 1, 'amount_minor' => 450000]], $summary['excluded_non_cash']);

        // Closed sessions accept no more cash postings.
        $this->postJson("/sessions/{$session}/movements", [
            'direction' => 'in', 'category' => 'float_top_up', 'amount_minor' => 100, 'reason' => 'late',
        ])->assertConflict();

        // The cashier cannot reconcile their own session; a different manager must accept the variance.
        $this->postJson("/sessions/{$session}/reconcile", ['note' => 'self'])->assertForbidden();
        $this->actingAs($f['manager'])->postJson("/sessions/{$session}/reconcile", ['note' => 'Reviewed'])
            ->assertConflict()->assertJsonPath('code', 'cash_variance_review_required');
        $this->postJson("/sessions/{$session}/reconcile", [
            'note' => 'Shortage accepted after CCTV review', 'reviewed_cash_minor' => 745000, 'variance_accepted' => true,
            'handover_to' => $f['manager2']->id, 'handover_reference' => 'SAFE-BAG-19',
        ])->assertOk();

        $this->assertDatabaseHas('cash_sessions', [
            'id' => $session, 'status' => 'reconciled', 'actual_cash_minor' => 745000, 'counted_by' => $f['cashier']->id,
            'reconciled_by' => $f['manager']->id, 'reviewed_cash_minor' => 745000, 'handover_to' => $f['manager2']->id,
        ]);
        $this->assertDatabaseHas('cash_session_counts', ['cash_session_id' => $session, 'count_role' => 'cashier', 'counted_by' => $f['cashier']->id]);
        $this->assertDatabaseHas('cash_session_counts', ['cash_session_id' => $session, 'count_role' => 'reviewer', 'counted_by' => $f['manager']->id]);
        $this->assertDatabaseHas('operations_audit_events', ['subject_type' => 'cash_session', 'subject_id' => $session, 'action' => 'cash_session_reconciled']);
    }

    public function test_one_open_session_per_register_and_only_assigned_cashiers(): void
    {
        $f = $this->shop();
        $this->openSession($f['cashier'], $f['register']);
        $this->actingAs($f['cashier'])->postJson('/sessions', ['register_id' => $f['register'], 'opening_cash_minor' => 0])
            ->assertConflict()->assertJsonPath('code', 'cash_session_already_open');
        $this->actingAs($f['cashier2'])->postJson('/sessions', ['register_id' => $f['register'], 'opening_cash_minor' => 0])
            ->assertConflict()->assertJsonPath('code', 'invalid_cash_session_assignment');
        $this->actingAs($f['inventory'])->postJson('/sessions', ['register_id' => $f['register2'], 'opening_cash_minor' => 0])->assertForbidden();
    }

    public function test_cash_movements_need_a_single_use_approval_and_cannot_exceed_the_drawer(): void
    {
        $f = $this->shop();
        $session = $this->openSession($f['cashier'], $f['register'], 100000);
        $movement = ['direction' => 'in', 'category' => 'float_top_up', 'amount_minor' => 20000, 'reason' => 'More change for laptops'];
        $this->actingAs($f['cashier'])->postJson("/sessions/{$session}/movements", $movement)
            ->assertConflict()->assertJsonPath('code', 'cash_movement_approval_required');
        $approval = $this->approve($f['cashier'], $f['manager'], PermissionCode::CashMovementsManage->value, $f['register'], 20000);
        $this->actingAs($f['cashier'])->postJson("/sessions/{$session}/movements", $movement + ['approval_id' => $approval])->assertCreated();
        $this->postJson("/sessions/{$session}/movements", $movement + ['approval_id' => $approval])->assertConflict();

        // Category must match direction; a manager may record small movements directly but not more than the drawer holds.
        $this->actingAs($f['manager'])->postJson("/sessions/{$session}/movements", ['direction' => 'out', 'category' => 'float_top_up', 'amount_minor' => 1, 'reason' => 'x'])->assertUnprocessable();
        $this->postJson("/sessions/{$session}/movements", ['direction' => 'out', 'category' => 'safe_drop', 'amount_minor' => 120001, 'reason' => 'Safe drop'])
            ->assertConflict()->assertJsonPath('code', 'cash_movement_exceeds_drawer');
        $this->postJson("/sessions/{$session}/movements", ['direction' => 'out', 'category' => 'safe_drop', 'amount_minor' => 100000, 'reason' => 'Safe drop'])->assertCreated();

        // Another cashier cannot post into this drawer.
        $this->actingAs($f['cashier2'])->postJson("/sessions/{$session}/movements", ['direction' => 'in', 'category' => 'other_in', 'amount_minor' => 100, 'reason' => 'x'])
            ->assertConflict()->assertJsonPath('code', 'cash_movement_not_allowed');
    }

    public function test_cash_moved_after_count_requires_a_recount_and_closed_session_blocks_sales(): void
    {
        $f = $this->shop();
        $session = $this->openSession($f['cashier'], $f['register'], 100000);
        $this->actingAs($f['cashier'])->postJson("/sessions/{$session}/count", ['actual_cash_minor' => 100000])->assertOk();
        $this->cashSale($f, $session, $f['mouse'], '1', 150000);
        $this->postJson("/sessions/{$session}/close")->assertConflict()->assertJsonPath('code', 'cash_session_recount_required');
        $this->postJson("/sessions/{$session}/count", ['actual_cash_minor' => 250000])->assertOk()->assertJsonPath('data.variance_minor', 0);
        $this->postJson("/sessions/{$session}/close")->assertOk();
        $this->actingAs($f['cashier'])->postJson('/pos/complete', [
            'request_key' => (string) Str::uuid(), 'register_id' => $f['register'], 'cash_session_id' => $session,
            'lines' => [['item_variant_id' => $f['mouse'], 'quantity' => '1']],
            'tenders' => [['tender_id' => $f['cash'], 'amount_minor' => 150000]],
        ])->assertConflict()->assertJsonPath('code', 'pos_session_required');
    }

    public function test_session_pages_and_forms_respect_ownership(): void
    {
        $f = $this->shop();
        $this->withoutVite();
        $this->actingAs($f['cashier'])->post('/sessions', ['register_id' => $f['register'], 'opening_cash' => '5,000.00'])
            ->assertRedirect()->assertSessionHas('status');
        $session = (int) DB::table('cash_sessions')->value('id');
        $this->assertDatabaseHas('cash_sessions', ['id' => $session, 'opening_cash_minor' => 500000]);
        $this->get('/sessions')->assertOk()->assertSee('Session #'.$session);
        $this->get("/sessions/{$session}")->assertOk()->assertSee('Count the drawer')->assertSee('Expected drawer cash');
        $this->from("/sessions/{$session}")->post("/sessions/{$session}/count", ['actual_cash' => '4900'])
            ->assertRedirect("/sessions/{$session}")->assertSessionHasErrors('business');
        $this->post("/sessions/{$session}/count", ['actual_cash' => 'abc'])->assertSessionHasErrors('actual_cash_minor');
        $this->get("/sessions/{$session}/report")->assertOk()->assertSee('Preview');
        $this->actingAs($f['cashier2'])->get("/sessions/{$session}")->assertForbidden();
        $this->actingAs($f['auditor'])->get("/sessions/{$session}")->assertOk()->assertDontSee('Count the drawer');
    }
}
