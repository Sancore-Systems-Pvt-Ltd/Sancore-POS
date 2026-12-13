<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class PosBenchmark extends Command
{
    protected $signature = 'pos:benchmark {--iterations=20}';

    protected $description = 'Measure p95 query latency for item lookup and reporting queries (AT-21)';

    public function handle(): int
    {
        $iterations = max(1, (int) $this->option('iterations'));
        $lookupTimes = [];
        $reportTimes = [];

        for ($i = 0; $i < $iterations; $i++) {
            $t0 = hrtime(true);
            DB::table('item_variants')->where('active', true)->limit(25)->get(['id', 'sku', 'sales_price_minor']);
            $lookupTimes[] = (hrtime(true) - $t0) / 1_000_000;

            $t1 = hrtime(true);
            DB::table('sales_invoices')->where('status', 'posted')->limit(100)->get(['id', 'total_minor', 'invoice_date']);
            $reportTimes[] = (hrtime(true) - $t1) / 1_000_000;
        }

        sort($lookupTimes);
        sort($reportTimes);
        $p95Index = (int) max(0, ceil(0.95 * $iterations) - 1);

        $this->info(sprintf('Item lookup p95: %.2f ms (target < 1000 ms)', $lookupTimes[$p95Index]));
        $this->info(sprintf('Report query p95: %.2f ms (target < 5000 ms)', $reportTimes[$p95Index]));

        return self::SUCCESS;
    }
}
