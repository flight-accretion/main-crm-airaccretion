---
last_mapped_commit: 383b8e6166e4420536057e24720e3cc4c4ab7918
last_mapped_at: 2026-11-28
---
# Codebase Structure

**Analysis Date:** 2026-11-28

## Directory Layout

```
main-crm-airaccretion/
├── app/                    # Application code (PSR-4 root "App\")
│   ├── Console/            # Kernel.php (scheduler) + Commands/ (60+ artisan commands)
│   ├── Exceptions/         # Handler.php, AiProviderException.php
│   ├── Exports/            # Excel/PDF export classes (maatwebsite/excel, dompdf)
│   │   └── Concerns/
│   ├── Helpers/            # helper.php (global functions, autoloaded)
│   ├── Http/
│   │   ├── Controllers/    # 80 top-level controllers + Api/, Auth/, Hr/
│   │   ├── Middleware/     # role, active.user, webhook verifiers
│   │   ├── Requests/       # Form requests (Api/, WhatsApp/)
│   │   └── Kernel.php      # Middleware groups and aliases
│   ├── Imports/            # LeadsImport.php and other importers
│   ├── Jobs/               # Queued jobs (Operations/, Review/ subfolders)
│   ├── Mail/               # Mailables (booking, refund, voucher, reset password)
│   ├── Models/             # 113 Eloquent models; Concerns/ holds traits
│   ├── Observers/          # Lead, Client, LeadFollowup, LeadRide, LeadChatMessage
│   ├── Providers/          # AppServiceProvider (observers), RouteServiceProvider, etc.
│   ├── Services/           # Business logic; domain subfolders + flat root services
│   │   ├── Accounts/ Ai/ Attendance/ Auth/ Backup/ GoogleChat/ Hr/ Kpi/
│   │   ├── LeadChat/ Operations/ Owner/ Payments/ Reports/ Review/ Rides/
│   │   ├── Sales/ Skyrack/ WhatsApp/
│   │   └── *.php           # e.g. LeadAllocationService.php, TargetResolverService.php
│   └── Support/            # Cross-cutting helpers (phone, redaction, validation, access)
├── bootstrap/              # Framework bootstrap; cache/ holds compiled caches
├── config/                 # 25 config files (app, crm, kpi, operations, services, ...)
├── database/
│   ├── factories/          # Model factories
│   ├── migrations/         # ~194 migration files
│   └── seeders/            # Seeders; data/ holds seed data
├── docs/                   # Project docs; qa/ (phase QA reports), superpowers/ (plans, specs)
├── nginx/                  # default.conf, host-domain.conf for the container setup
├── public/                 # Web root: index.php, css/, js/, assets/, storage/, mix-manifest.json
│   └── assets/admin/       # Hand-written admin CSS/JS (e.g. css/crm/dashboards/)
├── resources/
│   ├── js/                 # app.js, bootstrap.js, components/ (React via laravel-mix)
│   ├── sass/               # app.scss, _variables.scss
│   ├── lang/en/            # Translation strings
│   └── views/
│       ├── layouts/        # app.blade.php
│       ├── admin/          # Admin UI
│       │   ├── layouts/    # header, footer, partials/
│       │   ├── pages/      # Feature pages (dashboards/, follow-ups/, leads/, operations/, ...)
│       │   ├── report/     # Reports (partials/)
│       │   ├── targets/ kpi/ whatsapp/ lead-chat/ attendance/ ...
│       │   └── account/ auth/ notification_master/
│       ├── emails/         # Mail templates
│       └── public/         # Public-facing pages
├── routes/
│   ├── web.php             # Main UI routes (~2000 lines, grouped by prefix)
│   ├── api.php             # Webhooks and integration endpoints
│   ├── msg91-webhooks.php  # MSG91 WhatsApp campaign webhook
│   ├── channels.php        # Broadcast channels
│   └── console.php         # Closure-based artisan commands
├── storage/                # Logs, framework cache, uploads (not source)
├── tests/
│   ├── Feature/            # HTTP and integration tests (Attendance/, GoogleChat/, Kpi/, Operations/, WhatsApp/)
│   ├── Unit/               # Unit tests
│   ├── Browser/            # Browser tests
│   ├── Fixtures/           # JSON/CSV fixtures per domain (attendance/, kpi/, vendors/, ...)
│   └── Support/            # Test helpers
├── tools/                  # Developer/utility scripts
├── vendor/                 # Composer dependencies (generated)
├── node_modules/           # npm dependencies (generated)
├── .planning/codebase/     # GSD codebase map documents (this folder)
├── .claude/                # Claude Code / GSD agent config, commands, hooks
├── .agents/ .codex/ .superpowers/  # Agent tooling config and SDD plans
├── artisan                 # CLI entry point
├── composer.json           # PHP dependencies (laravel/framework ^8.75)
├── package.json            # Front-end build tooling
├── webpack.mix.js          # Laravel Mix build
├── phpunit.xml             # Test configuration
├── Dockerfile              # php:8.2-fpm-bookworm image, exposes 9000
└── .env / .env.example     # Environment configuration (do not read or commit .env)
```

