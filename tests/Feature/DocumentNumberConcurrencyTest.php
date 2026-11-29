<?php

namespace Tests\Feature;

use App\Domain\Identity\Enums\RoleCode;
use App\Models\User;
use App\Organization\AllocateDocumentNumber;
use App\Organization\SetupPosting;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class DocumentNumberConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    public function test_two_sample_sales_post_distinct_numbers_at_the_same_register(): void
    {
        $location = DB::table('locations')->insertGetId(['code' => 'MAIN', 'name' => 'Main']);
        $register = DB::table('registers')->insertGetId([
            'location_id' => $location,
            'code' => 'COUNTER',
            'name' => 'Counter',
        ]);
        $admin = User::factory()->create();
        DB::table('role_assignments')->insert([
            'user_id' => $admin->id,
            'role_id' => DB::table('roles')->where('code', RoleCode::Administrator->value)->value('id'),
            'assigned_by' => null,
            'assigned_at' => now(),
        ]);
        DB::table('business_settings')->where('id', 1)->update([
            'currency' => 'LKR', 'inventory_start_date' => '2026-11-28',
        ]);
        app(SetupPosting::class)->openStock($admin, [
            'location_id' => $location, 'sku' => 'TEST', 'name' => 'Sample item',
            'quantity' => 10, 'unit_cost_minor' => 100, 'selling_price_minor' => 200,
        ]);
        $stock = DB::table('opening_stock')->where('sku', 'TEST')->value('id');
        $tender = DB::table('tenders')->insertGetId([
            'code' => 'CASH', 'name' => 'Cash', 'type' => 'cash', 'active' => true,
        ]);
        $data = [
            'register_id' => $register, 'opening_stock_id' => $stock, 'tender_id' => $tender,
            'quantity' => 2, 'unit_price_minor' => 200, 'amount_minor' => 400,
        ];

        $worker = new Process([PHP_BINARY], base_path(), [
            'APP_ENV' => 'testing',
            'POS_TEST_ACTOR_ID' => (string) $admin->id,
            'POS_TEST_SALE_DATA' => json_encode($data + ['request_id' => (string) Str::uuid()], JSON_THROW_ON_ERROR),
        ], <<<'PHP'
        <?php
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $db = $app->make('db')->connection();
        $actor = App\Models\User::findOrFail((int) getenv('POS_TEST_ACTOR_ID'));
        $db->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $sale = $db->transaction(function () use ($app, $db, $actor) {
            // Establish a snapshot while the other sale's changes are uncommitted.
            $db->table('document_sequences')->count();
            echo "ready\n";
            flush();

            return $app->make(App\Organization\SetupPosting::class)->postSale(
                $actor, json_decode(getenv('POS_TEST_SALE_DATA'), true, flags: JSON_THROW_ON_ERROR),
                $app->make(App\Organization\AllocateDocumentNumber::class),
            );
        });
        echo $sale;
        PHP, 15);

        DB::beginTransaction();
        try {
            $first = app(SetupPosting::class)->postSale(
                $admin, $data + ['request_id' => (string) Str::uuid()], app(AllocateDocumentNumber::class),
            );
            $worker->start();
            $ready = $worker->waitUntil(fn ($type, $output) => str_contains($output, "ready\n"));
            $this->assertTrue($ready, $worker->getErrorOutput().$worker->getOutput());
            DB::commit();

            $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
            preg_match('/(\d+)\s*$/', $worker->getOutput(), $saleId);
            $second = (int) ($saleId[1] ?? 0);
            $this->assertDatabaseHas('setup_sales', ['id' => $first, 'document_number' => sprintf('SMP-R%d-000001', $register)]);
            $this->assertDatabaseHas('setup_sales', ['id' => $second, 'document_number' => sprintf('SMP-R%d-000002', $register)]);
            $this->assertDatabaseHas('opening_stock', ['id' => $stock, 'available_quantity' => 6]);
            $this->assertSame(2, SetupPosting::reconciledSales()->count());
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            $worker->stop();
        }
    }
}
