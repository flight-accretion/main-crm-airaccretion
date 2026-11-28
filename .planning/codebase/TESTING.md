---
last_mapped_commit: 383b8e6166e4420536057e24720e3cc4c4ab7918
last_mapped_at: 2026-11-28
---
# Testing Patterns

**Analysis Date:** 2026-11-28

## Test Framework

**Runner:**
- PHPUnit `^9.5.10` (`composer.json` require-dev), run through Laravel's test wrapper.
- Config: `phpunit.xml` (repo root).
- Laravel framework `^8.75`; test base is `Tests\TestCase` (`tests/TestCase.php`), which uses `Tests\CreatesApplication` (`tests/CreatesApplication.php`).

**Assertion Library:**
- PHPUnit assertions (`assertSame`, `assertStringContainsString`, `assertRedirect`, `assertJson`) plus Laravel HTTP test helpers (`$this->get`, `$this->post`, `->assertRedirect()`, `->assertViewHas()`).

**Test environment (from `phpunit.xml`):**
- `APP_ENV=testing`, `BCRYPT_ROUNDS=4`, `CACHE_DRIVER=array`, `MAIL_MAILER=array`, `QUEUE_CONNECTION=sync`, `SESSION_DRIVER=array`, `TELESCOPE_ENABLED=false`.
- The DB connection override is commented out in `phpunit.xml`; individual tests configure their own connection (see Mocking / Database below).

**Run Commands:**
```bash
php artisan test                                   # Run all tests (Unit + Feature)
vendor/bin/phpunit                                 # Same, direct PHPUnit
php artisan test --testsuite=Unit                  # Unit suite only (tests/Unit)
php artisan test --testsuite=Feature               # Feature suite only (tests/Feature)
php artisan test --filter=OwnerDashboardTest       # One class
php artisan test tests/Unit/InvoiceCancelledAndAdjustedExportsTest.php   # One file
php artisan test --coverage                        # Coverage (requires Xdebug or PCOV)
```
- No watch mode is configured.
- Browser-level checks live in `tests/Browser/*.standalone.cjs` and `tests/Support/verify_*.js` / `verify_*.py`. They are run manually with Node or Python, not by PHPUnit.

## Test File Organization

**Location:**
- Separate directories by suite: `tests/Unit/` and `tests/Feature/`. Not co-located with source.
- Feature tests that share a domain are grouped into sub-folders: `tests/Feature/Kpi/`, `tests/Feature/Operations/`, `tests/Feature/Attendance/`, `tests/Feature/GoogleChat/`, `tests/Feature/WhatsApp/`.
- Shared fixtures are in `tests/Fixtures/<domain>/` (e.g. `tests/Fixtures/kpi/`, `tests/Fixtures/ride-status/`, `tests/Fixtures/vendors/`).
- Test support utilities are in `tests/Support/` (PHP worker scripts, QA bootstrap, and JS/Python verifiers).

**Naming:**
- Class files end in `Test.php` (phpunit.xml `suffix="Test.php"`), e.g. `tests/Feature/OwnerDashboardTest.php`, `tests/Unit/KpiDashboardTableUxTest.php`.
- Abstract shared bases end in `TestCase.php` and are not run directly: `tests/Feature/Kpi/KpiFeatureTestCase.php`, `tests/Feature/Attendance/AttendanceFeatureTestCase.php`, `tests/Feature/GoogleChat/GoogleChatTestCase.php`, `tests/Feature/LeadListFixtureTestCase.php`, `tests/Support/IsolatedWave2PostgresTestCase.php`.
- Files named `*.standalone.php` (e.g. `tests/Feature/Attendance/AttendanceImportWorkflow.standalone.php`) are NOT picked up by PHPUnit (suffix mismatch). They are manual scripts. Do not rely on them for CI coverage.
- Wave/QA files named `*PostgresTest.php` / `*PostgresAcceptanceTest.php` require an isolated PostgreSQL environment (see Database Testing).

