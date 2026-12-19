# Deployment and Rollback Runbook (`NFR-19`)

## 1. Production Environment Requirements
- Serve from `public/` over **HTTPS** (`APP_URL=https://...`) with a valid certificate, including on a server inside the shop.
- Set `APP_ENV=production` and `APP_DEBUG=false`. In production the app redirects HTTP to HTTPS (non-GET requests over HTTP are refused), sends HSTS, generates `https://` links and marks session cookies Secure (`POS_FORCE_HTTPS`, default on). Behind a TLS-terminating proxy or load balancer set `TRUSTED_PROXIES` to its address (or `*` when only the proxy can reach the app), otherwise every request loops to HTTPS.
- Inject database credentials, `APP_KEY`, mail credentials, `POS_BACKUP_PATH`, `POS_BACKUP_PASSWORD` and `POS_HEALTH_TOKEN` from the deployment secret store (never commit `.env`). Keep a copy of `POS_BACKUP_PASSWORD` off the server; without it no backup can be restored.
- Configure real SMTP (`MAIL_MAILER=smtp` …): staff accounts and password resets are delivered by email.
- Disable PHP exception trace arguments in production (`zend.exception_ignore_args=On`).

## 2. Repeatable Deployment Steps
```bash
composer install --no-dev --optimize-autoloader --no-interaction
npm ci --strict-allow-scripts
npm run build
php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan queue:restart
```

## 3. First Install
1. Create the database and app account, set the environment as in section 1, then run the deployment steps in section 2.
2. `php artisan db:seed --force` seeds roles and permissions only (the demo user is created only in `local`/`testing`).
3. `php artisan pos:create-admin owner@example.com --name="Shop Owner"`: type the password at the hidden prompt (at least 12 characters with letters and numbers). Use `--send-reset-link` instead to email a 15-minute reset link (SMTP must work). `--existing` grants the role to an account that already exists.
4. Sign in, turn on two-factor authentication, then complete `/setup` (business, locations, registers, tenders) and add staff.
5. Run `php artisan pos:backup-daily` once and check the archive appears in `POS_BACKUP_PATH`, then `php artisan pos:restore <archive> --verify-only`.

## 4. Scheduler & Queue Worker
- Run `php artisan schedule:run` every minute via cron / Windows Task Scheduler for the encrypted daily backup (`pos:backup-daily` at `02:00`). It keeps `POS_BACKUP_RETENTION_DAYS` daily archives (default 30; lower values are raised to 30 to keep `NFR-08`'s 30 restore points).
- Run `php artisan queue:work --tries=3 --timeout=120` under Supervisor / systemd / Windows service for background report exports (`NFR-03`).

## 5. Availability Monitoring (`NFR-06`, `NFR-18`)
- Generate a long random token (`php -r "echo bin2hex(random_bytes(32));"`), set it as `POS_HEALTH_TOKEN`, and give it only to the monitoring service. With no token the endpoint returns `404`.
- Configure the monitor to call `GET https://<host>/health` every 60 seconds with the header `Authorization: Bearer <token>`. It is throttled to 60 requests a minute and creates no session.
- `200` with `"status":"ok"`: all checks passed. `200` with `"status":"degraded"`: the POS is serving sales but an administrator must act (see the `warn` check). `503` with `"status":"fail"`: the database, cache or private storage is not working, so count the minute as unavailable. Any other response or a timeout also counts as unavailable.
- Checks: database (reads `business_settings`), cache write/read, private storage write/read, queue (oldest waiting job over `POS_HEALTH_QUEUE_MAX_WAIT_MINUTES`, default 15, or any failed job in 24 hours), and backup (newest archive in `POS_BACKUP_PATH` older than `POS_HEALTH_BACKUP_MAX_AGE_HOURS`, default 26).
- Alert on `503` and on `degraded`. Availability for the month = minutes not unavailable ÷ minutes in the month, excluding agreed maintenance windows; the target is 99.5%. Record the monitoring service, its owner and the monthly figure.
- The `postings` check warns when a rejected posting has been unresolved for longer than `POS_HEALTH_CONFLICT_MAX_AGE_HOURS` (default 24); see section 5.1.
- Failed checks are logged as `Health check failed.` with the check name and exception type (no exception text).
- `/up` stays as Laravel's unauthenticated liveness probe for the load balancer; it does not check the database.

### 5.1 Rejected postings (`NFR-18`)
Postings are atomic, so a rejected sale or stock movement leaves nothing half-posted. When the rejection comes from a conflict rather than a data-entry mistake it is recorded in `posting_conflicts` and listed under **Notifications → Rejected postings** for users with `administration.jobs.view`:

| Category | Rules |
|---|---|
| idempotency | `pos_request_conflict` (a completion key reused with different cart details) |
| stock | `insufficient_stock`, `serial_unavailable`, `receipt_stock_unavailable`, `receipt_serial_unavailable`, `supplier_return_stock_unavailable` |
| costing | `insufficient_cost_layers`, `return_cost_layer_missing`, `receipt_cost_consumed` |
| period | `closed_period_posting`, `later_period_closed` |
| database | deadlock or lock wait timeout after the transaction's retries |

Open each one, check whether the sale or movement was re-entered or still needs to be, and record what was done. A resolution can be recorded once and is written to the operations audit log. The rule list is in `config/pos.php` (`posting_conflicts`).

## 6. Staging Acceptance Environment
- Provision a separate staging database and `APP_ENV=staging` with representative data.
- Verify `/health` returns `200` with `"status":"ok"` using the staging token, and run `php artisan test` on the staging release tag before promoting to production.

## 7. Rollback & Forward-Recovery Procedure
1. **Before deploying:** Run `php artisan pos:backup /secure/path/pre-deploy.zip`.
2. **If application code fails without destructive migration:** Check out the previous release tag, run `composer install --no-dev`, `npm run build`, `php artisan config:cache`, `route:cache`, `view:cache`, and `queue:restart`.
3. **If a migration must be reverted:** Restore the pre-deploy backup into a clean schema via `php artisan pos:restore /secure/path/pre-deploy.zip --verify-only` followed by `pos:restore`, or apply a tested forward-fix migration.
