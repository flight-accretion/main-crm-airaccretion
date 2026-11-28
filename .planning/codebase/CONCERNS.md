---
last_mapped_commit: 383b8e6166e4420536057e24720e3cc4c4ab7918
last_mapped_at: 2026-11-28
---
# Codebase Concerns

**Analysis Date:** 2026-11-28

## Tech Debt

**Oversized controllers and services:**
- Issue: Business logic and HTTP handling are concentrated in a handful of very large files. Fourteen controllers exceed 1,000 lines. The largest are `app/Http/Controllers/ClientController.php` (~7,450 lines), `app/Http/Controllers/RideController.php` (~6,280), `app/Http/Controllers/VoucherController.php` (~4,455), `app/Services/BookingConfirmationEmailService.php` (~3,420), `app/Services/CallSummaryIntegrationService.php` (~3,360), `app/Http/Controllers/ReportController.php` (~2,460), and `app/Http/Controllers/InvoiceController.php` (~2,340).
- Files: `app/Http/Controllers/ClientController.php`, `app/Http/Controllers/RideController.php`, `app/Http/Controllers/VoucherController.php`, `app/Services/BookingConfirmationEmailService.php`, `app/Services/CallSummaryIntegrationService.php`
- Impact: Changes are hard to review and test in isolation. Duplicated query logic is likely (the same `LOWER(product) LIKE '%call not connected%'` filter is repeated in `ClientController.php`, `LeadApiController.php`, and others). Regressions in one feature are easy to introduce in another.
- Fix approach: Extract query scopes and filter objects (for example, a shared "call not connected / no requirement" scope on the lead/service models). Move report and dashboard query building into the existing `app/Services/` layer. Split `ClientController` by resource (client CRUD, client search, client payments, client files).

**Duplicated report and export logic:**
- Issue: The same "latest follow-up per lead" subquery (`select('lead_id')->selectRaw('MAX(created_at) AS latest_created_at')`) is copied across exports and controllers. Examples: `app/Exports/StreamsLeadGroups` concern, `app/Exports/PaymentReportExport.php`, `app/Exports/SalesReportExport.php`, `app/Http/Controllers/ReportController.php`, and `app/Http/Controllers/PaymentReviewController.php`.
- Files: `app/Exports/PaymentReportExport.php`, `app/Exports/SalesReportExport.php`, `app/Exports/Concerns/StreamsLeadGroups.php`, `app/Http/Controllers/ReportController.php`, `app/Http/Controllers/PaymentReviewController.php`
- Impact: Report figures can drift between the on-screen view and the export when one copy is edited and the others are not. Working-tree changes at the time of analysis touched several of these files together (`ProfitLossReportExport.php`, `ProfitLossSummaryService.php`, `ReportController.php`, `SalesAmountCalculator.php`), which is an example of the risk.
- Fix approach: Put the latest-row logic in one query builder (for example, `app/Services/Reports/`) and have both the view and the export call it. Add a test that asserts the on-screen total equals the exported total.

**Raw SQL embedded in query builders:**
- Issue: `whereRaw`, `selectRaw`, and `DB::raw` appear in many places with string interpolation in some cases (`ClientController.php` around line 4832 and 7384 build expressions from `$digitStripExpr` and `$expression`). Most use bindings correctly, but the pattern makes review error-prone.
- Files: `app/Http/Controllers/ClientController.php`, `app/Http/Controllers/RideController.php`, `app/Http/Controllers/DashboardController.php`, `app/Http/Controllers/OperationsVendorFollowupController.php` (line ~423 builds the operator from a variable)
- Impact: Any future caller that passes user input into `$operator`, `$expression`, or `$digitStripExpr` creates SQL injection. The current callers appear to pass constants, but this is not enforced.
- Fix approach: Whitelist operators and expression fragments with explicit `match` arms. Keep user values only in bindings.

