---
last_mapped_commit: 383b8e6166e4420536057e24720e3cc4c4ab7918
last_mapped_at: 2026-11-28
---
# Coding Conventions

**Analysis Date:** 2026-11-28

## Naming Patterns

**Files:**
- PHP classes are PascalCase and named after their role suffix: `app/Http/Controllers/OwnerDashboardController.php`, `app/Services/Owner/OwnerDashboardService.php`, `app/Exports/ProfitLossReportExport.php`, `app/Http/Requests/BulkLeadCancelRequest.php`, `app/Jobs/ProcessWhatsAppAiReply.php`
- Models are singular PascalCase nouns with no suffix: `app/Models/LeadFollowup.php`, `app/Models/Invoice.php`, `app/Models/KpiMetricSnapshot.php`
- Service classes live in domain sub-folders under `app/Services/` (e.g. `app/Services/Kpi/`, `app/Services/Owner/`, `app/Services/Reports/`, `app/Services/WhatsApp/`, `app/Services/Accounts/`). Top-level services sit directly in `app/Services/`.
- Console commands live in `app/Console/Commands/` (e.g. `FetchEmailLeads.php`, `ProcessPendingCallSummaries.php`).
- Migrations use timestamped snake_case names: `database/migrations/2026_11_26_151110_add_payment_reference_to_payment_audit_trail.php`, `..._create_operations_whatsapp_reply_attempts.php`.
- Blade views use kebab-case for most files (`resources/views/admin/pages/dashboards/owner-dashboard.blade.php`, `resources/views/admin/pages/follow-ups/add-follow-up.blade.php`), with some legacy snake_case exceptions (`resources/views/admin/report/partials/profit_loss_redesign.blade.php`). New views should use kebab-case.
- Blade partials go in a `partials/` folder next to the page (e.g. `resources/views/admin/pages/kpi/partials/person-metrics.blade.php`).
- Frontend JS assets are kebab-case under `public/assets/admin/js/` (e.g. `analytics-dashboard.js`, `add-products.js`); CSS is kebab-case under `public/assets/admin/css/crm/` (e.g. `public/assets/admin/css/crm/dashboards/owner-dashboard.css`).

**Classes and suffixes:**
- Controllers: `*Controller`, extend `App\Http\Controllers\Controller`.
- Services: `*Service` (most); helpers with narrower roles use other nouns (`SalesAmountCalculator`, `SidebarPendingCounts`, `LeadListFilter`, `ExtraServiceQuoteCalculator`).
- Exports (maatwebsite/excel): `*Export` in `app/Exports/`.
- Form requests: `*Request` in `app/Http/Requests/` (only 3 exist; most validation is inline, see Validation below).
- Middleware: noun or role-based names in `app/Http/Middleware/` (`RoleMiddleware.php`, `EnsureActiveUser.php`, `VerifyWhatCrmWebhook.php`).
- Model status constants are declared on the model as `public const STATUS_*` (see `app/Models/LeadFollowup.php`).

**Functions and methods:**
- camelCase for methods: `overview()`, `forPeriod()`, `filteredProductSales()`, `productFilters()` (`app/Services/Owner/OwnerDashboardService.php`, `app/Http/Controllers/OwnerDashboardController.php`).
- Query-scope and factory-style helpers use verb prefixes (`forMonth`, `countFor`, `filtered...`).
- Private helpers are `private` methods with camelCase names.

**Variables:**
- camelCase locals and properties: `$validated`, `$previousProfitLoss`, `$profitLoss`.
- Typed private properties are declared at the top of the class and set in the constructor (constructor property promotion is NOT used; write it out explicitly):
  ```php
  private AccountsHomeService $accounts;
  private TargetResolverService $targets;

  public function __construct(AccountsHomeService $accounts, TargetResolverService $targets)
  {
      $this->accounts = $accounts;
      $this->targets = $targets;
  }
  ```
  (`app/Services/Owner/OwnerDashboardService.php`, `app/Http/Controllers/OwnerDashboardController.php`)
- Database columns and array keys are snake_case (`lead_id`, `followed_by`, `payment_reference`). Blade-to-controller view data keys are camelCase (`$data['productReport']`, `$data['quickLinks']`, `salesChart`) – prefer camelCase for data passed to views.
- Route names are dotted lowercase with kebab-case segments: `admin.owner.dashboard`, `admin.owner.sales-by-product.data` (`routes/web.php`).

**Types:**
- Native PHP type hints and return types are used on new methods: `public function overview(Carbon $month): array`, `public function rules(): array`, `public function authorize(): bool`.
- Nullable types use `?` or `nullable` validation rules; avoid `mixed`.
- `declare(strict_types=1)` is NOT used anywhere in `app/` (0 of 542 PHP files). Do not add it to individual files unless the whole area is converted.
- Only one class in `app/` is declared `final`. Do not default to `final`.

