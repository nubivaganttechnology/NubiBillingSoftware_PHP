# MilesWeb Shared Hosting Deployment Guide for NubiBilling

This guide provides the exact, production-ready steps to deploy NubiBilling (Laravel 11 backend with Multi-Industry Central Product Catalogue, Units, Variants, and Batch Tracking) to MilesWeb cPanel/DirectAdmin shared hosting.

---

## 1. Prerequisites on MilesWeb Shared Hosting

1. **PHP Version:** PHP 8.2 or 8.3 with the following extensions enabled in cPanel *Select PHP Version*:
   - `bcmath`
   - `ctype`
   - `curl`
   - `dom`
   - `fileinfo`
   - `json`
   - `mbstring`
   - `openssl`
   - `pcre`
   - `pdo_mysql`
   - `tokenizer`
   - `xml`
   - `zip`
2. **Database:** Create a MySQL database and user in cPanel *MySQL Databases*:
   - Database name: e.g. `cpaneluser_nubibilling`
   - Database user: e.g. `cpaneluser_nubiadmin`
   - Assign user with `ALL PRIVILEGES` to the database.

---

## 2. Directory Layout Architecture

In MilesWeb cPanel, web traffic is served from `public_html`.
To keep Laravel's sensitive code (`app`, `config`, `.env`, `vendor`, `database`) safe outside the webroot, use the standard shared-hosting structure:

```
/home/cpaneluser/
├── nubibilling_core/               <-- Laravel backend (NOT web-accessible)
│   ├── app/
│   ├── bootstrap/
│   ├── config/
│   ├── database/
│   ├── routes/
│   ├── storage/
│   ├── vendor/
│   ├── artisan
│   └── .env
└── public_html/                    <-- Webroot (Contains contents of public/)
    ├── index.php
    ├── .htaccess
    ├── favicon.ico
    └── robots.txt
```

### Alternative (Subdomain or Symbolic Link)
If your cPanel account supports SSH or terminal access:
```bash
ln -s /home/cpaneluser/nubibilling_core/public /home/cpaneluser/public_html
```

If symlinking is not allowed by the shared hosting policy, edit `/home/cpaneluser/public_html/index.php`:
```php
// Update the paths to point to nubibilling_core:
require __DIR__.'/../nubibilling_core/vendor/autoload.php';
$app = require_once __DIR__.'/../nubibilling_core/bootstrap/app.php';
```

---

## 3. Environment Configuration

1. Copy `.env.production.example` to `/home/cpaneluser/nubibilling_core/.env`.
2. Set the production variables:
   ```ini
   APP_NAME="NubiBilling"
   APP_ENV=production
   APP_KEY=base64:...
   APP_DEBUG=false
   APP_URL=https://your-domain.com

   DB_CONNECTION=mysql
   DB_HOST=127.0.0.1
   DB_PORT=3306
   DB_DATABASE=cpaneluser_nubibilling
   DB_USERNAME=cpaneluser_nubiadmin
   DB_PASSWORD=YourSecurePassword

   QUEUE_CONNECTION=database
   CACHE_STORE=file
   SESSION_DRIVER=file
   ```

---

## 4. Permissions Setup

From cPanel File Manager or SSH Terminal:
```bash
chmod -R 775 /home/cpaneluser/nubibilling_core/storage
chmod -R 775 /home/cpaneluser/nubibilling_core/bootstrap/cache
```

---

## 5. Additive Migrations and Caching

Run the following commands via cPanel Terminal (or SSH):
```bash
cd /home/cpaneluser/nubibilling_core

# Run additive migrations safely (preserves existing catalogue & transactions)
php artisan migrate --force

# Optimize configurations and routes for high speed
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan storage:link
```

---

## 6. Background Automation & Queues (cPanel Cron Job)

MilesWeb shared hosting does not run long-running daemons (like Supervisor).
Instead, configure a single cPanel Cron Job:

1. Open cPanel -> **Cron Jobs**.
2. Select Interval: **Once Per Minute** (`* * * * *`).
3. Enter Command:
   ```bash
   /usr/local/bin/php /home/cpaneluser/nubibilling_core/artisan schedule:run >> /dev/null 2>&1
   ```
   *(Note: Verify PHP CLI path using `which php` in cPanel Terminal).*

4. The scheduler automatically runs queue work via `queue:work --stop-when-empty` or scheduled reporting.

---

## 7. Client Connection Update

Once deployed:
1. Super Admin Dashboard & Flutter Mobile/POS apps connect to:
   `https://your-domain.com/api/v1`
2. Test the health endpoint:
   `curl https://your-domain.com/api/v1/health` or `curl https://your-domain.com/api/v1/super-admin/master-data/overview`
