---
last_mapped_commit: 383b8e6166e4420536057e24720e3cc4c4ab7918
last_mapped_at: 2026-11-28
---
# Technology Stack

**Analysis Date:** 2026-11-28

## Languages

**Primary:**
- PHP `^8.2` (composer constraint in `composer.json`; local CLI is PHP 8.2.12) - all application code under `app/`, `config/`, `routes/`, `database/`, `tests/`

**Secondary:**
- JavaScript (ES modules / jQuery-era admin scripts, React 17 declared) - front-end assets under `resources/js/` and `public/assets/`
- Blade templates (HTML + PHP) - `resources/views/` (e.g. `resources/views/admin/pages/dashboards/owner-dashboard.blade.php`)
- SCSS/CSS - `resources/sass/` and `public/assets/admin/css/` (e.g. `public/assets/admin/css/crm/dashboards/owner-dashboard.css`)
- Shell/YAML - CI/CD in `.github/workflows/deploy.yml`, container build in `Dockerfile`

## Runtime

**Environment:**
- PHP 8.2 (`php:8.2-fpm-bookworm` base image in `Dockerfile`)
- Container PHP-FPM listens on port 9000; memory limit raised to `1024M` via `/usr/local/etc/php/conf.d/memory-limit.ini`
- PHP extensions installed in image: `pdo_mysql`, `pdo_pgsql`, `pgsql`, `mbstring`, `exif`, `pcntl`, `bcmath`, `gd` (freetype + jpeg), `zip`, `imap` (with kerberos/SSL)
- Web server: nginx (config in `nginx/default.conf` and `nginx/host-domain.conf`), fronting PHP-FPM
- Local development on Windows via XAMPP (`C:/xampp/htdocs/...`)

**Package Manager:**
- Composer 2 (copied from `composer:2` image in `Dockerfile`)
- Lockfile: present (`composer.lock`)
- npm: `package.json` present; no `package-lock.json` detected at root
- Node version pin: not detected (no `.nvmrc`)

## Frameworks

**Core:**
- Laravel Framework `8.x` (dev branch per `composer.lock`; constraint `^8.75`) - MVC app, routing, Eloquent, queues, scheduler
- Livewire `v2.12.8` - reactive components (`livewire/livewire`)
- Laravel Sanctum `v2.15.1` - API token auth (`routes/api.php` uses `auth:sanctum`)
- Laravel Socialite `v5.31.0` - Google OAuth login (`app/Http/Controllers/Auth/GoogleLoginController.php`)
- Laravel UI `v3.4.6` - auth scaffolding

**Testing:**
- PHPUnit `9.6.34` - config at `phpunit.xml`; tests in `tests/Feature/` and `tests/Unit/`
- Mockery `^1.4.4` and Faker `^1.9.1` (dev)
- Ignition `facade/ignition ^2.5` and Collision `^5.10` (dev error reporting)

**Build/Dev:**
- Laravel Mix `^6.0.6` (webpack wrapper) - configured in `webpack.mix.js`; scripts `dev`, `watch`, `prod` in `package.json`
- Sass `^1.32.11` + `sass-loader ^11.0.1`
- Laravel Sail `^1.0.1` (dev dependency, optional Docker dev env)
- Note: `vite.config.*` is not present; asset pipeline is Mix, not Vite

## Key Dependencies

**Critical:**
- `maatwebsite/excel` `3.1.69` - Excel/CSV import and export (e.g. `app/Exports/ProfitLossReportExport.php`)
- `barryvdh/laravel-dompdf` `v2.2.0` - PDF generation; config `config/dompdf.php`
- `setasign/fpdf` `1.9.0` and `setasign/fpdi` `v2.6.8` - low-level PDF creation and template import
- `google/apiclient` `v2.20.0` - Google APIs (Google Chat, Google Drive backup, OAuth)
- `guzzlehttp/guzzle` `7.15.5` - HTTP client used for all outbound API calls (WhatsApp, AI providers, SMS, CPaaS)
- `doctrine/dbal` `3.10.5` - schema introspection and column changes in migrations
- `propaganistas/laravel-phone` `4.4.5` - phone number validation and normalization
- `league/fractal` `0.20.2` - API response transformers
- `ramsey/uuid` `4.9.4` - UUID generation
- `fruitcake/laravel-cors` `^2.0` - CORS handling (`config/cors.php`)
- `laravel/tinker` `^2.5` - REPL