**Constants:**
- Status and category values are class constants on the model (`LeadFollowup::STATUS_CANCELLED`) and are referenced by constant, never by raw integer, in new code.

## Code Style

**Formatting:**
- Indentation: 4 spaces (`.editorconfig`: `indent_style = space`, `indent_size = 4`; YAML uses 2).
- Line endings: LF. Final newline required. Trailing whitespace trimmed (except in `*.md`).
- Charset: UTF-8.
- PHP formatter: StyleCI with the `laravel` preset, PHP version 8 (`.styleci.yml`). `no_unused_imports` is disabled, so unused `use` statements are tolerated (several files contain them). `index.php` and `server.php` are excluded.
- Brace style: opening brace of classes and methods on the next line (PSR-2/Laravel style); control structures use same-line braces.
- Note: the codebase is not uniformly formatted. Some blocks (e.g. `app/Http/Controllers/OwnerDashboardController.php` around `filteredProductSales`) show mis-indented chained calls. When editing a file, match the surrounding style rather than reformatting the whole file.

**Linting:**
- No PHP linter config (no `phpstan.neon`, no `pint.json`) is present at the repo root. StyleCI is the only formatter config.
- Frontend: no ESLint/Prettier config. Only `webpack.mix.js` (Laravel Mix 6) and `resources/js/app.js` / `resources/js/bootstrap.js`.

## Import Organization

**Order (observed in `app/Services/Owner/OwnerDashboardService.php`, `app/Models/LeadFollowup.php`):**
1. `namespace` declaration
2. Imports of `App\...` classes (models, services)
3. Imports of `Carbon\...`, then `Illuminate\...` (facades last in each group)
4. Imports are generally alphabetical within a group, but not strictly enforced.

**Path Aliases:**
- No path aliases. Use fully qualified `use` imports. Grouped imports are used occasionally: `use App\Models\{Lead, OperationCase, User, Vendor};` (`tests/Feature/Wave2PostgresAcceptanceTest.php`).
- Facades are imported via `use Illuminate\Support\Facades\...;` rather than referenced as `\DB::`. Fully qualified inline references such as `\App\Models\LeadRide::create(...)` appear in tests and some services; prefer imports in new code.

## Error Handling

**Patterns:**
- **Validation in controllers** via `$request->validate([...])` (about 147 call sites) is the dominant pattern. `Validator::make()` is used in about 45 places. Form Request classes exist (`app/Http/Requests/BulkLeadCancelRequest.php`) for complex authorization plus rules; prefer a FormRequest when both authorization and validation are needed for a new endpoint.
  ```php
  $validated = $request->validate([
      'month' => ['nullable', 'date_format:Y-m', 'regex:/^20\d{2}-(0[1-9]|1[0-2])$/'],
  ]);
  ```
  (`app/Http/Controllers/OwnerDashboardController.php`)
- **Authorization** is role-based: `RoleMiddleware` (`app/Http/Middleware/RoleMiddleware.php`), `EnsureActiveUser`, and per-request checks like `$user?->authorizationRole() === UserType::SUPER_ADMIN`. Use `abort(403)` (about 34 call sites) for inline denials.
- **Graceful degradation for fragile probes:** the owner dashboard rule is that fragile data sources degrade to `null` instead of a 500 (`app/Services/Owner/OwnerDashboardService.php` docblock). Follow this for non-critical widgets.
- **Try/catch** appears in about 154 files. Typical shape is catch-log-continue or catch-and-return-fallback:
  ```php
  try {
      // external or fragile operation
  } catch (QueryException $e) {
      continue;
  }
  ```
  (`app/Services/Kpi/KpiOutreachAllocator.php`). Expected, recoverable conflicts (e.g. duplicate inserts) are caught narrowly by exception class. Do not wrap whole controllers in broad `catch (\Throwable)`.
- **JSON responses** for APIs and AJAX use `response()->json([...])` (about 67 call sites). Webhook endpoints verify a token via dedicated middleware (`VerifyWhatCrmWebhook`, `VerifyCallSummaryWebhook`, `VerifyN8nAttendanceToken`, `VerifySkyrackToken`) before the controller runs.
- **Financial and audit writes** are recorded to audit tables (`PaymentAuditTrail`, `ActivityAudit`, `LeadAuditTrail`) rather than relying on logs alone.

## Logging

**Framework:** Laravel `Illuminate\Support\Facades\Log` (about 106 files reference `Log::`; 33 service files).

**Patterns:**
- Use structured context arrays, not string interpolation:
  ```php
  Log::warning('Customer sync skipped - no valid phone number', [...]);
  Log::error('VI IVR sync failed', ['error' => $e->getMessage()]);
  Log::warning('crm.storage.high_disk_usage', [...]);
  ```
  (`app/Services/AirpointsIntegrationService.php`, `app/Console/Commands/FetchViIvrLeads.php`, `app/Console/Commands/CrmStorageHealth.php`)
