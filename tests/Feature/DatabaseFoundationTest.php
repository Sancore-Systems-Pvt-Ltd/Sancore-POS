<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DatabaseFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_is_isolated_and_migrations_use_innodb(): void
    {
        $connection = DB::connection();
        $server = $connection->selectOne('SELECT DATABASE() AS db_name, VERSION() AS db_version, @@default_storage_engine AS engine');

        $this->assertTrue(app()->environment('testing'));
        $this->assertSame('sancore_pos_test', $server->db_name);
        $this->assertSame('InnoDB', $server->engine);
        $this->assertNotEmpty($server->db_version);
        foreach (['migrations', 'users', 'sessions', 'cache', 'jobs', 'failed_jobs'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "Missing migrated table: {$table}");
        }

        $nonInnoDb = $connection->select(
            "SELECT TABLE_NAME FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND ENGINE <> 'InnoDB'"
        );
        $this->assertSame([], $nonInnoDb);
    }

    public function test_testing_configuration_uses_ephemeral_services(): void
    {
        $this->assertFalse(config('app.debug'));
        $this->assertNotEmpty(config('app.key'));
        $this->assertSame('array', config('session.driver'));
        $this->assertSame('array', config('cache.default'));
        $this->assertSame('sync', config('queue.default'));
    }
}
