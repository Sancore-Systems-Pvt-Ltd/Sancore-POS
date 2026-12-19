<?php

namespace Tests\Feature\Ops;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/** NFR-06 authenticated synthetic availability check, with NFR-18 operational warnings. */
final class HealthCheckTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'health-test-token-0123456789abcdef';

    private string $backups;

    protected function setUp(): void
    {
        parent::setUp();
        $this->backups = storage_path('framework/testing/health-backups-'.uniqid());
        File::makeDirectory($this->backups, 0755, true);
        config(['pos.health.token' => self::TOKEN, 'pos.backup_path' => $this->backups,
            'pos.health.backup_max_age_hours' => 26, 'pos.health.queue_max_wait_minutes' => 15]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->backups);
        parent::tearDown();
    }

    public function test_nfr06_endpoint_does_not_exist_until_a_token_is_configured(): void
    {
        config(['pos.health.token' => '']);

        $this->getJson('/health', ['Authorization' => 'Bearer anything'])->assertNotFound();
    }

    public function test_nfr06_missing_or_wrong_token_is_rejected_without_running_checks(): void
    {
        $this->getJson('/health')->assertUnauthorized()->assertJsonMissingPath('checks');
        $this->getJson('/health', ['Authorization' => 'Bearer wrong'])->assertUnauthorized()->assertJsonMissingPath('checks');
    }

    public function test_nfr06_healthy_install_reports_ok_without_starting_a_session(): void
    {
        $this->freshBackup();

        $response = $this->getJson('/health', $this->auth())->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('checks.database.status', 'ok')
            ->assertJsonPath('checks.cache.status', 'ok')
            ->assertJsonPath('checks.storage.status', 'ok')
            ->assertJsonPath('checks.queue.status', 'ok')
            ->assertJsonPath('checks.backup.status', 'ok')
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->assertEmpty($response->headers->getCookies(), 'A monitor poll must not create a session.');
    }

    public function test_nfr18_stale_backup_failed_jobs_and_queue_backlog_degrade_but_stay_available(): void
    {
        $this->getJson('/health', $this->auth())->assertOk()
            ->assertJsonPath('status', 'degraded')->assertJsonPath('checks.backup.status', 'warn');

        $stale = $this->freshBackup();
        touch($stale, now()->subHours(30)->getTimestamp());
        $this->getJson('/health', $this->auth())->assertOk()
            ->assertJsonPath('checks.backup.status', 'warn')
            ->assertJsonPath('checks.backup.message', 'Newest backup is 30 hours old (limit 26).');

        $this->freshBackup();
        DB::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default',
            'payload' => '{}', 'exception' => 'secret detail', 'failed_at' => now()->subHour()]);
        $this->getJson('/health', $this->auth())->assertOk()
            ->assertJsonPath('status', 'degraded')->assertJsonPath('checks.backup.status', 'ok')
            ->assertJsonPath('checks.queue.status', 'warn')
            ->assertJsonPath('checks.queue.message', '1 background job(s) failed in the last 24 hours.')
            ->assertDontSee('secret detail');

        DB::table('failed_jobs')->delete();
        config(['queue.default' => 'database']);
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null,
            'available_at' => now()->subMinutes(40)->getTimestamp(), 'created_at' => now()->subMinutes(40)->getTimestamp()]);
        $this->getJson('/health', $this->auth())->assertOk()
            ->assertJsonPath('checks.queue.status', 'warn')
            ->assertJsonPath('checks.queue.message', 'Oldest queued job has waited 40 minutes; check the queue worker.');
    }

    public function test_nfr06_a_critical_failure_returns_503_without_exception_details(): void
    {
        $this->freshBackup();
        config(['filesystems.disks.local.driver' => 'missing-driver']);
        Storage::forgetDisk('local');

        $this->getJson('/health', $this->auth())->assertStatus(503)
            ->assertJsonPath('status', 'fail')
            ->assertJsonPath('checks.storage.status', 'fail')
            ->assertJsonPath('checks.storage.message', 'Check could not complete.')
            ->assertJsonPath('checks.database.status', 'ok')
            ->assertDontSee('missing-driver');
    }

    /** @return array<string, string> */
    private function auth(): array
    {
        return ['Authorization' => 'Bearer '.self::TOKEN];
    }

    private function freshBackup(): string
    {
        $path = $this->backups.DIRECTORY_SEPARATOR.'pos-'.uniqid().'.zip';
        file_put_contents($path, 'zip');

        return $path;
    }
}