- Use dotted event keys for operational signals (`crm.storage.high_disk_usage`) and plain sentences for integration messages. Both forms exist; prefer dotted keys for new monitoring events.
- Do not log secrets, tokens, or full request payloads. `app/Services/Ai/AiAgentTelemetry.php` logs `get_class($exception)` rather than the exception body; follow that pattern. `SecretRedactor` (`tests/Unit/SecretRedactorTest.php`) exists for redaction.
- `console` or `dump()` calls should not be committed.

## Comments

**When to Comment:**
- Docblocks explain intent and invariants that are not obvious from the code, e.g. the rule that the owner dashboard "adds no new business rules" and that fragile probes degrade to null (`app/Services/Owner/OwnerDashboardService.php`).
- Deprecations are annotated with `@deprecated` and the replacement (`LeadFollowup::STATUS_CONFIRMED`).
- Section banners are used in long test classes to group tests:
  ```php
  /* ------------------------------------------------------------------ */
  /* Access control                                                      */
  /* ------------------------------------------------------------------ */
  ```
  (`tests/Feature/OwnerDashboardTest.php`)
- Blade files use `{{-- --}}` or `//` inside `@php` blocks for short notes.

**JSDoc/TSDoc:**
- Not used in the JS assets. PHPDoc `/** */` blocks are used for classes and non-trivial methods; `@param`/`@return` are used sparingly, rely on native types.

## Function Design

**Size:**
- Controllers should stay thin: validate, resolve the user and period, call a service, return a view or JSON. `OwnerDashboardController::index` is the reference shape.
- Heavy aggregation lives in `app/Services/...` and returns plain arrays (`overview(Carbon $month): array`). Some files are very large (`app/Services/Owner/OwnerDashboardService.php`, several `app/Http/Controllers/*` files); when adding to them, prefer a new private method or a new service rather than growing a single method.

**Parameters:**
- Dependencies are injected through constructors (Laravel container). Services take other services as typed constructor parameters.
- Date parameters use `Carbon` objects, normalized at the boundary with `->copy()->startOfMonth()` or `->startOfMonth()` (avoid mutating the caller's instance).
- Periods are passed as `(Carbon $start, Carbon $end)` pairs (`ProfitLossSummaryService::forPeriod`).

**Return Values:**
- Services return associative arrays with camelCase keys for view consumption, or Eloquent collections for queries.
- Controllers return `response()->view(...)` with explicit headers for sensitive pages: `->header('Cache-Control', 'private, no-store')`.

## Module Design

**Exports:**
- Classes export one primary class per file (PSR-4 autoload from `App\\` → `app/`).
- Global helpers are loaded through `composer.json` `autoload.files`: `app/Helpers/helper.php`. Add project-wide helper functions there only.

**Barrel Files:**
- Not used. Import specific classes.

**Traits and concerns:**
- Model concerns live in `app/Models/Concerns/`. Export concerns live in `app/Exports/Concerns/`. Use these for shared behavior instead of copy-pasting into multiple classes.

**Models:**
- Use `public $incrementing = false; protected $keyType = 'string';` with UUID string primary keys for domain tables such as `LeadFollowup` (`app/Models/LeadFollowup.php`). Create UUIDs with `Str::uuid()` in tests and seeders.
- Query building uses Eloquent (`Model::query()`, about 181 uses) and the query builder `DB::table(...)` (about 43 uses) for aggregate reports. Reports and dashboards tend toward raw `DB::table` joins with explicit column lists.

## Frontend / Blade Conventions

- Layout: Blade pages extend `admin.layouts.header` and fill `@section('content')` (`resources/views/admin/pages/dashboards/owner-dashboard.blade.php`).
- Presentation helpers are defined as closures inside a top-level `@php` block at the start of the view (e.g. `$rupees`, `$compact`, `$sparkline`). Keep these small; move non-trivial formatting into a view composer or service.
- Currency is formatted with `number_format((float) $amount, 2)`. Do not format money in JavaScript.
- Icons use Remix Icon classes (`ri-arrow-up-line`).
- Page-specific CSS and JS are placed under `public/assets/admin/css/crm/...` and `public/assets/admin/js/...`, referenced by file name in views (tests assert on these file names).
- Some data-driven hooks use `data-*` attributes (`data-kpi-dashboard-table`) that JS and tests both reference. Keep these stable.

## Database and Migrations

- Migration names are timestamped and describe the change: `add_<column>_to_<table>_table`, `create_<table>`.
- Financial and status-transition code relies on model constants and explicit transition services (`app/Services/LeadStatusTransitionService.php`). Do not set status integers inline.

---

*Convention analysis: 2026-11-28*