**Database-specific SQL tied to PostgreSQL:**
- Issue: Several queries use PostgreSQL-only syntax: `EXTRACT(HOUR FROM from_date)` in `app/Http/Controllers/RideController.php` (lines ~898-906, ~1199-1202), `CAST(lead_id AS TEXT)` in `OperationsVendorFollowupController.php`, and `service_ids::text` commented in `DashboardController.php`. Tests named `Wave1QueuePostgresAcceptanceTest` exist and are skipped in the local run.
- Files: `app/Http/Controllers/RideController.php`, `app/Http/Controllers/OperationsVendorFollowupController.php`, `tests/Feature/Wave1QueuePostgresAcceptanceTest.php`
- Impact: The app cannot be exercised against SQLite or MySQL test databases for these paths. Local test runs skip coverage on exactly the queries most likely to break.
- Fix approach: Document the supported database in one place (`config/database.php` default and `.env.example`) and run the Postgres-backed tests in CI.

**Stray files in the repository root:**
- Issue: The repository root contains dozens of zero-byte or mis-named files created by unquoted shell redirects or copy-pasted code, for example `!empty(config('services.google_drive_backup.client_id'))`, `addMinutes(3)`, `client()`, `[`, `-p`, `false`, `sqlite`, `status`, `an migrate:status`, and `whereDate('last_response_at'`. Other scratch files sit beside them: `tmp_get_now.php`, `tmp_popup_check.php`, `tmp_set_ride.php`, `test-imap.php`, `qa-failures.xml`, `skipped-tests.log`, `wave1-local.patch`, `group1-wave1-review.diff`, `*_diff.txt`, `local-packages.txt`, `booking_reminder_log_extract.txt`.
- Files: repository root (for example `/!empty(config(...))`, `/[`, `/-p`, `/tmp_set_ride.php`, `/qa-failures.xml`, `/skipped-tests.log`)
- Impact: Clutter hides real project files, and `tmp_*.php` scripts may execute database writes if run by mistake (`tmp_set_ride.php`). Some of these files may be committed.
- Fix approach: Delete the zero-byte artifacts and move the diagnostics into `storage/` or `docs/qa/`. Add a `.gitignore` rule for `tmp_*.php`, `*.diff`, `*.patch`, and `*_diff*.txt`. Remove `test-imap.php` from the web-reachable root if it is not needed.

**Legacy and backup code kept in the tree:**
- Issue: `app/Services/Operations/RefundSummaryService.backup.txt` sits beside live service code. `public/assets/admin/iconfonts/boxicons/iconjar/boxicons.iconjar.zip` is a binary inside the public web root.
- Files: `app/Services/Operations/RefundSummaryService.backup.txt`, `public/assets/admin/iconfonts/boxicons/iconjar/boxicons.iconjar.zip`
- Impact: Confusing for maintainers. The zip is downloadable by anyone who knows the URL.
- Fix approach: Delete the backup file (version control already holds history). Move the zip out of `public/`.

## Security Considerations

**Hardcoded database password default:**
- Risk: `config/database.php` (the MySQL connection block, around line 73) falls back to a literal password when `DB_PASSWORD` is unset. The committed default is a real-looking credential, so any deployment that forgets to set the variable connects with it, and the value is visible to anyone with repository access.
- Files: `config/database.php` (key `DB_PASSWORD`; the value is intentionally not reproduced here)
- Current mitigation: `.env` is listed in `.gitignore`, and only `.env.example` is tracked. The `.env` file exists locally but is not tracked.
- Recommendations: Change the fallback to `null` or an empty string. Rotate the password that appears in the default, since it is already in git history. Have `ProductionSafetyCheck` (`app/Console/Commands/ProductionSafetyCheck.php`) fail when the default is in use.

**TLS certificate verification disabled for outbound API calls:**
- Risk: `app/Http/Controllers/SendMessageController.php` sets `CURLOPT_SSL_VERIFYPEER => 0` and `CURLOPT_SSL_VERIFYHOST => 0` in about ten cURL calls (for example, around lines 87, 194, 261, 356, 573, 650, 690, 804, 843). A man-in-the-middle can read or alter messages and the Basic-auth token sent to the messaging provider. One call (around line 449) does verify, which shows the bypass is not deliberate for all endpoints.
- Files: `app/Http/Controllers/SendMessageController.php`
- Current mitigation: None in code. The `Authorization: Basic` header carries a provider token.
- Recommendations: Remove the `0` overrides and use the Guzzle client or `Http::` facade, which verifies by default. If a self-signed endpoint must be supported, set a CA bundle path through config rather than disabling verification.