**Structure:**
```
tests/
├── Unit/                 # Single-class or view-source assertions (~150 files)
├── Feature/              # HTTP and database-backed tests
│   ├── Kpi/              # KPI module (shared KpiFeatureTestCase)
│   ├── Operations/       # Operations module
│   ├── Attendance/       # Attendance module
│   ├── GoogleChat/       # Google Chat integration
│   └── WhatsApp/         # WhatsApp module
├── Fixtures/             # JSON/CSV/HTML fixtures by domain
├── Support/              # QA bootstraps, worker scripts, JS/Python verifiers
└── Browser/              # Manual Node/Playwright-style standalone checks (*.standalone.cjs)
```

## Test Structure

**Suite Organization (typical Feature test, `tests/Feature/OwnerDashboardTest.php`):**
```php
class OwnerDashboardTest extends TestCase
{
    private string $originalConnection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalConnection = DB::getDefaultConnection();
        config()->set('database.default', 'owner_testing');
        config()->set('database.connections.owner_testing', [
            'driver' => 'sqlite', 'database' => ':memory:',
            'prefix' => '', 'foreign_key_constraints' => false,
        ]);
        DB::purge('owner_testing');
        DB::reconnect('owner_testing');
        DB::setDefaultConnection('owner_testing');

        $this->createSchema();
        $this->seedRoles();
    }

    protected function tearDown(): void
    {
        DB::disconnect('owner_testing');
        DB::setDefaultConnection($this->originalConnection);
        DB::purge('owner_testing');
        parent::tearDown();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('admin.owner.dashboard'))->assertRedirect(route('login'));
    }
}
```

**Patterns:**
- **Method naming:** `test_<behaviour_in_snake_case>(): void`. About 1,119 `test_` methods exist; only 5 files use `@test` docblocks. Use `test_` prefix in new tests.
- **Section banners** group tests within a class (`/* Access control */`, see `tests/Feature/OwnerDashboardTest.php`).
- **Setup:** override `setUp()` and always call `parent::setUp()` first; `tearDown()` restores the original default connection and calls `parent::tearDown()`.
- **Teardown:** `Carbon::setTestNow()` (no args) must be reset in `tearDown` when time is frozen (`tests/Feature/Kpi/KpiFeatureTestCase.php`).
- **Source-text assertions:** many Unit tests assert on Blade/JS file contents rather than rendering, e.g.:
  ```php
  $source = file_get_contents(resource_path('views/admin/pages/kpi/dashboard.blade.php'));
  $this->assertStringContainsString('name="department"', $source);
  ```
  (`tests/Unit/KpiDashboardTableUxTest.php`). This is the established way to lock UI hooks (ids, data-attributes, script names). Use it for presentation contracts; use rendered HTML assertions when behaviour matters.

**Assertion style:**
- HTTP: `->assertRedirect(route(...))`, `->assertOk()`, `->assertJson([...])`, `->assertViewHas()`.
- Strings: `assertStringContainsString`, `assertStringNotContainsString`.
- Identity: `assertSame` for DB identity checks (`tests/Support/IsolatedWave2PostgresTestCase.php`).

## Mocking

**Framework:** Mockery (`mockery/mockery ^1.4.4`) via Laravel's `$this->mock()`/`$this->partialMock()`, plus Laravel's built-in fakes.

**Usage counts:** `Http::fake` (34 files), `Queue::fake` (8), `Mail::fake` (6), `$this->mock(` (9), Mockery direct (9).

**Patterns:**
```php
Http::fake([
    'api.example.test/*' => Http::response(['status' => 'ok'], 200),
]);

Mail::fake();
Queue::fake();

$this->mock(SomeService::class, function ($mock) {
    $mock->shouldReceive('method')->once()->andReturn($value);
});
```
- Prefer Laravel facades' fakes (`Http::fake`, `Mail::fake`, `Queue::fake`, `Notification::fake`) over hand-written mocks.
- Use `$this->mock(Class::class, ...)` when the controller resolves the service from the container.
- Gemini/OpenAI/Msg91/WhatsApp clients are mocked at the HTTP layer with `Http::fake` (see `tests/Unit/LeadAiOpenAiClientTest.php`, `tests/Unit/Msg91CampaignClientTest.php`, `tests/Unit/WhatsAppOpenAiClientTest.php`).

