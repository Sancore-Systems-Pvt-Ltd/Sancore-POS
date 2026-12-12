<?php

namespace Tests\Feature\Acceptance;

use App\Domain\Identity\Enums\RoleCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Acceptance\Concerns\ComputerShopFixture;
use Tests\TestCase;

final class DataImportAcceptanceTest extends TestCase
{
    use ComputerShopFixture;
    use RefreshDatabase;

    public function test_opening_dues_preview_commit_and_replay_rejection(): void
    {
        $fixture = $this->shop();
        $admin = $this->shopUser(RoleCode::Administrator);
        $csv = "customer_id,amount_minor,effective_date,currency\n{$fixture['business']},12500,2025-01-01,LKR\n";
        $this->actingAs($admin)->postJson('/data/import/opening-dues', [
            'party' => 'customer', 'file' => UploadedFile::fake()->createWithContent('opening.csv', $csv),
        ])->assertOk()
            ->assertJsonPath('rows.0.valid', true)
            ->assertJsonPath('rows.0.status', 'create')
            ->assertJsonPath('summary.creates', 1)
            ->assertJsonPath('summary.reconciliation.total_amount_minor', 12500)
            ->assertJsonPath('committed', false);
        $this->postJson('/data/import/opening-dues', [
            'party' => 'customer', 'commit' => true,
            'file' => UploadedFile::fake()->createWithContent('opening.csv', $csv),
        ])->assertOk()->assertJsonPath('committed', true);
        $this->assertSame(12500, (int) DB::table('customer_receivable_entries')
            ->where('customer_id', $fixture['business'])->where('kind', 'opening')->sum('amount_minor'));
        $this->getJson('/reports/import-jobs')->assertOk()
            ->assertJsonPath('batches.0.row_count', 1)
            ->assertJsonPath('batches.0.rows.0.status', 'posted');
        $this->postJson('/data/import/opening-dues', [
            'party' => 'customer', 'commit' => true,
            'file' => UploadedFile::fake()->createWithContent('opening.csv', $csv),
        ])->assertUnprocessable();
    }