**Refund and payment proofs stored on the public disk:**
- Risk: Refund proof uploads are written to `Storage::disk('public')` in `app/Http/Controllers/CustomerRefundTwoStepController.php`, `app/Http/Controllers/OperationsVendorRefundController.php`, `app/Http/Controllers/FollowupFileController.php`, and `app/Http/Controllers/ClientController.php`. Financial documents on the public disk are reachable by URL if the path is guessed or leaked.
- Files: `app/Http/Controllers/CustomerRefundTwoStepController.php`, `app/Http/Controllers/FollowupFileController.php`, `app/Console/Commands/MigrateRefundProofsToPrivate.php`
- Current mitigation: `MigrateRefundProofsToPrivate` exists, which indicates the team already intends to move these files to a private disk. It is not clear that the migration has been run everywhere.
- Recommendations: Complete the migration to a private disk and serve files through an authorized controller route that checks permissions.

**Heavy reliance on route-level authorization with no policies:**
- Risk: Only 17 `Gate::`/`can(` checks exist across `app/Http/Controllers`, while about 80 controllers exist. Many controllers (for example `AccountProfileController.php`, `AiAgentController.php`, `AttendanceImportController.php`, `BulkLeadCancelController.php`, `CustomerPaymentReversalController.php`, `KpiManagementController.php`, `Msg91WhatsAppAdminController.php`) do not contain `authorize`, `can(`, or per-action middleware. Access depends on the role middleware in `routes/web.php`. Bulk cancel and payment reversal are high-impact actions.
- Files: `app/Http/Controllers/BulkLeadCancelController.php`, `app/Http/Controllers/CustomerPaymentReversalController.php`, `app/Http/Controllers/AccountProfileController.php`, `app/Http/Middleware/RoleMiddleware.php`, `routes/web.php`
- Current mitigation: `RoleMiddleware` and `EnsureActiveUser` middleware on routes.
- Recommendations: Audit each high-impact route group in `routes/web.php`. Add policy checks for destructive or financial actions (cancel, reverse, refund, bulk update) so that a route-group change cannot silently expose them.

**Webhook authentication is inconsistent:**
- Risk: Inbound webhooks use different schemes. `VerifyLeadApiKey` uses `hash_equals` against `services.lead_api.key`. `VerifyWhatCrmWebhook`, `VerifySkyrackToken`, and `VerifyN8nAttendanceToken` each read a token from config and compare it. `VerifyN8nAttendanceToken` and `VerifyWebsiteLeadWebhook` both fall back to a config value and return success when it is empty in some paths. The `Msg91WhatsAppWebhookController` and `CallSummary` webhooks depend on `VerifyCallSummaryWebhook`. Each middleware needs its own review.
- Files: `app/Http/Middleware/VerifyLeadApiKey.php`, `app/Http/Middleware/VerifyN8nAttendanceToken.php`, `app/Http/Middleware/VerifyWhatCrmWebhook.php`, `app/Http/Middleware/VerifySkyrackToken.php`, `app/Http/Middleware/VerifyWebsiteLeadWebhook.php`, `app/Http/Middleware/VerifyCallSummaryWebhook.php`, `routes/msg91-webhooks.php`
- Current mitigation: Constant-time comparison (`hash_equals`) in most middleware. Cache-based idempotency in `app/Http/Controllers/Api/WebsiteLeadWebhookController.php` (line ~139).
- Recommendations: Make each middleware fail closed when its secret is empty (`VerifySkyrackToken` already does this; confirm the others do). Where providers support HMAC signatures (Msg91, Google Chat via `GoogleChatPushVerifier`), prefer signature verification over static tokens.

**Debug mode and production guard:**
- Risk: `.env.example` ships with `APP_DEBUG=true`. `config/app.php` defaults `debug` to `false`, which is correct, but a copied `.env` with debug on exposes stack traces and environment values.
- Files: `.env.example`, `config/app.php`, `app/Console/Commands/ProductionSafetyCheck.php`
- Current mitigation: `ProductionSafetyCheck` checks `APP_DEBUG` in production.
- Recommendations: Set `APP_DEBUG=false` in `.env.example` and make the production check run in the deploy script (`Dockerfile`, `.github/`).

