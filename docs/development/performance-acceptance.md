# Performance and Availability Acceptance (`#18`, `AT-21`)

## Targets (`NFR-01`–`NFR-06`)
- **`NFR-01` Item lookup:** `< 1s` at 95th percentile (25,000 active SKUs, 5 registers, 20 concurrent users).
- **`NFR-02` Sale posting (up to 50 lines):** `< 2s` at 95th percentile (excluding printer/external provider).
- **`NFR-03` Dashboard & monthly reports:** `< 5s` at 95th percentile; long exports run asynchronously via `?async=1` (`ExportReportJob`) and download from `/reports/export-jobs/{exportId}`.
- **`NFR-04` Concurrency:** Final-unit race test verified in `CounterPosAcceptanceTest::test_at10_last_unit_cannot_be_sold_twice_from_two_registers`.
- **`NFR-05` Atomic posting & retry:** Verified in `CounterPosAcceptanceTest::test_at10_completion_is_idempotent_and_recoverable`.
- **`NFR-06` Availability (99.5% monthly):** Monitored via `GET /up` synthetic health checks every 60 seconds; hosting owner maintains MariaDB, PHP-FPM/web server, queue worker, and daily backup schedule.

## Running Local Benchmark
```powershell
php artisan pos:benchmark --iterations=20
```
Record staging server specifications, browser versions, network latency, and p95 results alongside staging `AT-21` sign-off.