**What to Mock:**
- External HTTP APIs (Msg91, OpenAI, Google APIs, WhatsApp/What-CRM, Airpoints, Skyrack, VI IVR) via `Http::fake`.
- Outbound mail, queues, notifications: use `Mail::fake()`, `Queue::fake()`.
- Clock: use `Carbon::setTestNow(Carbon::create(...))` for time-dependent logic (48 files do this).
- Filesystem side effects: use `Storage::fake()` (check existing tests before adding one; search `tests/` for `Storage::fake`).

**What NOT to Mock:**
- The database for Feature tests that exercise queries. The codebase prefers a real (in-memory SQLite or Postgres) connection over mocked Eloquent.
- Services that are pure calculations (e.g. `SalesAmountCalculator`, `ExtraServiceQuoteCalculator`, `PaymentReferenceExtractor`). Test them directly with inputs and outputs.
- Authentication and role checks. Use real `User` and `UserType` records with the seeded role (see `seedRoles()` in `tests/Feature/OwnerDashboardTest.php`).

## Fixtures and Factories

**Factories:**
- Only `database/factories/UserFactory.php` exists. Most tests build rows directly with `Model::create([...])`, `Model::forceCreate([...])`, or raw `DB::table(...)->insert(...)` against a hand-built schema.
- UUID keys are generated with `(string) Str::uuid()`.

**Schema creation in tests:**
- Feature tests frequently define their own minimal schema in `createSchema()` / `createKpiSchema()` using `Schema::create(..., function (Blueprint $table) {...})` on the in-memory SQLite connection (see `tests/Feature/OwnerDashboardTest.php`, `tests/Feature/Kpi/KpiFeatureTestCase.php`).
- Unit tests that need a real migration re-run a specific migration file:
  ```php
  (require base_path('database/migrations/2026_10_24_130000_add_finalized_date_to_invoices_table.php'))->up();
  ```
  (`tests/Unit/InvoiceCancelledAndAdjustedExportsTest.php`).

**Seeds:**
- `seedRoles()` helper inserts `UserType` rows (`super_admin`, `accounts`, `sales`, etc.). Reuse it rather than hard-coding IDs.
- Passwords in tests use `Hash::make('password')` with `BCRYPT_ROUNDS=4` from `phpunit.xml`.

**Location:**
- Static fixtures: `tests/Fixtures/<domain>/` (JSON, CSV, HTML). Load with `base_path('tests/Fixtures/...')` or `__DIR__`-relative paths.
- Helper traits and base classes: `tests/Feature/<Domain>/<Domain>FeatureTestCase.php` and `tests/Support/`.

**Example helper (from `tests/Feature/Kpi/KpiFeatureTestCase.php`):**
```php
abstract class KpiFeatureTestCase extends TestCase
{
    // setUp: sqlite :memory:, DB::setDefaultConnection(...), Carbon::setTestNow(2026-09-17 10:00)
    // createKpiSchema(): Schema::create(...) for the tables under test
}
```

## Coverage

**Requirements:** None enforced. No coverage threshold is set in `phpunit.xml`. The `<coverage>` block only includes `./app`.

**View Coverage:**
```bash
php artisan test --coverage
php artisan test --coverage-html storage/coverage
```
Requires Xdebug or PCOV in the PHP runtime.

## Database Testing

**Default test DB:**
- Feature/Unit tests override `database.default` in `setUp()` to an in-memory SQLite connection with a unique name per test class (`owner_testing`, `kpi_feature_testing`). Always purge and reconnect, and always restore the original connection in `tearDown()`.
- `createApplication()` override is used when the bootstrap must change before the app is ready (`tests/Unit/InvoiceCancelledAndAdjustedExportsTest.php`).

**PostgreSQL acceptance tests:**
- Tests named `*PostgresTest.php` / `*PostgresAcceptanceTest.php` (15 files, e.g. `tests/Feature/Wave2PostgresAcceptanceTest.php`, `tests/Feature/FinancialProtectionPostgresTest.php`) need an isolated Postgres QA environment.
- `tests/Support/IsolatedWave2PostgresTestCase.php` skips unless `CRM_WAVE1_QA_ROOT` is set, asserts the database name and role (`accretion_wave1_qa`, `accretion_wave1_qa_role`), and wraps each test in a transaction that is rolled back in `tearDown()`.
- Do not run these against a shared or production database. Set `CRM_WAVE1_QA_ROOT` only for the isolated QA environment.
- Test data for these is seeded by `tests/Support/wave1_qa_seed.php` and related `wave1_qa_*.php` bootstraps.