## Directory Purposes

**`app/Http/Controllers/`:**
- Purpose: Request handlers. One controller per screen or feature area.
- Contains: `*Controller.php`. Subfolders `Api/` (external webhook endpoints), `Auth/` (Google login), `Hr/` (HR dashboard, manual KPI submissions).
- Key files: `OwnerDashboardController.php`, `DashboardController.php`, `ReportController.php`, `KpiDashboardController.php`, `OperationsDashboardController.php`, `LeadChatController.php`, `UserController.php` (login and password reset).

**`app/Services/`:**
- Purpose: Business logic. Use the domain subfolder when one fits; otherwise add a flat service.
- Key subfolders: `Kpi/` (36 files, the largest), `WhatsApp/` (19), `Operations/` (22), `GoogleChat/` (8), `Attendance/`, `Ai/`, `Review/`.
- Key root files: `LeadAllocationService.php`, `LeadStatusTransitionService.php`, `LeadAiScoringService.php`, `TargetResolverService.php`, `SalesAmountCalculator.php`, `SidebarPendingCounts.php`.

**`app/Models/`:**
- Purpose: Eloquent models, one per table. Naming follows the table entity in singular StudlyCase.
- Key files: `Lead.php`, `LeadRide.php`, `LeadPayment.php`, `Client.php`, `Invoice.php`, `UserType.php`, `KpiMetric.php`, `LeadChatMessage.php`, `Msg91WhatsAppCampaign.php`, `AttendanceRecord.php`.

**`app/Jobs/`:**
- Purpose: Queued work.
- Key files: `ProcessWhatsAppAiReply.php`, `ProcessLeadAiScore.php`, `ProcessGoogleChatEvent.php`, `SendRideReminderNotification.php`, `SendVoucherNotification.php`. Subfolders `Operations/` and `Review/`.

**`app/Console/Commands/`:**
- Purpose: Artisan commands run by cron or manually.
- Naming: Kebab-case signatures (for example `reminders:send-ride-reminders`) in class names such as `SendRideReminders.php`. Scheduled ones are referenced in `app/Console/Kernel.php`.

**`app/Support/`:**
- Purpose: Small framework-agnostic helpers used across controllers, services and jobs.
- Key files: `PhoneNormalizer.php`, `SecretRedactor.php`, `SafeLogContext.php`, `ValidationRules.php`, `LeadDetailAccess.php`.

**`app/Exports/` and `app/Imports/`:**
- Purpose: Spreadsheet and PDF exports and imports.
- Key files: `ProfitLossReportExport.php`, `SalesReportExport.php`, `KPIReportExport.php`, `OperationsWorkExport.php`, `PaymentReportExport.php`, `VendorPaymentsExport.php`, `LeadsImport.php`.

