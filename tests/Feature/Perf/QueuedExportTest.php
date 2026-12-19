<?php

namespace Tests\Feature\Perf;

use App\Domain\Identity\Enums\RoleCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Acceptance\Concerns\ComputerShopFixture;
use Tests\TestCase;

final class QueuedExportTest extends TestCase
{
    use ComputerShopFixture;
    use RefreshDatabase;

    public function test_nfr03_async_report_export_queues_and_downloads_csv(): void
    {
        $f = $this->shop();
        $admin = $this->shopUser(RoleCode::Administrator);
        $dates = 'from=2026-01-01&to=2026-12-31';

        $response = $this->actingAs($admin)->getJson("/reports/export/sales?{$dates}&async=1")
            ->assertStatus(202)
            ->assertJsonPath('queued', true);

        $downloadUrl = $response->json('download_url');
        $this->get($downloadUrl)->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');

        $this->actingAs($f['cashier'])->get($downloadUrl)->assertForbidden();

        $otherAdmin = $this->shopUser(RoleCode::Administrator);
        $this->actingAs($otherAdmin)->get($downloadUrl)->assertNotFound();
        $this->actingAs($otherAdmin)->getJson($response->json('status_url'))->assertNotFound();
    }
}
