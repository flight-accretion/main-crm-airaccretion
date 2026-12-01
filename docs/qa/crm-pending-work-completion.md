# CRM pending work: completion report (1 Dec 2026)

Scope: the "Complete pending work only" assignment, Tasks 1–7. Completed work (customer refunds, T-090 Payment Reference, the payment-reference backend) was not reimplemented. It was only regression-tested.

Nothing was committed, pushed or deployed. No production data, Google Sheet status, Docker or CI/CD file was changed.

## Before editing

- **Other agent.** The Codex desktop app is still running on this machine. Its last file edit was 30 Nov 19:46. No file it owns changed between my hash snapshot and the start of this work. Before each edit, the file's hash was checked against a recorded baseline. Codex's versions of the Owner files were backed up to the session scratchpad first.
- **Git.** The 7 staged deletions under `.planning/codebase/` are untouched. No reset, clean, checkout or index change was made.
- **Not touched.** `add-follow-up.blade.php` and `payment-review.blade.php` are unchanged. The Payment Reference field on Add Follow-up was not added, because it is not an approved requirement.

## Task 1: Owner Dashboard filter and toolbar

Previous status: partial. Codex had added the Monthly/Custom markup and a resolver that could not be autoloaded (wrong folder) and used inclusive `endOfMonth` bounds. The drill-down still accepted Quarterly, Yearly and day-level Custom.

| Change | File:line |
|---|---|
| Resolver moved to the folder its namespace declares. Monthly/Custom only, default current month, CRM timezone (`config('app.timezone')`, Asia/Kolkata). Half-open bounds: `start` is inclusive, `end` is the first moment of the next month (exclusive). Reversed, malformed and removed periods are rejected with a 422 or validation error. | `app/Services/Owner/OwnerReportingPeriod.php` (new; the old `app/Services/OwnerReportingPeriod.php` was removed) |
| Dashboard, drill-down page and JSON endpoint all use the resolver. The drill-down's Quarterly/Yearly/day-range parser was removed. | `app/Http/Controllers/OwnerDashboardController.php:22-48, 92-140` |
| Toolbar rebuilt as one labelled group: Period, Month (or From/To), and Apply. Every control is 38px high, and labels sit above their own field. The initial state is rendered on the server, so Custom does not flash. Errors appear inline, with no `alert()`. The heartbeat badge is separate, and the selected period is shown as a chip. | `resources/views/admin/pages/dashboards/owner-dashboard.blade.php:71-155` |
| Responsive CSS: horizontal on desktop, wrapping below 1000px, stacked full-width below 680px. Uses the existing `--ow-*` theme variables. Stylesheet cache-buster bumped to `v=5`. | `public/assets/admin/css/crm/dashboards/owner-dashboard.css:139-290` |
| Drill-down filter: hidden Quarter and Year fields and their JS removed. Back and Reset links keep the period. | `resources/views/admin/pages/dashboards/owner-product-sales.blade.php` |

Result: PARTIAL. Behaviour is covered by tests, but the toolbar layout has not been checked in a browser (see Task 7).

## Task 2: Profit/Loss and Owner Dashboard synchronisation

| Change | File:line |
|---|---|
| `overviewForPeriod(array $period)`. `overview(Carbon)` is kept as a wrapper. Cards, P&L, active bookings, lead sources, funnel, attainment and chart all use the same half-open range. The delta compares against the preceding period of equal length. | `app/Services/Owner/OwnerDashboardService.php:49-91` |
| `health()` accepts the period array, or a month `Carbon` as before, so existing callers keep working. | same file, `health()` line 98 |
| Custom ranges are charted per month, so the query count grows with months rather than days. One month is still charted daily. | same file, `monthlySalesChart()` line 881 |
| Manager attainment for a Custom range adds each month's existing monthly target and achieved amount. | same file, `managerAttainment()` line 1221 |
| `cashForPeriod($start, $endExclusive)`. `cashForMonth` now calls it. The formula is unchanged. | `app/Services/Accounts/AccountsHomeService.php:179-190` |
| P&L list, XLSX and CSV accept the Owner period (`period`, `month`, `from_month`, `to_month`). It resolves to the existing first-approved-payment cohort range (`from_payment_date`/`to_payment_date`). Combining a period with explicit payment dates is rejected. Requests without `period` behave as before. | `app/Http/Controllers/ReportController.php:2216, 2244-2269` |
| The Booking Profit card, the Commision earned card, the Profit/Loss quick link and the product widget all carry the selected period. The widget's separate month picker was replaced by the page period. | `owner-dashboard.blade.php:164, 202, 442-470, 973, 1108, 1889` |

