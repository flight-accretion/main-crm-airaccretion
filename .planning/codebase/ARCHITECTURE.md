---
last_mapped_commit: 383b8e6166e4420536057e24720e3cc4c4ab7918
last_mapped_at: 2026-11-28
---
<!-- refreshed: 2026-11-28 -->
# Architecture

**Analysis Date:** 2026-11-28

## System Overview

```text
┌──────────────────────────────────────────────────────────────────────────┐
│                        Entry Points (HTTP / CLI / Queue)                  │
├─────────────────┬──────────────────────┬──────────────────┬──────────────┤
│ Blade web UI    │ Webhooks / API       │ Artisan + Cron   │ Queue workers │
│ `routes/web.php`│ `routes/api.php`     │ `routes/console.php` │ `app/Jobs/*` │
│ `routes/msg91-  │ `app/Http/Controllers│ `app/Console/Kernel` │ (database    │
│  webhooks.php`  │  /Api/*`             │ `app/Console/Commands│  driver)     │
└────────┬────────┴──────────┬───────────┴────────┬─────────┴──────┬───────┘
         │                   │                    │                │
         ▼                   ▼                    ▼                ▼
┌──────────────────────────────────────────────────────────────────────────┐
│  Controllers `app/Http/Controllers/*.php` (80 top-level + Api/, Hr/, Auth/)│
│  Middleware gates: `auth`, `active.user`, `role:*`, `verify.*`, webhook   │
│  token checks. Form/Request validation in `app/Http/Requests/`.           │
└────────┬─────────────────────────────────────────────────────────────────┘
         │ constructor-injected services
         ▼
┌──────────────────────────────────────────────────────────────────────────┐
│  Services `app/Services/**` (feature folders: Kpi, WhatsApp, Operations,  │
│  Attendance, GoogleChat, LeadChat, Review, Payments, Reports, Owner, ...) │
│  Exports `app/Exports/`, Imports `app/Imports/`, Mail `app/Mail/`         │
└────────┬─────────────────────────────────────────────────────────────────┘
         │ Eloquent
         ▼
┌──────────────────────────────────────────────────────────────────────────┐
│  Models `app/Models/*.php` (113 files) + observers `app/Observers/*.php`  │
│  Database: PostgreSQL by default (`config/database.php`), migrations in   │
│  `database/migrations/`                                                   │
└──────────────────────────────────────────────────────────────────────────┘
         │
         ▼
┌──────────────────────────────────────────────────────────────────────────┐
│  External systems: WhatCRM/WhatsApp, MSG91, Google (Chat, Drive, Gmail),  │
│  OpenAI-compatible AI clients, Airpoints, Skyrack, call-summary and IVR   │
│  providers (see INTEGRATIONS.md)                                          │
└──────────────────────────────────────────────────────────────────────────┘
```

## Pattern Overview

**Overall:** Layered Laravel 8 monolith. Server-rendered Blade admin UI with thin-to-medium controllers, a large `app/Services/` layer organised by business domain, Eloquent models with observers for side effects, and queued jobs / scheduled artisan commands for background work.

**Key Characteristics:**
- Single Laravel application (`laravel/framework ^8.75`, PHP `^8.2`) serving both the staff CRM UI and machine-to-machine endpoints. Confirmed in `composer.json`.
- Role-based access is the primary authorization model. Roles are stored on `UserType` (`app/Models/UserType.php`) and grouped into constant arrays (`ADMIN_ROLES`, `SALES_ROLES`, `ACCOUNTS_ROLES`, `OPERATIONS_ROLES`, `OWNER_ROLES`) that are consumed by the `role:` middleware alias.
- Business logic is concentrated in `app/Services/` (about 540 PHP files under `app/`, of which about 230 sit under `app/Services/`), but several controllers still hold large amounts of logic directly (see Anti-Patterns).
- Domain features are isolated by URL prefix in `routes/web.php` (for example `admin/kpi-management`, `admin/whatsapp`, `admin/operations`, `admin/attendance`) and by matching namespaced service folders.
- Background work uses the database queue (`config/queue.php`, default connection `QUEUE_CONNECTION`, which falls back to `sync` when unset) and `app/Console/Kernel.php` scheduled commands guarded by config flags.
- Inbound integrations are authenticated by dedicated middleware (`VerifyWhatCrmWebhook`, `VerifyLeadApiKey`, `VerifyCallSummaryWebhook`, `VerifyN8nAttendanceToken`, `VerifySkyrackToken`, `VerifyWebsiteLeadWebhook`, `VerifyWebsiteCatalogWebhook`, `VerifyOperationsWhatCrmWebhook`) in `app/Http/Middleware/`.

## Layers

**HTTP Routing:**
- Purpose: Map URLs to controllers, apply auth and role gates.
- Location: `routes/web.php` (2022 lines, about 500 route declarations), `routes/api.php`, `routes/msg91-webhooks.php`, `routes/channels.php`, `routes/console.php`.
- Contains: Route groups with `prefix`, `middleware`, and `name` (route names follow `admin.<area>.<action>`, for example `admin.owner.dashboard` in `routes/web.php`).
- Depends on: Controllers, middleware in `app/Http/Middleware/`.
- Used by: Browser sessions, external webhooks, n8n workflows.
- Registration: `app/Providers/RouteServiceProvider.php` loads `routes/web.php` inside the `web` group and `routes/api.php` inside the `api` group.

**Middleware / Authorization:**
- Purpose: Authentication, active-user enforcement, role checks, webhook signature/token checks, CSRF, cookie and proxy handling.
- Location: `app/Http/Middleware/` (`EnsureActiveUser.php`, `RoleMiddleware.php`, `Authenticate.php`, `RedirectIfAuthenticated.php`, plus the webhook verifiers listed above). Aliases registered in `app/Http/Kernel.php` (`role`, `verify.lead.key`, `active.user`, and others).
- Contains: `RoleMiddleware` resolves its arguments either as `App\Models\UserType` constant names (for example `ADMIN_ROLES`) or as literal role strings, and then checks `$user->userType->user_type` and `$user->authorizationRole()`.
- Depends on: `App\Models\UserType`, `User`.
- Used by: Every route group in `routes/web.php`.

**Controllers:**
- Purpose: Accept a request, validate, delegate to services or models, and return a view, redirect, JSON, or file download.
- Location: `app/Http/Controllers/` (80 top-level controllers), `app/Http/Controllers/Api/` (13 controllers for external webhooks and integrations), `app/Http/Controllers/Hr/` (HR dashboard and manual KPI), `app/Http/Controllers/Auth/GoogleLoginController.php`.
- Contains: Domain controllers named `<Domain><Purpose>Controller` such as `OwnerDashboardController`, `KpiDashboardController`, `OperationsFollowupController`, `WhatsAppAiAgentSettingController`.
- Depends on: Services (constructor injection), models, `app/Support/` helpers.
- Used by: Routes.

**Services:**
- Purpose: Business rules, aggregation, external API clients, and orchestration.
- Location: `app/Services/` with domain subfolders. File counts (PHP files) observed: `Kpi` 36, `WhatsApp` 19, `Operations` 22, `GoogleChat` 8, `Attendance` 6, `Ai` 6, `Review` 6, `Skyrack` 2, `Rides` 2, `Sales` 2, `LeadChat` 2, `Backup` 2, `Accounts` 1, `Auth` 1, `Hr` 1, `Owner` 1, `Payments` 1, `Reports` 1. Many services also sit flat at `app/Services/` root (for example `LeadAllocationService.php`, `LeadAiScoringService.php`, `TargetResolverService.php`, `SalesAmountCalculator.php`).
- Contains: Pure computation (`SalesAmountCalculator`, `ExtraServiceQuoteCalculator`), stateful workflows (`LeadTransferService`, `CustomerPaymentReversalService`), external clients (`WhatsAppOpenAiClient`, `LeadAiOpenAiClient`, `ViCpaasService`, `AirpointsIntegrationService`, `SkyrackLeadSyncService`), and dashboard data builders (`OwnerDashboardService`, `AccountsHomeService`, `OperationsHomeService`).
- Depends on: Models, `Illuminate\Support\Facades\*`, `Google\Client` (`google/apiclient`), Guzzle.
- Used by: Controllers, jobs, console commands.

**Models and Observers:**
- Purpose: Persistence and entity behaviour.
- Location: `app/Models/` (113 model files; `app/Models/Concerns/UsesUuidPrimaryKey.php` is the shared trait), `app/Observers/` (`LeadObserver`, `ClientObserver`, `LeadFollowupObserver`, `LeadRideObserver`, `LeadChatMessageObserver`).
- Registration: Observers are bound in `app/Providers/AppServiceProvider.php` (for example `Lead::observe(LeadObserver::class)`).
- Core entities: `Lead`, `LeadRide`, `LeadFollowup`, `LeadPayment`, `LeadVendorPayment`, `LeadRefund`, `Client`, `Invoice`, `InvoiceVersion`, `UserType`, `KpiMetric`, `KpiUserAssignment`, `LeadChatConversation`, `LeadChatMessage`, `Msg91WhatsAppCampaign`, `AttendanceRecord`, `IvrCallLog`.

**Jobs and Scheduling:**
- Purpose: Asynchronous and recurring work.
- Location: `app/Jobs/` (for example `ProcessWhatsAppAiReply.php`, `ProcessLeadAiScore.php`, `ProcessGoogleChatEvent.php`, `SendRideReminderNotification.php`, `SendBookingReminderNotification.php`, `SendVoucherNotification.php`, `DispatchMsg91CampaignRecipient.php`, `SyncMsg91SenderTemplates.php`, `Operations/SendOperationRideAlert.php`, `Review/*`).
- Scheduling: `app/Console/Kernel.php` registers commands such as `crm:scheduler-heartbeat` (every 5 minutes), `reminders:send-ride-reminders` (every 5 minutes), `airpoints:sync-products` (every 15 days), `sales:send-update` (03:30 and 13:30 UTC), and time-windowed booking and review reminders. Several are gated by `config/*.php` flags (`config/operations.php`, `config/services.php`, `config/cron.php`, `config/crm.php`).
- Console commands: 60+ files in `app/Console/Commands/` (for example `ProcessLeadAllocation.php`, `FetchEmailLeads.php`, `ProcessWhatsAppAiReplies.php`, `BackupCrm.php`, `VerifyCrmBackup.php`, `ProductionSafetyCheck.php`).

**Views:**
- Purpose: Server-rendered admin UI.
- Location: `resources/views/` with `layouts/app.blade.php`, `admin/layouts/` (`header.blade.php`, `footer.blade.php`, `partials/`), and feature folders under `admin/pages/` (for example `admin/pages/dashboards/owner-dashboard.blade.php`, `admin/pages/follow-ups/`), plus `admin/report/`, `admin/targets/`, `admin/whatsapp/`, `admin/kpi/`, `emails/`, `public/`.
- Assets: Laravel Mix (`webpack.mix.js`) compiles `resources/js/app.js` to `public/js` and `resources/sass/app.scss` to `public/css`. Hand-written admin CSS and JS also live directly in `public/assets/admin/`.

## Data Flow

### Primary Request Path (staff web UI)

1. Browser request hits `public/index.php`, then the `web` middleware group, then the route in `routes/web.php` (for example `/owner/dashboard` inside the `admin` group, `routes/web.php` line ~202).
2. Route middleware runs: `auth`, `active.user` (`app/Http/Middleware/EnsureActiveUser.php`), then `role:...` where declared (`app/Http/Middleware/RoleMiddleware.php`).
3. Controller method (`app/Http/Controllers/OwnerDashboardController.php::index`) receives injected services in its constructor (`OwnerDashboardService`, `SidebarPendingCounts`).
4. Service (`app/Services/Owner/OwnerDashboardService.php`) queries Eloquent models and returns arrays or collections. Some results are cached with `Cache::remember` (about 6 files in `app/` use this pattern; the cache driver defaults to `file`, `config/cache.php`).
5. Controller returns a Blade view (`resources/views/admin/pages/dashboards/owner-dashboard.blade.php`), or JSON for `*.data` endpoints, or an Excel/PDF download via `app/Exports/*` and `barryvdh/laravel-dompdf`.

### Inbound Webhook Path (for example WhatCRM / WhatsApp, website leads, call summaries)

1. Provider POSTs to a route in `routes/api.php` or `routes/msg91-webhooks.php` (the `api` group is prefixed `/api`).
2. A verifier middleware (`app/Http/Middleware/Verify*.php`) checks the shared secret or token.
3. An `app/Http/Controllers/Api/*Controller.php` hands the payload to a normaliser or ingestion service (for example `WhatCrmMessageNormalizer`, `WhatCrmMessageIngestionService`, `WebsiteCatalogProductSyncService`).
4. Work that can be slow is pushed to a job (for example `ProcessWhatsAppAiReply`, `ProcessGoogleChatEvent`) on the database queue.

### Scheduled / Background Path

1. System cron runs `php artisan schedule:run` (wired through `app/Console/Kernel.php`).
2. Scheduled artisan command (for example `reminders:send-ride-reminders`) calls a service or dispatches jobs.
3. Jobs run on workers consuming the `jobs` table (`config/queue.php`, `database` connection).

### Model Side Effects

1. Eloquent `saved`/`created`/`updated` events fire observers registered in `app/Providers/AppServiceProvider.php`.
2. Observers record audit trails or trigger follow-on services (for example `LeadObserver` with `LeadAuditTrail` and `ActivityAuditService`).

**State Management:**
- Server-side session state (`config/session.php`); no SPA state store.
- Application state lives in PostgreSQL (`config/database.php` default `pgsql`) and file cache.
- Feature flags are config-driven (`config/*.php`, `.env`), not database-driven, except where a model like `LeadAllocationSetting` or `AiModelProfile` stores runtime settings.

## Key Abstractions

**UserType and role groups:**
- Purpose: The authorization model for the CRM.
- Examples: `app/Models/UserType.php` (constants `ADMIN`, `SALES_MANAGER`, `SALES_EXECUTIVE`, `ACCOUNTS_MANAGER`, `ACCOUNTS_EXECUTIVE`, `OPERATIONS_MANAGER`, `OPERATIONS_EXECUTIVE`, `OWNER` and grouped arrays `ADMIN_ROLES`, `SALES_ROLES`, `ACCOUNTS_ROLES`, `OPERATIONS_ROLES`, `OWNER_ROLES`).
- Pattern: Route middleware uses the constant name as a string, for example `->middleware('role:ADMIN_ROLES,SALES_ROLES')` (see `routes/web.php` line ~1275 and ~1780).

**Lead lifecycle:**
- Purpose: The central business entity. A lead moves through status and allocation states, and has rides, payments, vendor payments, refunds and follow-ups.
- Examples: `app/Models/Lead.php`, `app/Services/LeadStatusTransitionService.php`, `app/Services/LeadAllocationService.php`, `app/Services/LeadTransferService.php`, `app/Observers/LeadObserver.php`.
- Pattern: Status changes go through a transition service rather than direct model updates.

**Service folders as bounded contexts:**
- Purpose: Group related logic per feature.
- Examples: `app/Services/Kpi/` (KPI scoring, outreach pools), `app/Services/WhatsApp/` (AI routing, state, visibility), `app/Services/Operations/` (operations dashboard, rescheduling, vendor follow-up), `app/Services/Attendance/` (shift policies, imports), `app/Services/GoogleChat/` (Chat events, identity mapping).
- Pattern: Namespaced `App\Services\<Domain>\...`. Use the matching folder when adding code for that domain.

**Traits:**
- `app/Models/Concerns/UsesUuidPrimaryKey.php`: UUID primary key for models that opt in.

**Support helpers:**
- `app/Support/` holds cross-cutting utilities: `PhoneNormalizer.php`, `SecretRedactor.php`, `SafeLogContext.php`, `CrmDebugLog.php`, `ValidationRules.php`, `LeadDetailAccess.php`, `NotificationRecipientGuard.php`, `RefundApproval.php`.
- `app/Helpers/helper.php` is autoloaded globally (`composer.json` `autoload.files`) and provides functions such as `getStatesByCountry`, `getCitiesByState`, `getRepresentativeIds`, `getDescendantRoleIds`, `extractPhoneWithoutCountryCode`.

## Entry Points

**Web application:**
- Location: `public/index.php` (standard Laravel front controller).
- Triggers: Browser HTTP requests (PHP-FPM; `Dockerfile` runs `php-fpm` on port 9000, nginx config in `nginx/default.conf`).
- Responsibilities: Boot the framework, dispatch to `routes/web.php`.

**Login:**
- Location: `routes/web.php` (`POST /` -> `UserController::login`, `/forgot-password`, `/reset-password`), `app/Http/Controllers/UserController.php`, Google sign-in through `app/Http/Controllers/Auth/GoogleLoginController.php`.

**API / webhook entry points:**
- Location: `routes/api.php` (lead API under `verify.lead.key`, Google Chat Pub/Sub, website lead and catalog webhooks, Skyrack, n8n attendance, WhatCRM and operations WhatCRM message endpoints, call summary), `routes/msg91-webhooks.php`.

**Console:**
- Location: `artisan`, `routes/console.php` (only a sample `inspire` command), `app/Console/Kernel.php` (schedule), `app/Console/Commands/*`.

**Queue workers:**
- Location: `config/queue.php` with `database` driver; jobs in `app/Jobs/`.

## Architectural Constraints

- **Threading:** PHP-FPM request model, one request per worker process. Concurrency for background work is provided by queue workers and `withoutOverlapping()` on scheduled commands.
- **Global state:** `app/Helpers/helper.php` functions are global. Cache and session state are file/DB based (`config/cache.php` default `file`, `config/session.php`). No module-level singletons were identified beyond Laravel container bindings in `app/Providers/AppServiceProvider.php`.
- **Circular imports:** Not assessed by static tooling. Services reference each other across folders (for example Lead and WhatsApp services), so avoid adding cross-folder dependencies that loop back.
- **Timezone:** Schedules and several reports are pinned to `Asia/Kolkata` (`app/Console/Kernel.php`), while some schedules use UTC times. Check the timezone in `config/app.php` and the individual schedule before adding time-based work.
- **Feature flags:** Many background jobs are disabled by default unless `config('...enabled')` is true. Confirm the flag in `config/*.php` before assuming a job runs in an environment.

## Anti-Patterns

### Oversized controllers with embedded business logic

**What happens:** `app/Http/Controllers/ClientController.php` (about 7450 lines), `app/Http/Controllers/RideController.php` (about 6280), `app/Http/Controllers/VoucherController.php` (about 4450), `app/Http/Controllers/ReportController.php` (about 2460), `app/Http/Controllers/InvoiceController.php` (about 2340), `app/Http/Controllers/VendorPaymentController.php` (about 2230), and `app/Http/Controllers/LeadChatController.php` (about 2190) contain query building, calculations and workflow steps inline.
**Why it's wrong:** Logic is hard to test in isolation, duplicates service code, and increases merge conflicts on shared files.
**Do this instead:** Put new calculations and workflows in the matching `app/Services/<Domain>/` folder and keep the controller to validation, authorisation and response shaping. Follow the pattern used by `app/Http/Controllers/OwnerDashboardController.php`, which injects `app/Services/Owner/OwnerDashboardService.php`.

### Uncommitted or parallel analysis scripts at repository root

**What happens:** The repository root contains many stray files with punctuation-only or code-fragment names (for example `[`, `addMinutes(3)`, `create(`, `get()`, `status`, `-p`), plus ad hoc scripts such as `tmp_get_now.php`, `tmp_popup_check.php`, `tmp_set_ride.php`, `test-imap.php`, and diff or log output files.
**Why it's wrong:** These files are not part of the application's autoloaded code and clutter navigation and reviews.
**Do this instead:** Keep throwaway scripts out of the root (use `tools/` or `/tmp`-style scratch locations outside the repo) and delete fragment-named files.

### Business rules duplicated across controllers and services

**What happens:** Sales and revenue calculations appear in more than one place, for example `app/Services/SalesAmountCalculator.php` alongside reporting code in `app/Services/Reports/ProfitLossSummaryService.php` and `app/Exports/ProfitLossReportExport.php`.
**Why it's wrong:** A change to one copy silently diverges from the others, which is already visible in the uncommitted changes touching these files.
**Do this instead:** Route all reports, exports and dashboards through one calculator method and add a test in `tests/Unit/` or `tests/Feature/` that asserts parity.

## Error Handling

**Strategy:** Laravel exception handler with custom handling in `app/Exceptions/Handler.php`. Domain-specific exception: `app/Exceptions/AiProviderException.php` for AI provider failures.

**Patterns:**
- Authorization failures in `RoleMiddleware` call `abort(403, 'Unauthorized.')`.
- Webhook verifiers return HTTP error responses on bad tokens before controller code runs.
- Long-running external calls are wrapped in service-level try/catch with logging through `app/Support/SafeLogContext.php` and `app/Support/SecretRedactor.php` to keep secrets out of logs.

## Cross-Cutting Concerns

**Logging:** Laravel logging (`config/logging.php`) with CRM-specific debug logging in `app/Support/CrmDebugLog.php`. Scheduled commands append output to `storage/logs/*.log` (for example `storage/logs/booking-reminders.log`).

**Validation:** Form Requests in `app/Http/Requests/` (`Api/`, `WhatsApp/`, `BulkLeadCancelRequest.php`) and inline `$request->validate` in controllers. Shared rules in `app/Support/ValidationRules.php`. Phone numbers are normalised with `app/Support/PhoneNormalizer.php` and `propaganistas/laravel-phone`.

**Authentication:** Session-based for the web UI (`auth` middleware, `config/auth.php`). Sanctum (`laravel/sanctum`, `config/sanctum.php`) is installed for API tokens. Google sign-in via Socialite and `google/apiclient`.

**Authorization:** Role-based through `RoleMiddleware` and `UserType` role groups. Record-level access is enforced in services and helpers such as `app/Support/LeadDetailAccess.php`, `app/Services/TargetAccessService.php`, and `getRepresentativeIds()` in `app/Helpers/helper.php`.

**Audit trail:** `app/Models/ActivityAudit.php`, `app/Services/ActivityAuditService.php`, `app/Models/LeadAuditTrail.php`, and `app/Models/FollowupDeletionAudit.php`.

---

*Architecture analysis: 2026-11-28*
