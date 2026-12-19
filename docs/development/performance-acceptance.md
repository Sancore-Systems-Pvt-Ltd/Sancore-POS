# Performance and Availability Acceptance (`#18`, `AT-21`)

## Targets (`NFR-01`–`NFR-06`)
- **`NFR-01` Item lookup:** `< 1s` at 95th percentile (25,000 active SKUs, 5 registers, 20 concurrent users).
- **`NFR-02` Sale posting (up to 50 lines):** `< 2s` at 95th percentile (excluding printer/external provider).
- **`NFR-03` Dashboard & monthly reports:** `< 5s` at 95th percentile; long exports run asynchronously via `?async=1` (`ExportReportJob`) and download from `/reports/export-jobs/{exportId}`.
- **`NFR-04` Concurrency:** Final-unit race test verified in `CounterPosAcceptanceTest::test_at10_last_unit_cannot_be_sold_twice_from_two_registers`.
- **`NFR-05` Atomic posting & retry:** Verified in `CounterPosAcceptanceTest::test_at10_completion_is_idempotent_and_recoverable`.
- **`NFR-06` Availability (99.5% monthly):** Measured by an authenticated synthetic check, `GET /health` with `Authorization: Bearer <POS_HEALTH_TOKEN>`, every 60 seconds (database, cache, private storage, queue and backup age; `503` = unavailable). Setup and the availability formula are in [deployment-runbook.md](deployment-runbook.md#5-availability-monitoring-nfr-06-nfr-18); tests in `tests/Feature/Ops/HealthCheckTest.php`. The hosting owner maintains MariaDB, PHP-FPM/web server, queue worker, daily backup schedule and the monitoring service. Still to do: choose the hosting and monitoring service, name the owner, and record a month of results.

## Local capacity benchmark (`tests/Feature/Perf/CapacityBenchmarkTest.php`)

The benchmark is opt-in. It loads a dedicated `*bench*` schema (25,000 active SKUs, five registers, posted 50-line sales
history), times real requests through the HTTP kernel (routing, middleware, authorisation, validation, JSON), asserts
the targets above and writes `storage/app/capacity-benchmark.json`. Run it in Git Bash (an empty root password cannot be
passed from PowerShell):

```bash
DB_USERNAME=root DB_PASSWORD= DB_DATABASE=sancore_pos_bench POS_CAPACITY_BENCHMARK=1 \
POS_CAPACITY_SKUS=25000 POS_CAPACITY_ITERATIONS=100 php -d memory_limit=2G artisan test --filter=CapacityBenchmarkTest
```

`POS_CAPACITY_RESEED=1` rebuilds the dataset; `POS_CAPACITY_HISTORY_SALES=N` changes the history size (default 200 sales).

### Result: 19 December 2026

Environment: Windows 11 workstation, PHP 8.2.12, XAMPP MariaDB 10.4.32 with the default 16 MB InnoDB buffer pool,
single process, no network latency or concurrency. Dataset: 25,000 active SKUs, 5 registers, 316 posted invoices
(15,800 invoice lines), 15,801 stock movements. 100 runs per POS check and dashboard; 20 per report.

| Check | p50 (ms) | p95 (ms) | Target (ms) | Result |
|---|---:|---:|---:|---|
| POS page load | 83 | 111 | — | — |
| Scan lookup (`/pos/items/lookup`) | 131 | 162 | 1,000 | Pass |
| Live search | 237 | 304 | 1,000 | Pass |
| Item picker grid | 456 | 521 | 1,000 | Pass |
| 50-line sale posting | 812 | 955 | 2,000 | Pass |
| Dashboard | 276 | 408 | 5,000 | Pass |
| Sales summary (month) | 217 | 240 | 5,000 | Pass |
| Sales analysis (month) | 1,046 | 1,159 | 5,000 | Pass |
| Invoice register | 129 | 169 | 5,000 | Pass |
| Gross profit (month) | 1,343 | 1,494 | 5,000 | Pass |
| Stock summary | 1,447 | 1,556 | 5,000 | Pass |
| FIFO valuation | 1,394 | 1,536 | 5,000 | Pass |

### Changes that brought the 25,000-SKU run within target

A 10-run trial before these changes measured the item picker grid at 12.5 s, sales analysis at 26.6 s, gross profit at
16.7 s and FIFO valuation at 6.9 s (p95).

- **POS page** no longer embeds the whole catalogue (it ran 3+ queries per SKU). Scans resolve on the server through
  `GET /pos/items/lookup` (serial at the register's location, then SKU or active barcode; several matches are
  ambiguous); recalled held carts load current item data with `GET /pos/items?ids[]=…`.
- **POS search** picks the page of ids first, then loads details for those rows only. Browsing ranks by stock from one
  grouped read per location; term searches keep per-item stock subqueries because they match few items. Category and
  brand are joined only for term searches, and the joins run from `items` outward (`STRAIGHT_JOIN`), because MariaDB
  otherwise started from `categories` and sorted the whole catalogue in a temporary table.
- **Stock balances** (`InventoryLedger::balances()`): three grouped queries instead of four per item, used by the stock
  summary report and the dashboard reorder count.
- **Gross profit and sales analysis** read allocations, provisional layers, returned cost and return credits in grouped
  queries per 1,000 invoice lines instead of one to five queries per line. These reports grow with sales volume, not
  SKUs, so this matters most against the staging history target.
- **FIFO valuation** groups and sorts layers with plain arrays and `usort` instead of multi-key `Collection::sortBy`,
  builds the drill-down URL once, and now honours the report's `item_variant_id` filter (it was silently ignored).
- **Indexes** for opening stock per variant, identifier codes and serial codes
  (`2026_12_13_100002_add_pos_lookup_indexes`).

### What this does not prove

Local results are supporting evidence only. `AT-21` still needs a staging run with 20 concurrent users, real network
latency and about one million history lines, with the server specification recorded. The POS browse and stock summary
read every stock movement at the location, so their cost grows with movement history; if the staging run shows that,
the next step is a maintained per-location stock balance table. Give the production database a buffer pool that holds
the catalogue tables (the local 16 MB default cannot).

Record staging server specifications, browser versions, network latency, and p95 results alongside staging `AT-21` sign-off.