**`resources/views/admin/pages/`:**
- Purpose: Page templates grouped by feature.
- Key folders: `dashboards/` (for example `owner-dashboard.blade.php`, `owner-product-sales.blade.php`), `follow-ups/`, `leads/`, `rides/`, `operations/`, `payments/`, `vendors/`, `vouchers/`, `whatsapp/`, `kpi/`, `hr/`, `ivr/`, `lead-chat/`, `lead-tracking/`.

**`resources/views/admin/report/partials/`:**
- Purpose: Shared report partials (for example `profit_loss_redesign.blade.php`).

**`public/assets/admin/`:**
- Purpose: Hand-maintained CSS and JS for admin pages, organised by feature under `css/crm/` (for example `css/crm/dashboards/owner-dashboard.css`).
- Note: Compiled Mix output goes to `public/css/` and `public/js/` with `mix-manifest.json`. Do not edit compiled files there.

**`database/migrations/`:**
- Purpose: Schema history. Add new migrations here with timestamped names.
- Generated: No (hand-written). Committed: Yes.

**`tests/`:**
- Purpose: PHPUnit suites. Feature tests mirror the domain folders in `app/Services/` where applicable.
- Naming: `*Test.php`, for example `tests/Feature/OwnerDashboardTest.php`, `tests/Unit/InvoiceCancelledAndAdjustedExportsTest.php`.

**`docs/`:**
- Purpose: Project documentation and QA evidence. `docs/qa/<phase>/` holds release audit and verification records. `docs/superpowers/plans` and `docs/superpowers/specs` hold design specs.

**`storage/` and `bootstrap/cache/`:**
- Purpose: Runtime writes (logs, sessions if file-based, compiled views, framework cache). Generated: Yes. Committed: No.

**`.planning/`:**
- Purpose: GSD planning artefacts. `.planning/codebase/` holds these maps.

**`.claude/`:**
- Purpose: Claude Code configuration, GSD agents, commands, hooks and scripts. Currently untracked by git.

## Key File Locations

**Entry Points:**
- `public/index.php`: HTTP front controller.
- `artisan`: CLI entry point.
- `routes/web.php`: Admin UI routes.
- `routes/api.php`: Integration and webhook routes.
- `app/Console/Kernel.php`: Scheduler.
- `app/Providers/RouteServiceProvider.php`: Route file registration.

**Configuration:**
- `config/app.php`, `config/auth.php`, `config/database.php`, `config/queue.php`, `config/cache.php`, `config/session.php`: Core framework config.
- `config/crm.php`, `config/kpi.php`, `config/operations.php`, `config/operations_whatcrm.php`, `config/whatcrm.php`, `config/review.php`, `config/cron.php`, `config/services.php`: Domain config.
- `.env.example`: Template for environment variables. Do not read `.env` for documentation purposes.

**Core Logic:**
- `app/Services/`: Domain business logic.
- `app/Models/`: Data model.
- `app/Http/Middleware/RoleMiddleware.php`: Role gate.
- `app/Models/UserType.php`: Role constants and groups.

**Testing:**
- `tests/Feature/`, `tests/Unit/`, `tests/Browser/`, `tests/Fixtures/`, `phpunit.xml`.

## Naming Conventions

**Files:**
- Controllers: `<Domain><Purpose>Controller.php` in StudlyCase, for example `OperationsFollowupController.php`.
- Services: `<Domain><Purpose>Service.php`, for example `WhatCrmAssignmentWebhookService.php`. Calculators end in `Calculator.php`, resolvers in `Resolver.php`, builders in `Builder.php`.
- Models: Singular StudlyCase matching the table, for example `LeadPaymentDetail.php`.
- Jobs: Verb-first, for example `ProcessLeadAiScore.php`, `SendVoucherNotification.php`.
- Exports: `<Domain>ReportExport.php` or `<Domain>Export.php`.
- Blade views: kebab-case, for example `owner-product-sales.blade.php`, `add-follow-up.blade.php`. Report partials use snake_case in some places (`profit_loss_redesign.blade.php`); follow the nearest sibling file.
- Tests: `<Subject>Test.php`.

