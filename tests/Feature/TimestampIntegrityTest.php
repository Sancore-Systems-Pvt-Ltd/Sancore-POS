<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Posted business times must never be rewritten by the database on a later UPDATE (BR-11). */
final class TimestampIntegrityTest extends TestCase
{
    use RefreshDatabase;

    public function test_no_column_is_silently_updated_by_the_database(): void
    {
        $columns = DB::select(
            "SELECT CONCAT(table_name, '.', column_name) AS name FROM information_schema.columns
              WHERE table_schema = DATABASE() AND LOWER(extra) LIKE '%on update%'"
        );

        $this->assertSame([], array_map(fn ($column) => $column->name, $columns));
    }
}