**Secrets read from config defaults in mail and queue:**
- Risk: `config/mail.php` and `config/queue.php` use host and address defaults pointing at real company domains and a placeholder AWS account. `config/queue.php` default `SQS_PREFIX` contains `your-account-id`, so an unset variable produces broken queue URLs instead of a clear failure.
- Files: `config/mail.php`, `config/queue.php`
- Current mitigation: Values are overridable via `.env`.
- Recommendations: Remove production-looking defaults and fail fast when required variables are missing.

## Known Bugs

**Test suite reports skipped and unverified paths:**
- Symptoms: The most recent local PHPUnit run in `skipped-tests.log` reports 75 skipped tests out of 904 executed. The skipped tests include `Tests\Feature\Wave1QueuePostgresAcceptanceTest` cases (for example, `test_due_today_matches_all_linked_pages_and_vendor_subset`), which cover report and queue logic.
- Files: `skipped-tests.log`, `tests/Feature/Wave1QueuePostgresAcceptanceTest.php`, `phpunit.xml`
- Trigger: Run `php artisan test` without a PostgreSQL connection configured.
- Workaround: Run the Postgres-backed tests against a PostgreSQL database in CI or locally.

**Failure log committed to the repository root:**
- Symptoms: `qa-failures.xml` (about 85 KB) and `phpunit.result.cache` (about 240 KB) sit in the root. These record failures from a past run and do not reflect the current state.
- Files: `qa-failures.xml`, `.phpunit.result.cache`
- Trigger: Opening the file gives stale results.
- Workaround: Delete them and regenerate with a fresh run.

**Commented-out logic left in active code:**
- Symptoms: `ClientController.php` (lines ~1709-1721) and `DashboardController.php` (line ~676) keep commented-out `whereRaw` filters for "call not connected", which means the filter was changed in one place and not the other.
- Files: `app/Http/Controllers/ClientController.php`, `app/Http/Controllers/DashboardController.php`
- Trigger: Editing the filter logic and missing the commented copy.
- Workaround: Read the active version (uncommented) before editing.

## Performance Bottlenecks

**Large dashboard and report aggregations:**
- Problem: Owner, KPI, and operations dashboards compute many aggregates per request. Examples: `app/Services/Owner/OwnerDashboardService.php` (~1,400 lines), `app/Services/Kpi/KpiDashboardService.php` (~1,060 lines), `app/Http/Controllers/DashboardController.php` (~1,790 lines), and `app/Http/Controllers/ReportController.php` (~2,460 lines).
- Files: `app/Services/Owner/OwnerDashboardService.php`, `app/Services/Kpi/KpiDashboardService.php`, `app/Http/Controllers/DashboardController.php`, `app/Http/Controllers/ReportController.php`
- Cause: Correlated subqueries (`ROW_NUMBER() OVER (PARTITION BY lead_id ...)` at `ReportController.php` line ~2052, `COALESCE((SELECT status FROM lead_followups ...))` at `Hr/HrDashboardController.php` line ~77) are evaluated per row. Dashboards are not visibly cached per user or per date range.
- Improvement path: Cache aggregate results keyed by date range and role (the app already uses `Cache::` in 17 files). Precompute latest-followup per lead in a materialized view or a summary table refreshed by a scheduled command.

**Exports loaded and streamed by lead:**
- Problem: Several exports use `StreamsLeadGroups` to iterate leads, with a `MAX(created_at)` subquery per group.
- Files: `app/Exports/Concerns/StreamsLeadGroups.php`, `app/Exports/PaymentReportExport.php`, `app/Exports/SalesReportExport.php`
- Cause: The grouping subquery runs once per export and joins back to the main table.
- Improvement path: Index `lead_followups(lead_id, created_at)` and verify with `EXPLAIN` on production-sized data.

