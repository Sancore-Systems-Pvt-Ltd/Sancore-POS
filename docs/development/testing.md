# Automated testing

Provision a separate MariaDB schema and account using an administrative session. Generate a local password for the account.

```sql
CREATE DATABASE sancore_pos_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'sancore_pos_test'@'127.0.0.1' IDENTIFIED BY '<test password>';
GRANT ALL PRIVILEGES ON `sancore\_pos\_test`.* TO 'sancore_pos_test'@'127.0.0.1';
```

Copy .env.testing.example to .env.testing, fill in the test password and keep DB_DATABASE=sancore_pos_test. Clear any DB_URL and DB_* shell overrides before running locally. Set DB_CONNECTION=mysql for a MySQL test server. Keep the account scoped to the test schema because RefreshDatabase rebuilds that schema. Clear Laravel's cached configuration before running tests.

```powershell
Copy-Item .env.testing.example .env.testing
php artisan config:clear
php artisan key:generate --env=testing
php artisan migrate --env=testing
php artisan test
php vendor/bin/pint --test
composer check-platform-reqs
npm.cmd run typecheck
npm.cmd run build
```

Keep database-backed checks in tests/Feature and independent PHP units in tests/Unit. For interactive changes, run Vite and check the affected behavior in the browser. Repeat against a compiled build with Vite stopped.

GitHub Actions runs on pull requests targeting main and pushes to main. It provisions a temporary MySQL 8.4 service with a dedicated test user and schema, generates a temporary key, applies migrations, runs PHPUnit and Pint, checks TypeScript and compiles assets. It installs from composer.lock and package-lock.json. npm CI uses strict lifecycle-script approval for the locked esbuild version.
