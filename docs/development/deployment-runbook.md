# Deployment and recovery runbook

## Production configuration

Set `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL` to the HTTPS origin, and `SESSION_SECURE_COOKIE=true`. Terminate TLS at the web server or trusted proxy and allow only HTTPS access. Inject `APP_KEY`, database credentials, mail credentials, and any external secrets from a restricted secret store; do not commit them. Set `POS_BACKUP_PATH` to a directory outside the web root on encrypted, access-controlled storage. Keep at least 30 daily restore points and monitor the scheduler and backup alerts.

## Repeatable deployment

Deploy a reviewed commit to staging first. Run the same migration and acceptance checks there with representative data. Record the commit SHA, migration list, tester, date, and results. On production, take and verify a backup before deploying. Then run:

```text
composer install --no-dev --prefer-dist --no-interaction
npm ci
npm run build
php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

Start a supervised queue worker (`php artisan queue:work --tries=3`) and run `php artisan schedule:run` every minute via Task Scheduler or cron. Confirm `/up`, login, POS posting, reporting, notifications, queue processing, and the next backup. Keep the previous release artifact until acceptance completes.

## Recovery and escalation

If a deployment fails before business writes, return traffic to the previous release and use forward-compatible migrations. If a migration or posting changed business data, stop writes and use a reviewed forward fix; do not reverse posted records with ad hoc SQL. For data recovery, use the isolated restore procedure in [data-recovery.md](data-recovery.md), reconcile stock, serials, party balances, allocations, documents and attachments, then cut traffic to the verified recovery point. Record the recovery point and elapsed time against the 24-hour RPO and 8-hour RTO.

Operators should hold the affected transaction, preserve its request or document identity, and notify an administrator when posting, payment, stock, or closing status is unclear. Administrators should inspect the document, audit trail, failed jobs, and linked ledgers before retrying. Retry using the original request identity; escalate unresolved discrepancies to the technical owner and record the correction reason and evidence.