**Synchronous external calls inside request handlers:**
- Problem: `SendMessageController.php` (1,293 lines) performs blocking cURL calls to messaging providers inside HTTP requests, with a 30-second timeout (`CURLOPT_TIMEOUT => 30`). `WhatsAppAiReplyService.php` and `CallSummaryIntegrationService.php` also call external services during processing.
- Files: `app/Http/Controllers/SendMessageController.php`, `app/Services/WhatsAppAiReplyService.php`, `app/Services/CallSummaryIntegrationService.php`
- Cause: No queue dispatch for these calls in the request path.
- Improvement path: Dispatch the provider calls to queued jobs (queue config exists in `config/queue.php`) and return immediately.

**Backup command runs inline:**
- Problem: `app/Console/Commands/BackupCrm.php` (~1,380 lines) builds archives, encrypts them, and uploads to Google Drive in one process.
- Files: `app/Console/Commands/BackupCrm.php`, `config/crm_backup.php`
- Cause: Single-process design with no chunking visible in the first pass.
- Improvement path: Split into stages (dump, archive, upload) with separate job steps and resumable state. A `storage/framework/crm-backup.lock` file already guards concurrent runs; confirm it is released on crash.

## Fragile Areas

**Financial calculations spread across services:**
- Files: `app/Services/SalesAmountCalculator.php`, `app/Services/Reports/ProfitLossSummaryService.php`, `app/Services/Accounts/AccountsHomeService.php`, `app/Services/Owner/OwnerDashboardService.php`, `app/Exports/ProfitLossReportExport.php`
- Why fragile: Sales, profit and loss, accounts, and owner dashboard figures are each computed in their own service. The working tree at the time of analysis had uncommitted edits to all five, so the figures may not agree with each other.
- Safe modification: Change one calculator at a time and compare the output against a fixed date range before and after. Add cross-report assertions in `tests/Feature/OwnerDashboardTest.php` and `tests/Unit/InvoiceCancelledAndAdjustedExportsTest.php`.
- Test coverage: Tests exist for the owner dashboard and invoice exports but not for the profit and loss export.

**Owner dashboard view and route pair:**
- Files: `app/Http/Controllers/OwnerDashboardController.php`, `app/Services/Owner/OwnerDashboardService.php`, `resources/views/admin/pages/dashboards/owner-dashboard.blade.php`, `resources/views/admin/pages/dashboards/owner-product-sales.blade.php`, `public/assets/admin/css/crm/dashboards/owner-dashboard.css`, `routes/web.php`
- Why fragile: A new product-sales view (`owner-product-sales.blade.php`) is untracked and sits beside a heavily edited dashboard view. Route additions in `routes/web.php` are not yet committed.
- Safe modification: Commit the view and route together. Check the owner dashboard test after any change to `OwnerDashboardService`.
- Test coverage: `tests/Feature/OwnerDashboardTest.php` is modified and uncommitted.

**Global helper file loaded by Composer:**
- Files: `app/Helpers/helper.php` (registered under `autoload.files` in `composer.json`)
- Why fragile: Every request loads this file, so any global function name collision or side effect affects the whole app.
- Safe modification: Add new helpers in a dedicated class under `app/Support/`. Do not add stateful code to `helper.php`.
- Test coverage: Not applicable.

**Global route file size:**
- Files: `routes/web.php` (~2,020 lines, ~500 `Route::` declarations)
- Why fragile: Route ordering and middleware groups are hard to verify by reading. A misplaced `middleware` group can expose or block an endpoint.
- Safe modification: Run `php artisan route:list` before and after edits and diff the output.
- Test coverage: Route-level authorization is not covered by a dedicated test.

**Customer-facing `tmp_*.php` scripts in the root:**
- Files: `tmp_set_ride.php`, `tmp_get_now.php`, `tmp_popup_check.php`
- Why fragile: They are plain PHP files in the web root. If the web server serves them, they run without authentication. `tmp_set_ride.php` writes data.
- Safe modification: Delete them. Do not reuse this pattern.
- Test coverage: None.

## Scaling Limits

**Single-server file and backup storage:**
- Current capacity: Backups and proof files are written to local `storage/app` and to `storage/framework/crm-backup.lock`.
- Limit: Disk fills on one host; the lock file is local, so it does not coordinate across multiple app servers.
- Scaling path: Move files to S3 or another object store (`config/filesystems.php`) and move locks to Redis or the database (the `config/cache.php` Redis store is already present).