**Transactions:**
- `RefreshDatabase` is used in only 1 test file. `DatabaseTransactions` is not used. Prefer in-memory SQLite per class (above) over global refresh.

## Test Types

**Unit Tests (`tests/Unit/`):**
- Pure logic (calculators, parsers, redactors: `SecretRedactorTest`, `PaymentReferenceExtractorTest`, `ExtraServiceQuoteCalculatorTest`).
- View/source contract checks using `file_get_contents` on Blade and JS (`KpiDashboardTableUxTest`, `BookingEmailTemplateDesignTest`).
- Export structure tests (`InvoiceCancelledAndAdjustedExportsTest`).

**Feature Tests (`tests/Feature/`):**
- HTTP route + auth + view data tests. Use `$this->actingAs($user)` with a real `User`.
- Controller integration (`LeadListControllerIntegrationTest`, `OperationsHomeTest`).
- Owner/Accounts/Operations dashboards and reports (`OwnerDashboardTest`, `AccountsHomeTest`, `TargetIncentiveReportTest`).
- Webhook tests verify token middleware (`CallSummaryApiTest`, `GoogleChat/GoogleChatWebhookTest`, `N8nAttendanceAuthTest`).

**Integration / Browser (manual):**
- `tests/Browser/*.standalone.cjs` and `tests/Support/verify_*.js|py|php` drive the running app for UI verification. They are not part of `php artisan test`. Run them against a local server (`tests/Support/wave1_qa_server.php`) when you need visual or interaction checks.

**E2E Tests:**
- Not configured in the repo (no Playwright/Cypress config in `package.json`).

## Common Patterns

**Async / queued work:**
- `QUEUE_CONNECTION=sync` in tests, so jobs run inline. Use `Queue::fake()` and `Queue::assertPushed(Job::class)` when you need to assert dispatch without executing.

**Time-dependent tests:**
```php
Carbon::setTestNow(Carbon::create(2026, 9, 17, 10, 0, 0));
// ... assertions ...
// tearDown(): Carbon::setTestNow();
```

**HTTP and external API tests:**
```php
Http::fake([
    'graph.example.test/*' => Http::response(['data' => []], 200),
]);
$this->actingAs($user)->post(route('...'), $payload)->assertOk();
Http::assertSent(fn ($request) => str_contains($request->url(), '/messages'));
```

**Error and auth tests:**
```php
public function test_guest_is_redirected_to_login(): void
{
    $this->get(route('admin.owner.dashboard'))->assertRedirect(route('login'));
}

public function test_non_super_admin_is_forbidden(): void
{
    $this->actingAs($salesUser)->get(route('...'))->assertForbidden();
}
```
Use `assertRedirect(route('login'))` for guests and `assertForbidden()` (403) for wrong-role users. For webhooks, assert on status codes from token middleware.

**Validation tests:**
```php
$this->actingAs($user)->postJson(route('...'), ['month' => '2026-13'])
    ->assertStatus(422)
    ->assertJsonValidationErrors(['month']);
```

**Exceptions:**
- Use `$this->withoutExceptionHandling()` only when debugging; it is used once in the repo. Do not leave it in committed tests.

## Writing New Tests: Checklist

1. Put the test in `tests/Unit/` for pure logic or view-source checks, or `tests/Feature/<Domain>/` for HTTP/database behaviour.
2. Name the file `<Thing>Test.php` and the methods `test_<behaviour>(): void`.
3. If the domain already has a `*FeatureTestCase`, extend it. Otherwise extend `Tests\TestCase`.
4. In `setUp()`, call `parent::setUp()` first, then point `database.default` at an in-memory SQLite connection with a unique name, and reset it in `tearDown()`.
5. Freeze time with `Carbon::setTestNow()` when dates matter, and reset it in `tearDown()`.
6. Fake outbound HTTP, mail, and queues. Do not hit real external services.
7. Use real `UserType` roles via `seedRoles()`-style helpers for authorization tests.
8. Do not add tests that need the Postgres QA environment unless they follow the `*Postgres*` naming and the `IsolatedWave2PostgresTestCase` guard.

---

*Testing analysis: 2026-11-28*
