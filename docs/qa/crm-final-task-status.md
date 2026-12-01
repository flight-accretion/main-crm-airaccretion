# CRM final task status (1 Dec 2026)

Results are PASS, FAIL, PARTIAL or NOT VERIFIED. A Sheet status of "Done" is never counted as PASS on its own. Google Sheet statuses were not changed.

## Pending items this round

| Task | Previous | Files changed | What was fixed | Test evidence | Current | Remaining blocker |
|---|---|---|---|---|---|---|
| Owner filter: Monthly/Custom, half-open, CRM timezone, resolver location (Wave 3) | Partial; resolver could not be autoloaded | `Owner/OwnerReportingPeriod.php`, `OwnerDashboardController.php`, `OwnerDashboardService.php`, `AccountsHomeService.php`, both Owner views | One resolver for dashboard, drill-down page and JSON. Quarterly/Yearly removed. Reversed ranges rejected. | `OwnerReportingPeriodTest` 12/12, `OwnerDashboardTest` 29/29 | PARTIAL | Browser check of the toolbar on desktop, tablet and mobile |
| Owner toolbar redesign | Misaligned | `owner-dashboard.blade.php:71-155`, `owner-dashboard.css:139-290` | Labelled group, matching 38px controls, heartbeat badge separate, period chip, responsive breakpoints | Markup assertions in `OwnerDashboardTest` | NOT VERIFIED (visual) | Needs an isolated browser |
| P&L sync: list, XLSX, CSV and dashboard links | Owner and P&L used separate month logic | `ReportController.php:2216, 2244-2269`, `owner-dashboard.blade.php` links | P&L accepts the Owner period and uses the same cohort | Wave4 Monthly/Custom reconciliation; PostgreSQL 32/32 | PASS (backend) | None |
| T-060 lead sources | PARTIAL (label test failing) | `OwnerDashboardService.php:1097-1146` | Website Form separate. Manual / Other kept separate from Unattributed / Unknown. Unknown leads are not counted as manual. | `OwnerDashboardTest.php:319-351` | PARTIAL | Business decision 1 |
| T-025 Commision earned link | PARTIAL (link test failing) | `owner-dashboard.blade.php:164, 202, 1889` | Link keeps the selected period and opens the same cohort | Wave4 `:658-666` and `:463-485` | PARTIAL | Browser check only |
| T-032 / MSG91 ×3 | FAIL | `Msg91TemplateSyncService.php:63-74, 94-98` | Category check restored. Shared template no longer rewritten by one number's sync. | MSG91 PostgreSQL 13/13 | PARTIAL (Sheet status: Open) | UI and live MSG91 check; business decision 2 |
| T-058 | PARTIAL (10/13) | as above | as above | 13/13 | PARTIAL | Live MSG91 dashboard check |
| C-014 Add Lead preload | FAIL (about 17k clients preloaded) | `ClientController.php:1052-1066, 7315-7431`, `add-lead.blade.php:632-667, 689-694, 1670-1721` | Clients fetched on search only. Prefill data comes from search results. Phone-duplicate hint uses a scoped exact lookup. | `Wave2PostgresAcceptanceTest.php:439-452` (32/32) | PARTIAL | **Browser check needed before release**: select-and-prefill and the phone hint are JavaScript paths |
| PostgreSQL failures (4) | 200/204 | as above | All resolved | 246/246 across 22 suites | PASS | None |
| Duplicate T-012 (Completed rows 44 and 47) | Data issue | none | Reported only | none | NOT VERIFIED | The Sheet owner should renumber |
| 10 Tracker rows without IDs | Data issue | none | Reported only | none | NOT VERIFIED | The Sheet owner should assign IDs |
| Role QA (13 roles) | Automated only | none | none | OwnerPermissions, payment/refund/lead/MSG91 role tests pass | PARTIAL | Browser QA per role in an isolated environment |

## Updated 119-row Sheet audit tally

Only the grades changed by this round's evidence differ from the 1 Dec audit:

- C-014: FAIL → PARTIAL
- T-032: FAIL → PARTIAL
- T-025 and T-060 stay PARTIAL; their failing tests now pass.

| Result | Before | Now |
|---|---|---|
| PASS | 1 | 1 (T-090) |
| PARTIAL | 42 | 44 |
| FAIL | 2 | 0 |
| NOT VERIFIED | 74 | 74 |

Most NOT VERIFIED rows need live or browser checks against their check condition. They were not reopened.

## Business decisions needed

1. **Manual / Other evidence (T-060).** The CRM does not record how a lead was created, so Manual / Other is currently always 0. Filling it needs a recorded creation channel (for example a column set by Add Lead and Import), which is a migration and needs approval.

   The KPI lead-source filter still treats "no integration record" as Manual / Other. Decide whether it should follow the Owner rule.
2. **MSG91 template status display.** Approval is tracked per sender, and that is what controls sending. The template-level status on the templates page stays at its creation value. Decide whether to show an aggregated status and how mixed sender statuses should read.
3. **Custom-range rules to confirm.**
   - The delta compares against the preceding period of equal length.
   - Manager attainment adds the monthly targets and achieved amounts.
   - Custom ranges have no maximum length.
   - The Sales Report quick link stays monthly, using the From month, because that report is monthly-only.
4. **T-064.** The task says "delete" a wrongly approved payment, but it is implemented as an immutable reversal. Confirm this is acceptable.

## Verdict

**APPLICATION NOT READY.**

All automated tests pass: PostgreSQL 246/246 (22 suites) and SQLite 1,000/1,000 executed. But C-014 changed the Add Lead client search and prefill, a core sales workflow, and the Owner toolbar is new UI. Neither has been browser-verified, and 74 Sheet tasks still lack live verification.

It can be marked ready once those two flows pass a browser check in an isolated QA environment, and decisions 1–3 are confirmed.