**Directories:**
- Service and model domains: StudlyCase under `app/Services/` (for example `Kpi`, `WhatsApp`).
- View folders: kebab-case under `resources/views/admin/` (for example `follow-ups`, `lead-chat`, `sales-executive-management`), though some older folders are snake_case (`notification_master`).
- Route prefixes: kebab-case with `admin/` root, for example `admin/kpi-management`, `admin/operations-whatsapp`.
- Route names: dot-separated `admin.<area>.<action>`, for example `admin.owner.dashboard`, `admin.owner.sales-by-product.data`.

## Where to Add New Code

**New Admin Feature (screen + logic):**
- Routes: Add a `Route::prefix('admin/<feature>')->group(...)` block in `routes/web.php` inside the authenticated `auth`/`active.user` group. Apply `role:` middleware with a `UserType` group constant such as `ADMIN_ROLES`.
- Controller: `app/Http/Controllers/<Feature>Controller.php`.
- Business logic: `app/Services/<Domain>/<Feature>Service.php` (create the domain folder if none fits).
- View: `resources/views/admin/pages/<feature>/index.blade.php` with partials in the same folder.
- Styles: `public/assets/admin/css/crm/<feature>/<page>.css` (follow `css/crm/dashboards/`).
- Tests: `tests/Feature/<Feature>Test.php`, or `tests/Feature/<Domain>/` to match existing folders.

**New Background Job:**
- Job: `app/Jobs/<Verb><Thing>.php` (or the matching subfolder `app/Jobs/Operations/` or `app/Jobs/Review/`).
- Scheduling: Add an artisan command in `app/Console/Commands/` and register it in `app/Console/Kernel.php` with `->withoutOverlapping()`. Gate it with a `config/*.php` flag when it talks to external systems.

**New Webhook or External Endpoint:**
- Route: `routes/api.php` (or `routes/msg91-webhooks.php` for MSG91).
- Verifier: `app/Http/Middleware/Verify<Provider>*.php`, registered in `app/Http/Kernel.php`.
- Controller: `app/Http/Controllers/Api/<Provider><Purpose>Controller.php`.
- Config: Secrets go in `.env` and are read via `config/services.php`. Never hardcode.

**New Model:**
- Model: `app/Models/<Name>.php`. Use the `UsesUuidPrimaryKey` trait from `app/Models/Concerns/` if the table uses UUIDs.
- Migration: `database/migrations/<timestamp>_create_<table>_table.php`.
- Factory: `database/factories/<Name>Factory.php`.
- Observer (if side effects): `app/Observers/<Name>Observer.php`, registered in `app/Providers/AppServiceProvider.php`.

**New Export:**
- Class: `app/Exports/<Name>Export.php`. Shared concerns go in `app/Exports/Concerns/`.

**Utilities:**
- Cross-cutting helpers: `app/Support/<Name>.php`.
- Global functions: `app/Helpers/helper.php` (keep this small).
- Developer scripts: `tools/`, not the repository root.

## Special Directories

**`vendor/`:**
- Purpose: Composer dependencies.
- Generated: Yes (`composer install`).
- Committed: No.

**`node_modules/`:**
- Purpose: npm packages for Laravel Mix.
- Generated: Yes.
- Committed: No.

**`public/css/`, `public/js/`, `public/mix-manifest.json`:**
- Purpose: Mix build output from `resources/sass` and `resources/js`.
- Generated: Yes.
- Committed: Yes (compiled assets are served directly).

**`storage/`:**
- Purpose: Logs (`storage/logs/`), framework cache, uploaded files.
- Generated: Yes.
- Committed: No (only the `.gitignore`d skeleton).

**Repository root stray files:**
- Purpose: None. These are accidental artefacts (for example files named `[`, `get()`, `status`, `-p`, `false`, `'sqlite'`, and diff or log outputs such as `vendor_diff.txt`, `report_diff.txt`, `qa-failures.xml`, `skipped-tests.log`, `.phpunit.result.cache`).
- Generated: Mostly yes.
- Committed: Should not be. Remove or add to `.gitignore` and keep them out of new work.

---

*Structure analysis: 2026-11-28*
