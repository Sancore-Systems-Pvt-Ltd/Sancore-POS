# Local setup on Windows

Install XAMPP with PHP 8.2 and enable the PDO MySQL, mbstring, OpenSSL and ZIP extensions in the active php.ini. Add C:\xampp\php to PATH and check with php --version and php --ini. Install Composer 2, Git, Node.js 24 LTS and npm 11.20.0. Start MySQL from the XAMPP control panel (the server is MariaDB). The default local endpoint is 127.0.0.1:3306.

Connect with your MariaDB administrator, for example `C:\xampp\mysql\bin\mysql.exe -h 127.0.0.1 -u root -p`. Use the configured admin account and omit -p only if that local account has no password. Run the following SQL with a unique password you generate locally.

```sql
CREATE DATABASE sancore_pos CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'sancore_pos_app'@'127.0.0.1' IDENTIFIED BY '<local password>';
GRANT ALL PRIVILEGES ON `sancore\_pos`.* TO 'sancore_pos_app'@'127.0.0.1';
```

Clone the repository and run these commands at its root. Fill in DB_USERNAME and DB_PASSWORD in .env after copying it, using the account you created. If a working .env already exists, keep its settings.

```powershell
composer install
Copy-Item .env.example .env
php artisan key:generate
php artisan config:clear
php artisan migrate
php artisan db:seed
npm.cmd ci --strict-allow-scripts
```

Set `POS_SETUP_ADMIN_EMAIL` in `.env` to the seeded or existing administrator email before seeding. The identity seeder converts that address into an Administrator role assignment; subsequent authorization uses roles rather than the environment value. Local password reset links are written through the configured mail transport (`MAIL_MAILER=log` by default).

Run `php artisan serve` and `npm.cmd run dev` in separate terminals. Visit http://127.0.0.1:8000 and click the React Test button. To verify compiled assets, stop Vite, run `npm.cmd run build` and reload the page while Laravel is running. The manifest and output are written under public/build. If Vite exited abruptly, remove the stale public/hot marker before checking the production build.

Use DB_CONNECTION=mariadb for XAMPP and DB_CONNECTION=mysql for MySQL 8.4. Both connections use InnoDB. Set APP_DEBUG=true only when needed on your local machine. Keep machine-specific settings in .env.
