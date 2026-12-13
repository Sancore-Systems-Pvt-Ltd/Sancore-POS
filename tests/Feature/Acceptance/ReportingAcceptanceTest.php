<?php

namespace Tests\Feature\Acceptance;

use App\Domain\Identity\Enums\RoleCode;
use App\Domain\Payments\Actions\CustomerPaymentService;
use App\Jobs\ExportReportJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Acceptance\Concerns\ComputerShopFixture;
use Tests\TestCase;

final class ReportingAcceptanceTest extends TestCase
{
    use ComputerShopFixture;
    use RefreshDatabase;

    public function test_background_exports_are_private_and_downloadable_when_ready(): void
    {
        $this->shop();
        $admin = $this->shopUser(RoleCode::Administrator);
        $other = $this->shopUser(RoleCode::Cashier);
        Queue::fake();
        Storage::fake('local');

        $this->actingAs($admin)->getJson('/reports/export/sales?async=1&from=2026-01-01&to=2026-12-31')->assertStatus(202)
            ->assertJsonPath('status', 'pending');
        $id = (string) DB::table('async_exports')->where('kind', 'report')->value('id');
        Queue::assertPushed(ExportReportJob::class);
        $this->actingAs($other)->getJson("/exports/{$id}")->assertNotFound();
        $this->actingAs($admin);
        app(ExportReportJob::class, ['exportId' => $id])->handle();
        $this->getJson("/exports/{$id}")->assertOk()->assertJsonPath('status', 'ready');
        $this->get("/exports/{$id}/download")->assertOk();
        $this->actingAs($other)->get("/exports/{$id}/download")->assertNotFound();
        $this->actingAs($admin);

        $this->getJson('/data/export/items?async=1')->assertStatus(202);
        $portableId = (string) DB::table('async_exports')->where('kind', 'portable')->value('id');
        app(ExportReportJob::class, ['exportId' => $portableId])->handle();
        $this->getJson("/exports/{$portableId}")->assertOk()->assertJsonPath('status', 'ready');
        $this->get("/exports/{$portableId}/download")->assertOk();
    }

    public function test_report_catalogue_and_all_report_families_render_for_administrator(): void
    {
        $this->shop();
        $admin = $this->shopUser(RoleCode::Administrator);
        $this->actingAs($admin)->withoutVite()->get('/reports')->assertOk()
            ->assertSee('Gross profit by item')->assertSee('Tender reconciliation');
        $dates = 'from=2026-01-01&to=2026-12-31&as_of=2026-12-31';
        $paths = [
            '/reports/sales', '/reports/analysis/sales', '/reports/invoices',
            '/reports/aging/customer', '/reports/finance/collections', '/reports/register/returns',
            '/reports/register/orders', '/reports/stock', '/reports/register/stock-movements',
            '/reports/reorder-aging', '/reports/register/serials', '/reports/register/stock-counts',
            '/reports/inventory', '/reports/gross-profit', '/reports/register/purchase-orders',
            '/reports/analysis/purchases', '/reports/finance/supplier-bills', '/reports/aging/supplier',
            '/reports/finance/supplier-payments', '/reports/register/cash-sessions',
            '/reports/register/tenders', '/reports/register/activity', '/reports/import-jobs',
            '/reports/tender-reconciliation',
        ];
        foreach ($paths as $path) {
            $this->getJson($path.'?'.$dates)->assertOk()
                ->assertJsonStructure(['currency', 'generated_at', 'filters', 'cutoff']);
        }
        $this->withoutVite()->get('/reports/view/sales?'.$dates)->assertOk()
            ->assertSee('Sales summary')->assertSee('LKR');
        $this->get('/reports/export/sales?'.$dates)->assertOk();
        $this->get('/reports/export/tenders?'.$dates)->assertOk();
        $this->get('/reports/print/sales?'.$dates)->assertOk();
        $this->get('/reports/export/gross-profit?'.$dates)->assertOk();
        $this->get('/reports/print/inventory?'.$dates)->assertOk();
    }

    public function test_sales_summary_matches_posted_invoices_and_export_is_audited(): void
    {
        $fixture = $this->shop();
        $session = $this->openSession($fixture['cashier'], $fixture['register']);
        $invoice = $this->cashSale($fixture, $session, $fixture['mouse'], '1', 150000)['invoice_id'];
        $date = (string) DB::table('sales_invoices')->where('id', $invoice)->value('invoice_date');
        $admin = $this->shopUser(RoleCode::Administrator);

        $this->actingAs($admin)->getJson("/reports/sales?from={$date}&to={$date}")
            ->assertOk()->assertJsonPath('invoice_count', 1)->assertJsonPath('sales_minor', 150000)
            ->assertJsonPath('credit_minor', 0)->assertJsonPath('net_sales_minor', 150000);
        $this->getJson("/reports/invoices?as_of={$date}")
            ->assertOk()->assertJsonPath('rows.0.invoice_id', $invoice);
        $this->getJson("/reports/gross-profit?from={$date}&to={$date}")
            ->assertOk()->assertJsonPath('rows.0.net_revenue_minor', 150000)
            ->assertJsonPath('rows.0.sold_cost_minor', 100000)
            ->assertJsonPath('gross_profit_minor', 50000)
            ->assertJsonPath('provisional', false);
        $this->getJson('/reports/stock')->assertOk()
            ->assertJsonPath('rows.0.available_scaled', 19000000);
        $this->get("/reports/sales.csv?from={$date}&to={$date}")->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $this->assertDatabaseHas('operations_audit_events', ['action' => 'sales_report_exported', 'actor_id' => $admin->id]);
        $this->get('/data/export/invoices')->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $this->assertDatabaseHas('operations_audit_events', ['action' => 'portable_exported', 'actor_id' => $admin->id]);
    }