    public function test_opening_stock_import_posts_once_through_existing_stock_service(): void
    {
        $fixture = $this->shop();
        $admin = $this->shopUser(RoleCode::Administrator);
        $location = DB::table('locations')->insertGetId([
            'code' => 'IMP', 'name' => 'Import location', 'active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $csv = "location_id,item_variant_id,quantity,unit_cost_minor\n{$location},{$fixture['mouse']},2,100000\n";
        $this->actingAs($admin)->postJson('/data/import/opening-stock', [
            'file' => UploadedFile::fake()->createWithContent('stock.csv', $csv),
        ])->assertOk()
            ->assertJsonPath('rows.0.valid', true)
            ->assertJsonPath('summary.reconciliation.total_quantity', 2)
            ->assertJsonPath('summary.reconciliation.total_value_minor', 200000);
        $this->postJson('/data/import/opening-stock', [
            'commit' => true, 'file' => UploadedFile::fake()->createWithContent('stock.csv', $csv),
        ])->assertOk()->assertJsonPath('committed', true);
        $this->assertDatabaseHas('opening_stock', [
            'location_id' => $location, 'item_variant_id' => $fixture['mouse'], 'quantity' => 2,
        ]);
        $this->postJson('/data/import/opening-stock', [
            'commit' => true, 'file' => UploadedFile::fake()->createWithContent('stock.csv', $csv),
        ])->assertUnprocessable();
    }

    public function test_at19_data_ui_templates_item_and_party_imports_preview_reasons_and_reject_duplicates(): void
    {
        $f = $this->shop();
        $admin = $this->shopUser(RoleCode::Administrator);
        $categoryId = (int) DB::table('categories')->value('id');
        $unitId = (int) DB::table('units')->value('id');

        $this->actingAs($f['cashier'])->withoutVite()->get('/data')->assertForbidden();
        $this->actingAs($admin)->withoutVite()->get('/data')->assertOk()
            ->assertSee('Data import, exports & recovery')
            ->assertSee('Items template');
        $this->get('/data/import/opening-dues/template?party=items')->assertOk();

        // Preview mixed valid, duplicate, and invalid item rows.
        $mixedItems = implode("\n", [
            'sku,name,type,category_id,unit_id,sales_price_minor,purchase_price_minor,tracking_mode',
            "IMP-ITEM-1,Imported Mousepad,goods,{$categoryId},{$unitId},250000,150000,quantity",
            "MSE-WL,Duplicate SKU,goods,{$categoryId},{$unitId},150000,100000,quantity",
            "BAD-SVC,Invalid Service Tracking,service,{$categoryId},{$unitId},100000,0,serialized",
        ]);
        $this->postJson('/data/import/items', [
            'file' => UploadedFile::fake()->createWithContent('items-mixed.csv', $mixedItems),
        ])->assertOk()
            ->assertJsonPath('summary.total_rows', 3)
            ->assertJsonPath('summary.creates', 1)
            ->assertJsonPath('summary.duplicates', 1)
            ->assertJsonPath('summary.rejected', 1)
            ->assertJsonPath('rows.1.status', 'duplicate')
            ->assertJsonPath('rows.2.status', 'rejected');

        $validItems = implode("\n", [
            'sku,name,type,category_id,unit_id,sales_price_minor,purchase_price_minor,tracking_mode',
            "IMP-ITEM-1,Imported Mousepad,goods,{$categoryId},{$unitId},250000,150000,quantity",
        ]);
        $this->postJson('/data/import/items', [
            'commit' => true,
            'file' => UploadedFile::fake()->createWithContent('items-valid.csv', $validItems),
        ])->assertOk()->assertJsonPath('committed', true);
        $this->assertDatabaseHas('item_variants', ['sku' => 'IMP-ITEM-1']);

        // Party import (customers) + duplicate rejection.
        $parties = "account_number,display_name,type\nCUST-IMP-1,Kandy Retail Hub,business\n";
        $this->postJson('/data/import/parties', [
            'party' => 'customer', 'commit' => true,
            'file' => UploadedFile::fake()->createWithContent('parties.csv', $parties),
        ])->assertOk()->assertJsonPath('summary.reconciliation.customer_count', 1);
        $this->assertDatabaseHas('customers', ['account_number' => 'CUST-IMP-1']);
        $this->postJson('/data/import/parties', [
            'party' => 'customer',
            'file' => UploadedFile::fake()->createWithContent('parties-dup.csv', $parties),
        ])->assertOk()->assertJsonPath('summary.duplicates', 1);
    }

    public function test_at19_opening_cut_off_prevents_duplicating_historical_entries_and_stock(): void
    {
        $f = $this->shop();
        $admin = $this->shopUser(RoleCode::Administrator);
        $session = $this->openSession($f['cashier'], $f['register']);
        $this->cashSale($f, $session, $f['mouse'], '1', 150000, ['customer_id' => $f['business']]);

        // Opening stock at $f['location'] for $f['mouse'] already exists; must be flagged as duplicate.
        $stockCsv = "location_id,item_variant_id,quantity,unit_cost_minor\n{$f['location']},{$f['mouse']},5,100000\n";
        $this->actingAs($admin)->postJson('/data/import/opening-stock', [
            'file' => UploadedFile::fake()->createWithContent('dup-stock.csv', $stockCsv),
        ])->assertOk()->assertJsonPath('summary.duplicates', 1);

        // Customer has historical receivable entry on/before today; opening due on today must be blocked.
        DB::table('customer_receivable_entries')->insert([
            'customer_id' => $f['business'], 'kind' => 'invoice', 'direction' => 'debit',
            'document_number' => 'INV-HIST-1', 'source_type' => 'sales_invoice', 'source_id' => 1,
            'amount_minor' => 50000, 'effective_date' => '2026-01-01', 'currency' => 'LKR',
            'created_by' => $admin->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $dueCsv = "customer_id,amount_minor,effective_date,currency\n{$f['business']},50000,2026-01-01,LKR\n";
        $this->postJson('/data/import/opening-dues', [
            'party' => 'customer',
            'file' => UploadedFile::fake()->createWithContent('dup-due.csv', $dueCsv),
        ])->assertOk()->assertJsonPath('summary.duplicates', 1);
    }

    public function test_at19_and_at20_portable_exports_and_recovery_verification_reporting(): void
    {
        $f = $this->shop();
        $exporter = $this->shopUser(RoleCode::ProtectedDataExporter);
        $admin = $this->shopUser(RoleCode::Administrator);

        $this->actingAs($f['auditor'])->get('/data/export/items')->assertForbidden();
        $this->actingAs($exporter)->get('/data/export/items')->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $this->get('/data/export/parties?party=customer')->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $this->assertDatabaseHas('operations_audit_events', ['action' => 'portable_exported', 'actor_id' => $exporter->id]);
        $this->assertDatabaseHas('operations_audit_events', ['action' => 'party_exported', 'actor_id' => $exporter->id]);

        DB::table('data_recovery_verifications')->insert([
            'archive_sha256' => str_repeat('a', 64),
            'table_count' => 135,
            'private_file_count' => 3,
            'status' => 'verified',
            'verified_at' => now(),
        ]);
        $this->actingAs($admin)->getJson('/reports/import-jobs')->assertOk()
            ->assertJsonPath('recovery_verifications.0.status', 'verified')
            ->assertJsonPath('recovery_verifications.0.table_count', 135);
        $this->withoutVite()->get('/data')->assertOk()->assertSee('verified');

        $this->artisan('pos:restore', ['archive' => 'nonexistent-backup.zip', '--verify-only' => true])
            ->assertFailed();
    }
}
