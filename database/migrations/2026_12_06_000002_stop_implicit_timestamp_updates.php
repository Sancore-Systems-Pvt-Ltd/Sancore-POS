<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * With explicit_defaults_for_timestamp disabled, MariaDB/MySQL silently give the first NOT NULL
 * TIMESTAMP column of a table "DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP". Every later
 * UPDATE then rewrote posted business times such as cash_sessions.opened_at, sales_invoices.posted_at
 * and stock_counts.snapshot_at, breaking immutable records and count snapshots (BR-11, FR-INV-05).
 *
 * This removes the implicit ON UPDATE clause while keeping the stored values.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }
        $columns = DB::select(
            "SELECT table_name AS table_name, column_name AS column_name, is_nullable AS is_nullable
               FROM information_schema.columns
              WHERE table_schema = DATABASE() AND data_type = 'timestamp' AND LOWER(extra) LIKE '%on update%'"
        );
        foreach ($columns as $column) {
            $nullability = $column->is_nullable === 'YES' ? 'NULL' : 'NOT NULL';
            DB::statement(sprintf(
                'ALTER TABLE `%s` MODIFY `%s` TIMESTAMP %s DEFAULT CURRENT_TIMESTAMP',
                str_replace('`', '', $column->table_name),
                str_replace('`', '', $column->column_name),
                $nullability,
            ));
        }
    }

    public function down(): void
    {
        // Re-introducing silent rewrites of posted business times is never desirable.
    }
};
