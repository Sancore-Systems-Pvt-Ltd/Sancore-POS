# Deployment and Rollback Runbook (`NFR-19`)

## 1. Production Environment Requirements
- Serve from `public/` over **HTTPS** (`APP_URL=https://...`).
- Set `APP_ENV=production`, `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true`.
- Inject database credentials, `APP_KEY`, mail credentials, and `POS_BACKUP_PATH` from the deployment secret store (never commit `.env`).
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

## 3. Scheduler & Queue Worker
- Run `php artisan schedule:run` every minute via cron / Windows Task Scheduler for daily `pos:backup` (`02:00`) and 30-day `pos:backup-prune`.
- Run `php artisan queue:work --tries=3 --timeout=120` under Supervisor / systemd / Windows service for background report exports (`NFR-03`).

## 4. Staging Acceptance Environment
- Provision a separate staging database and `APP_ENV=staging` with representative data.
- Verify `/up` health endpoint returns `200 OK` and run `php artisan test` on the staging release tag before promoting to production.

## 5. Rollback & Forward-Recovery Procedure
1. **Before deploying:** Run `php artisan pos:backup /secure/path/pre-deploy.zip`.
2. **If application code fails without destructive migration:** Check out the previous release tag, run `composer install --no-dev`, `npm run build`, `php artisan config:cache`, `route:cache`, `view:cache`, and `queue:restart`.
3. **If a migration must be reverted:** Restore the pre-deploy backup into a clean schema via `php artisan pos:restore /secure/path/pre-deploy.zip --verify-only` followed by `pos:restore`, or apply a tested forward-fix migration.