Booking Profit, cohort, count-once, partial/full attribution, refund adjustment, vendor liability and role visibility rules are unchanged. Booking profit is still not replaced by cash.

Result: PASS at backend level. Monthly and Custom P&L reconcile with the Owner cards (`Wave4AmountConsistencyPostgresTest::test_owner_booking_profit_reconciles_with_profit_loss_report`). Product drill-down, JSON and dashboard agree (`OwnerDashboardTest::test_paid_product_analytics_reconciles_dashboard_details_and_team_scopes`).

## Task 3: Owner Dashboard test failures

| Item | What changed | Evidence |
|---|---|---|
| Lead-source buckets (T-060) | Buckets are Email, Website Form, Instagram, WhatsApp, IVR calls, Manual / Other and Unattributed / Unknown. Manual / Other counts only evidenced manual entries. No such evidence is stored today, so it is 0, and leads with no source record go to Unattributed / Unknown. `OwnerDashboardService.php:1097-1146`. | `OwnerDashboardTest.php:319-351`: Website Form = 1, Email = 2, Instagram/WhatsApp/IVR = 1 each, Manual = 0, Unattributed = 1, and the buckets add up to the total. |
| Commision earned link (T-025) | The link carries the Owner period and opens P&L for the same cohort. | `Wave4AmountConsistencyPostgresTest.php:658-666`: exact href on both cards. Lines 463-485 compare totals for Monthly and Custom. |

Assertions were made stricter, not looser.

## Task 4: MSG91

Both failures came from commit a01314b0, which has no test or business record.

1. **Category.** The match compared the provider's category against itself, so a template the provider recategorised (UTILITY → MARKETING) became send-ready under the CRM's UTILITY definition. Restored the comparison against the CRM template's own category (`Msg91TemplateSyncService.php:63-74`).
2. **Shared status write-back.** Each sender sync rewrote the central template's `status` and `last_synced_at`. That breaks T-032's check ("Purane numbers ke templates affect nahi hone chahiye": templates of existing numbers must not change) and the code comment saying shared definitions are immutable during sender sync. The write-back was removed. Approval status stays per sender, on the binding (`Msg91TemplateSyncService.php:94-98`).

Sending, binding, sync scheduling and Sales/Operations isolation are unchanged. Evidence: `Wave2Msg91TemplatesPostgresAcceptanceTest` 13/13, including the two-connection concurrency test, plus the MSG91 unit tests.

Follow-up decision: the templates page still shows the template-level status as it was at creation, alongside per-sender binding statuses. Whether to show an aggregated template status is a product decision (see the task-status report).

## Task 5: PostgreSQL failures

All 4 previous failures are resolved: MSG91 ×3 by the fixes above, and Wave4 by the period-aware link. All 22 PostgreSQL suites pass: 246 tests, 0 failures. See `crm-final-test-results.md`.

## Task 6: Sheet pending defects

| ID | Finding | Action |
|---|---|---|
| C-014 | Confirmed defect: Add Lead still preloaded every active client in scope (about 17k `<option>` rows). | The page now preloads only an already-selected client. Search returns the prefill fields the options used to carry. The phone-duplicate hint uses an exact, scoped server lookup. Files: `ClientController.php:1052-1066, 7315-7431`; `add-lead.blade.php:632-667, 689-694, 1670-1721`; `Wave2PostgresAcceptanceTest.php:439-452`. |
| T-032 | MSG91 regressions | Fixed (Task 4). |
| T-012 duplicate, 10 rows without IDs | Sheet data issues | Reported only. Sheet not edited. |

## Task 7: Role and browser QA

Automated role checks pass on the isolated PostgreSQL database, including `OwnerPermissionsPostgresTest` (660 assertions) and the role tests for payment approval, refund, lead and MSG91.

No browser QA was run. The only running servers (ports 8000) use the real `.env` database, and no isolated browser environment was available. All UI items are therefore NOT VERIFIED.