**Session and cache defaults:**
- Current capacity: `config/cache.php` and `config/session.php` default to file-based drivers unless `.env` overrides them.
- Limit: File cache and session storage do not scale horizontally and are not shared across containers in `Dockerfile`.
- Scaling path: Set `CACHE_DRIVER=redis` and `SESSION_DRIVER=redis` for multi-instance deployments.

## Dependencies at Risk

**Laravel 8 and Livewire 2:**
- Risk: `composer.json` pins `laravel/framework` to `^8.75` (Laravel 8 reached end of security support in 2022), `livewire/livewire` to `^2.12`, and `laravel/socialite` to `^5.31`. PHP is required at `^8.2`.
- Impact: No security patches for the framework. Newer PHP versions and composer packages may stop supporting Laravel 8.
- Migration plan: Plan an upgrade path to a supported Laravel release, starting with the `Illuminate\Foundation\Http\Middleware` base classes used by the middleware in `app/Http/Middleware/`.

**Tooling and packages with inconsistent versions:**
- Risk: `composer.json` sets `"minimum-stability": "dev"` with `"prefer-stable": true`. `phpunit/phpunit` is `^9.5.10`, but the test log reports PHPUnit 9.6.34 on PHP 8.2.12.
- Impact: Dev-stability packages can be installed silently.
- Migration plan: Set `minimum-stability` to `stable` and pin any required dev packages explicitly.

**Frontend build dependencies:**
- Risk: `package.json` and `package-lock.json` (about 445 KB) sit beside a `node_modules` folder that is out of date relative to `public/` assets.
- Impact: Built CSS and JS may not match source.
- Migration plan: Rebuild assets with `webpack.mix.js` and commit the output in one step.

## Missing Critical Features

**Automated migration verification in CI:**
- Problem: `docs/qa/final-migration-verification/production-preflight.sql` and `docs/qa/phase-2*/` hold manual QA and backup restore plans. No CI pipeline in `.github/` runs the migrations and backup restore automatically.
- Blocks: Confident releases of schema changes and backup restores without manual steps.

**Rate limiting on public endpoints:**
- Problem: Public and webhook endpoints in `routes/api.php` and `routes/msg91-webhooks.php` do not show visible throttle middleware beyond the default API group.
- Blocks: Protection against brute-force or abusive webhook traffic.

## Test Coverage Gaps

**Route-level authorization:**
- What's not tested: Whether each route in `routes/web.php` enforces the role middleware it should.
- Files: `routes/web.php`, `app/Http/Middleware/RoleMiddleware.php`
- Risk: A route can be exposed to the wrong role without any test failing.
- Priority: High

**Financial and export totals:**
- What's not tested: Consistency between the profit and loss export and its on-screen summary.
- Files: `app/Exports/ProfitLossReportExport.php`, `app/Services/Reports/ProfitLossSummaryService.php`, `app/Http/Controllers/ReportController.php`
- Risk: Financial reports disagree and nobody notices until an audit.
- Priority: High

**Outbound messaging with TLS verification:**
- What's not tested: The cURL paths in `SendMessageController.php` with verification turned on.
- Files: `app/Http/Controllers/SendMessageController.php`
- Risk: The bypass goes unnoticed. Provider API changes that require certificate verification fail only in production.
- Priority: High

**Webhook middleware failure modes:**
- What's not tested: Empty-secret and wrong-secret behavior for each `Verify*` middleware in `app/Http/Middleware/`.
- Files: `app/Http/Middleware/VerifyLeadApiKey.php`, `app/Http/Middleware/VerifyN8nAttendanceToken.php`, `app/Http/Middleware/VerifyWhatCrmWebhook.php`, `app/Http/Middleware/VerifyCallSummaryWebhook.php`
- Risk: An empty configured secret could accept unauthenticated requests.
- Priority: High

**Skipped Postgres acceptance tests:**
- What's not tested: The Wave 1 queue acceptance paths listed in `skipped-tests.log` (75 skipped tests in total).
- Files: `tests/Feature/Wave1QueuePostgresAcceptanceTest.php`, `skipped-tests.log`
- Risk: Queue and review-segment logic regresses without notice.
- Priority: Medium

---

*Concerns audit: 2026-11-28*
