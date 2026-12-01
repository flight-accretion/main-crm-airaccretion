# CRM final test results (1 Dec 2026)

Every result below comes from a test that was actually run. Nothing was run against the real `.env` database.

## Environments

| Environment | Setup | Identity check |
|---|---|---|
| SQLite | `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`, each file run separately | In-memory database, discarded after each file |
| PostgreSQL | `CRM_WAVE1_QA_ROOT=tests/Support/.wave1-qa-runtime` (bootstrap does not load `.env`) | Base class asserts database `accretion_wave1_qa` and role `accretion_wave1_qa_role` before each test. Each test rolls back. |

## PHP lint

`php -l` reports no syntax errors in any of the 11 changed PHP files:

- 7 application files: `OwnerReportingPeriod`, `OwnerDashboardService`, `OwnerDashboardController`, `AccountsHomeService`, `ReportController`, `Msg91TemplateSyncService`, `ClientController`.
- 4 test files.

## PostgreSQL: 22 suites, 246 tests, 246 PASS, 0 FAIL, 0 SKIP

| Suite | Result |
|---|---|
| FinancialProtectionPostgresTest | OK, 33 tests / 479 assertions |
| OwnerPermissionsPostgresTest | OK, 4 / 660 |
| PaidBookingVisibilityPostgresTest | OK, 12 / 78 |
| PaymentReferencePostgresTest (T-090) | OK, 4 / 220 |
| Phase1ReleaseBlockersPostgresTest | OK, 13 / 95 |
| VendorPaymentDuplicateParentGuardPostgresTest | OK, 13 / 104 |
| VoucherVendorHistorySafetyPostgresTest | OK, 19 / 264 |
| Wave1QueuePostgresAcceptanceTest | OK, 5 / 244 |
| Wave1ReportsPostgresAcceptanceTest | OK, 5 / 197 |
| Wave2AccountsTeamPostgresAcceptanceTest | OK, 2 / 58 |
| Wave2AttendanceCorrectionsPostgresAcceptanceTest | OK, 8 / 115 |
| Wave2HistoricPerformancePostgresAcceptanceTest | OK, 1 / 8 |
| Wave2LeadStatusPostgresAcceptanceTest | OK, 9 / 308 |
| Wave2Msg91TemplatesPostgresAcceptanceTest | OK, 13 / 296 (previously 3 FAIL) |
| Wave2PostgresAcceptanceTest | OK, 32 / 845 (includes the updated C-014 lookup checks) |
| Wave4AmountConsistencyPostgresTest | OK, 32 / 252 (previously 1 FAIL) |
| WhatsApp/WhatCrmChannelContractPostgresTest | OK, 7 / 80 |
| WhatsApp/WhatsAppCredentialRedactionPostgresTest | OK, 6 / 87 |
| WhatsApp/OperationsInboxAccessTest | OK, 14 / 64 |
| WhatsApp/OperationsReplyAttemptsTest | OK, 3 / 27 |
| WhatsApp/OperationsWebhookTest | OK, 7 / 40 |
| Unit/OperationsWhatsAppOutboundTest | OK, 4 / 20 |

The previous result was 204 tests in 16 suites: 200 pass / 4 fail. Those 16 suites now pass 205/205, so the 4 failures are resolved, not skipped. The last 6 rows are the WhatsApp suites that skip on SQLite. They were added this round, so all 246 tests skipped on SQLite were executed here.

After the last service change (the `health()` signature fix), Wave4, OwnerPermissions and FinancialProtection were rerun on PostgreSQL. All were OK with the same counts.

## SQLite: 201 files in `tests/Unit` and `tests/Feature`

| Outcome | Files | Tests |
|---|---|---|
| PASS | 173 | 1,000 tests / 27,496 assertions |
| FAIL | 0 | 0 |
| SKIP on SQLite (all executed on PostgreSQL above) | 22 | 246 |
| No tests (base classes and standalone helpers) | 6 | 0 |

- **SKIP on SQLite.** These 22 suites need the PostgreSQL harness, and all of them pass there (see above).
- **Errors found and fixed during the sweep.** `IncentiveEligibilitySlabTest` and `InvoiceCancelledAndAdjustedExportsTest` each had one error. Both call the private `OwnerDashboardService::health()` with a month. `health()` now also accepts a month, and both files pass: 34/358 and 48/327.

## Targeted checks

| Area | Evidence | Result |
|---|---|---|
| Owner period resolver | `Unit/OwnerReportingPeriodTest`: 12 tests covering default month in the business timezone, half-open bounds, both months included, previous period, and rejection of Quarterly, Yearly, reversed ranges, missing months, malformed months and array input | PASS |
| Owner filters and totals | `Feature/OwnerDashboardTest`: 29 tests / 536 assertions, including Custom boundaries at 23:59:59 and 00:00:00, labels, synced links and product reconciliation | PASS |
| P&L reconciliation (Monthly and Custom) | Wave4 `test_owner_booking_profit_reconciles_with_profit_loss_report` | PASS |
| MSG91 | 13/13 on PostgreSQL; `Msg91TemplateSyncServiceTest` and `Msg91CampaignClientTest` on SQLite | PASS |
| Role authorisation | OwnerPermissions (660 assertions), `PaymentReferenceQaTest` (denied roles on all approval routes), Wave2 role checks | PASS (automated) |
| Customer refunds not broken | `CustomerRefundTwoStepFlowTest`, `CustomerRefundNotificationFlowTest`, refund suites in the SQLite sweep, FinancialProtection on PostgreSQL | PASS |
| T-090 not broken | `PaymentReferenceQaTest` (SQLite), `PaymentReferencePostgresTest` 4/220 | PASS |
| Browser QA (Owner toolbar layout, Add Lead search/prefill, role screens) | Not run: the only servers use the real `.env` database, and no isolated browser environment was available | NOT VERIFIED |

## Git diff review

- The 7 staged `.planning/codebase/*` deletions are unchanged, and nothing else is staged.
- `add-follow-up.blade.php` and `payment-review.blade.php` are byte-identical to the 30 Nov snapshot.
- New files: `app/Services/Owner/OwnerReportingPeriod.php` (relocated) and `tests/Unit/OwnerReportingPeriodTest.php`.
- Removed: the misplaced `app/Services/OwnerReportingPeriod.php`. It was untracked, so it is not in git history; a backup copy is in the session scratchpad.