    public function test_at17_historical_as_of_balances_and_dashboard_agree_with_ledgers(): void
    {
        $f = $this->shop();
        $day1 = now()->subDays(3)->toDateString();
        $day3 = now()->toDateString();
        $session = $this->openSession($f['cashier'], $f['register']);
        $approval = $this->approve($f['cashier'], $f['manager'], 'credit_sales.post', $f['register'], 450000);

        $sale = $this->actingAs($f['cashier'])->postJson('/pos/complete', [
            'request_key' => (string) Str::uuid(),
            'register_id' => $f['register'],
            'cash_session_id' => $session,
            'customer_id' => $f['business'],
            'credit_minor' => 450000,
            'credit_approval_id' => $approval,
            'lines' => [['item_variant_id' => $f['keyboard'], 'quantity' => '1']],
            'tenders' => [],
        ])->assertOk()->json('data');

        $invoiceId = (int) $sale['invoice_id'];
        $entryId = (int) DB::table('sales_invoices')->where('id', $invoiceId)->value('receivable_entry_id');
        DB::table('sales_invoices')->where('id', $invoiceId)->update(['invoice_date' => $day1]);
        DB::table('customer_receivable_entries')->where('id', $entryId)->update(['effective_date' => $day1]);

        // Record a bank collection on Day 3 and verify Day 1 vs Day 3 as-of balances.
        $paymentId = app(CustomerPaymentService::class)->record($f['accounts'], [
            'customer_id' => $f['business'],
            'location_id' => $f['location'],
            'tender_id' => $f['bank'],
            'amount_minor' => 200000,
            'external_reference' => 'BANK-AT17-01',
            'allocations' => [['invoice_id' => $invoiceId, 'amount_minor' => 200000]],
        ], (string) Str::uuid());
        $payEntryId = (int) DB::table('customer_payments')->where('id', $paymentId)->value('receivable_entry_id');
        DB::table('customer_receivable_entries')->where('id', $payEntryId)->update(['effective_date' => $day3]);
        DB::table('customer_receivable_allocations')->where('credit_entry_id', $payEntryId)->update(['effective_date' => $day3]);

        $admin = $this->shopUser(RoleCode::Administrator);
        $this->actingAs($admin)->getJson("/reports/invoices?as_of={$day1}")
            ->assertOk()->assertJsonPath('rows.0.outstanding_minor', 450000);
        $this->getJson("/reports/aging/customer?as_of={$day1}&party_id={$f['business']}")
            ->assertOk()->assertJsonPath('rows.0.balance_minor', 450000);

        $this->getJson("/reports/invoices?as_of={$day3}")
            ->assertOk()->assertJsonPath('rows.0.outstanding_minor', 250000);
        $this->getJson("/reports/aging/customer?as_of={$day3}&party_id={$f['business']}")
            ->assertOk()->assertJsonPath('rows.0.balance_minor', 250000);

        $this->withoutVite()->get('/')->assertOk()
            ->assertSee('Customer dues')
            ->assertSee('LKR 2,500.00');
    }

    public function test_at17_permissions_cost_visibility_and_location_scope_are_enforced(): void
    {
        $f = $this->shop();
        $otherLocation = DB::table('locations')->insertGetId([
            'code' => 'KDY', 'name' => 'Kandy branch', 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $dates = 'from=2026-01-01&to=2026-12-31&as_of=2026-12-31';

        $this->actingAs($f['cashier'])->getJson('/reports/sales?'.$dates)->assertForbidden();
        $this->getJson('/reports/export/sales?'.$dates)->assertForbidden();

        // Auditor can view reports at assigned location, but cannot see costs, margins, exports, or unassigned locations.
        DB::table('location_staff')->insert(['location_id' => $f['location'], 'user_id' => $f['auditor']->id]);
        $this->actingAs($f['auditor'])->getJson('/reports/stock')->assertOk();
        $this->getJson('/reports/gross-profit?'.$dates)->assertForbidden();
        $this->getJson('/reports/inventory?'.$dates)->assertForbidden();
        $this->getJson('/reports/reorder-aging?'.$dates)->assertForbidden();
        $this->getJson('/reports/analysis/purchases?'.$dates)->assertForbidden();
        $this->getJson('/reports/export/stock?'.$dates)->assertForbidden();
        $this->getJson('/reports/sales?'.$dates.'&location_id='.$otherLocation)->assertForbidden();
        $this->withoutVite()->get('/reports/view/gross-profit?'.$dates)->assertForbidden();
    }

    public function test_at17_provisional_costs_are_flagged_on_margin_and_valuation_reports(): void
    {
        $f = $this->shop();
        $session = $this->openSession($f['cashier'], $f['register']);
        $this->cashSale($f, $session, $f['laptop'], '1', 25000000, [
            'lines' => [[
                'item_variant_id' => $f['laptop'],
                'quantity' => '1',
                'serial_holding_ids' => [$f['serials']['LAP-SN-001']],
            ]],
        ]);
        $today = now()->toDateString();
        $admin = $this->shopUser(RoleCode::Administrator);

        $this->actingAs($admin)->getJson("/reports/gross-profit?from={$today}&to={$today}&item_variant_id={$f['laptop']}")
            ->assertOk()
            ->assertJsonPath('provisional', true)
            ->assertJsonPath('rows.0.provisional_cost', true)
            ->assertJsonPath('gross_profit_minor', 5000000);

        $this->withoutVite()->get("/reports/view/gross-profit?from={$today}&to={$today}&item_variant_id={$f['laptop']}")
            ->assertOk()
            ->assertSee('Provisional valuation notice')
            ->assertSee('LAP-14');
    }
}