**Infrastructure:**
- Redis client support via Laravel's built-in phpredis/predis config (`config/database.php` `redis` block; `REDIS_CLIENT` env)
- IMAP extension (`imap` PHP ext) - used for email lead ingestion in `app/Services/EmailMailboxService.php`
- `gd`, `zip`, `mbstring`, `bcmath` - image, archive, string, and money arithmetic support

## Configuration

**Environment:**
- Loaded from `.env` at project root (file exists locally; contents not documented here). Template: `.env.example`.
- Production `.env` must exist on the server before deploy (checked by `.github/workflows/deploy.yml`).
- Key environment variables (names only, grouped):
  - App: `APP_NAME`, `APP_ENV`, `APP_URL`, `CRM_PUBLIC_URL`, `REVIEW_PUBLIC_URL*`
  - Database: `DB_CONNECTION` (default `pgsql`), `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, `DATABASE_URL`, `DB_SOCKET`, `DB_FOREIGN_KEYS`, `MYSQL_ATTR_SSL_CA`
  - Cache/session/queue: `CACHE_DRIVER` (default `file`), `SESSION_DRIVER` (default `file`), `QUEUE_CONNECTION` (default `sync`), `QUEUE_FAILED_DRIVER`, `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD`, `REDIS_DB`, `REDIS_CACHE_DB`, `REDIS_PREFIX`, `REDIS_URL`, `REDIS_CLUSTER`, `SQS_PREFIX`, `SQS_QUEUE`
  - Broadcasting: `BROADCAST_DRIVER` (default `null`), `PUSHER_APP_*`, `ABLY_KEY`
  - Mail: `MAIL_MAILER` (default `smtp`), `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_ENCRYPTION`, `MAIL_FROM_*`, `MAIL_EHLO_DOMAIN`, `MAIL_TIMEOUT`, `MAILGUN_*`, `POSTMARK_TOKEN`
  - Filesystem: `FILESYSTEM_DRIVER` (default `local`), `AWS_*`
  - Logging: `LOG_CHANNEL`, `LOG_LEVEL`, `LOG_SLACK_WEBHOOK_URL`, `PAPERTRAIL_URL`, `PAPERTRAIL_PORT`
  - Module-specific keys are listed under Integrations in `INTEGRATIONS.md`
- Config directory `config/` holds 26 files, including domain config such as `config/whatcrm.php`, `config/operations.php`, `config/crm.php`, `config/kpi.php`, `config/review.php`, `config/cron.php`, `config/call_summary.php`, `config/whatsapp_product_recommendations.php`, `config/crm_backup.php`
- Runtime settings are read via `env()`. Note: `env()` must not be called outside `config/` files when config is cached (Laravel 8 convention).

**Build:**
- `webpack.mix.js` - Mix asset build (input from `resources/`, output to `public/`)
- `Dockerfile` - production image; runs `composer install --no-dev --optimize-autoloader`
- `.dockerignore`, `.editorconfig`, `.styleci.yml` (StyleCI style checks), `.gitattributes`
- `artisan` - CLI entry (48 custom console commands under `app/Console/Commands/`)

**Default configured drivers (from `config/*.php`):**
- Database default: `pgsql`
- Cache default: `file`
- Queue default: `sync`; additional connections `database`, `redis`, `sqs`, and a `google-chat` queue (`config/queue.php`)
- Mail default: `smtp`
- Filesystem default: `local` (`s3` disk also configured)
- Broadcast default: `null` (`pusher`, `ably`, `redis`, `log` also configured)

## Platform Requirements

**Development:**
- PHP 8.2 with extensions: `pdo_mysql` or `pdo_pgsql`, `mbstring`, `gd`, `zip`, `bcmath`, `imap`, `exif`
- Composer 2
- Node.js + npm for Laravel Mix builds
- PostgreSQL (default) or MySQL; SQLite connection also defined
- Windows development via XAMPP is in use (paths under `C:/xampp/htdocs/`)

**Production:**
- Docker image built from `Dockerfile` and pushed to Docker Hub as `main-crm` (see `.github/workflows/deploy.yml`)
- Deployed to a VPS via SSH with `docker compose -f docker-compose.prod.yml` (compose file is referenced by the deploy workflow; not present in the repo root)
- Shared storage volume `app_storage` mounted at `storage`; public assets extracted from the image into the host's `app-code/public`
- PostgreSQL client `postgresql-client-16` installed in the image; PostgreSQL is the expected production database
- Memory limit: 1024M for PHP-FPM

---

*Stack analysis: 2026-11-28*
