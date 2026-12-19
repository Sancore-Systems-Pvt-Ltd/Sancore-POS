# Phase 4 Execution Plan (for Codex): `#20 [QA-OPS]`, `#18 [QA-PERF]`, `#21 [QA-UI]` & Release Prep

Continue work in `D:\Sancore Systems\Sancore-POS` on branch `15-21-reports-admin-data-quality` (HEAD after `afde3bd`).
Baseline issues `#1`–`#17`, `#19`, and `#40` are implemented and committed. Do **not** start optional extensions `#22`–`#39` (`FR-EXT-01`–`FR-EXT-18`).

---

## Conventions & Constraints
- Query builder (`DB::table`), integer minor currency units (`Money`), `ExactMath` (scale `1,000,000`).
- Throw `BusinessRuleException(message, code)` for expected rule conflicts.
- Audit operational actions with `OperationsAudit::record(...)`.
- Enforce permissions and location/register scope on the server via `AuthorizationService::allows(...)`.
- Do not weaken or delete existing tests. Do not close GitHub issues automatically unless asked.
- One commit per issue: `feat(<area>): ... (#N)`.

---

## 1. `#20 [QA-OPS]` — Recovery, Deployment & Maintainability
**Requirements:** `NFR-07`, `NFR-08`, `NFR-18`, `NFR-19`, `NFR-21`, `NFR-23`, `NFR-24` | **Acceptance:** `AT-20`, `AT-22`

### Tasks
1. **Automated Daily Backups & Retention (`NFR-08`, `NFR-18`):**
   - Add a scheduled task in `routes/console.php` running `pos:backup` daily into a configurable backup directory (`POS_BACKUP_PATH`, default `storage/app/backups`), pruning archives older than 30 days (`30 daily restore points`).
   - On backup failure, log an error and record an actionable alert/failed-job entry visible in `NotificationCenter` (`/notifications`).
   - Add a `--prune` or `pos:backup-prune` option/command and unit/feature test verifying 30-day retention pruning and failure logging.
2. **Deployment & Rollback Runbook (`NFR-19`):**
   - Create `docs/development/deployment-runbook.md` covering:
     - Production `.env` requirements (`APP_ENV=production`, `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true`, HTTPS, secret injection).
     - Repeatable `composer install --no-dev`, `npm ci && npm run build`, `php artisan migrate --force`, `php artisan config:cache`, `php artisan route:cache`, `php artisan view:cache`.
     - Staging acceptance setup, rollback / forward-recovery procedure, and queue/scheduler cron/supervisor setup.
3. **Full `AT-20` Recovery Rehearsal (`NFR-07`, `NFR-21`):**
   - Run a clean `pos:backup` -> `pos:restore --verify-only` -> `pos:restore` into an empty MariaDB schema + empty private files directory using representative transactions (stock, party balances, allocations, serials, documents, attachments).
   - Verify `data_recovery_verifications` row is recorded and reconciled counts/hashes match; document the rehearsal result (with date, table count, file count, restoration time) in `docs/development/data-recovery.md`.
4. **Escalation & Module Interface Docs (`NFR-23`, `NFR-24`):**
   - Ensure `docs/architecture/module-boundaries.md` and `docs/development/` cover posting/reversal interfaces and operator escalation steps for unresolved transactions.
5. **Commit:** `feat(ops): schedule daily backups, retention pruning, and deployment runbook (#20)`.

---

## 2. `#18 [QA-PERF]` — Performance & Availability
**Requirements:** `NFR-01`, `NFR-02`, `NFR-03`, `NFR-06` (plus `NFR-04`, `NFR-05` already in `CounterPosAcceptanceTest`) | **Acceptance:** `AT-10`, `AT-21`

### Tasks
1. **Background Queue for Long Exports (`NFR-03`):**
   - Add a queued export job (`App\Jobs\ExportReportJob`) for large datasets in `ReportExportController` / `PortableExportController` (e.g., triggered via `?async=1` or when row count exceeds threshold), writing the CSV to private storage and surfacing status/download in `/notifications` or `/reports/import-jobs`.
   - Add feature test verifying queued export execution and authorized download.
2. **Capacity Seeder & Benchmark Script (`NFR-01`, `NFR-02`, `NFR-03`):**
   - Create an artisan command or seeder (`pos:benchmark` or `CapacityBenchmarkSeeder`) supporting `25,000` active SKUs and representative historical transaction lines (`5` registers, `20` concurrent users).
   - Measure and record 95th-percentile timings for:
     - Item lookup (`NFR-01`: `< 1s` p95)
     - 50-line POS sale completion (`NFR-02`: `< 2s` p95)
     - Dashboard & monthly reports (`NFR-03`: `< 5s` p95)
   - Record benchmark environment, dataset distribution, and p95 results in `docs/development/performance-acceptance.md`.
3. **Availability & Synthetic Monitoring (`NFR-06`):**
   - Document `/up` health check monitoring, 99.5% monthly availability target, and hosting responsibilities in `docs/development/performance-acceptance.md`.
4. **Commit:** `feat(perf): add queued exports, capacity benchmark, and AT-21 evidence (#18)`.

---

## 3. `#21 [QA-UI]` — Interface Compatibility & Decimal Verification
**Requirements:** `NFR-15`, `NFR-16`, `NFR-17`, `NFR-22` | **Acceptance:** `AT-04`, `AT-22`

### Tasks
1. **Keyboard, Focus & Non-Color State Audit (`NFR-15`):**
   - Verify `resources/js/pos/PosApp.tsx` and management Blade views support keyboard-only operation, labelled fields, visible `focus-visible` outlines, readable errors, and non-color state badges (`<x-status-badge>`).
2. **Responsive & Browser Acceptance Evidence (`NFR-16`, `NFR-17`, `AT-22`):**
   - Verify POS at `1366x768` and management views (`/`, `/reports`, `/data`, `/sales`, `/inventory`, `/valuation`) at `768px` width without horizontal overflow or lost actions.
   - Record exact tested Windows Chrome and Edge (current & previous major) versions and outcomes in `docs/development/ui-acceptance.md`.
3. **Commit:** `docs(qa): record AT-22 browser, viewport, and accessibility evidence (#21)`.

---

## 4. Final Verification & Release Wrap-Up
1. Run full CI suite:
   ```powershell
   php artisan config:clear
   php artisan test
   php vendor/bin/pint --test
   npm.cmd run typecheck
   npm.cmd run build
   ```
2. Update `docs/development/` traceability if any new files/tests were added.
3. Merge `15-21-reports-admin-data-quality` -> `dev` -> `main` via PR, and close GitHub issues `#15`–`#21` once staging acceptance is signed off.
