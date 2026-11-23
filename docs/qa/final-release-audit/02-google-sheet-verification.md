# 02 · Google Sheet verification

Source: [Accretion CRM Task & Bug Tracker](https://docs.google.com/spreadsheets/d/10q7VU4jh2NE8rwODuNT6ZF5w87YXS5BTv7e_XsookUU/edit#gid=1560989004), read on 2026-11-23 through the public read-only CSV export. The Sheet was not modified.

## Tabs found

| Tab | gid | Rows with content | Notes |
|---|---|---:|---|
| Tracker | 1560989004 | 90 (80 with a T-ID) | Status: 56 Open, 24 Done, 10 blank |
| Roles | 963830458 | 13 | Role list only, no tasks |
| Sheet2 | 2102340679 | 72 (62 with a T-ID) | Older copy of Tracker (T-001…T-079); superseded |
| Completed | 2086957512 | 43 | All Done; archive IDs C-001…C-025 plus moved T-IDs |

## Sheet hygiene problems (affect acceptance)

- **Duplicate ID:** `T-086` is used for two different tasks — "Operations login: show Operations WhatsApp" (row 87) and "Ride status" (row 89, "Need two status, Unpaid + Ride status").
- **Empty rows:** T-071 to T-079 and T-081 have an ID but no requirement or status. They cannot be accepted until the requirement is recovered.
- **Generic titles:** several rows are titled only "Ride status" (T-001, T-086 row 89, C-024), so the acceptance target must come from the description.

## How the Codex Wave 7 verdicts were checked

Codex's [02-task-tracker-verification.md](../wave7/02-task-tracker-verification.md) assigns a verdict per task. For the 80 Tracker tasks:

| Codex verdict | Count |
|---|---:|
| VERIFIED DONE | 12 |
| PARTIALLY DONE | 33 |
| NOT VERIFIED | 26 |
| BLOCKED | 7 |
| OUT OF CURRENT RELEASE SCOPE | 2 |

**Evidence quality concern:** many rows cite the same generic code and test for unrelated requirements. Example: "Use Title Case for status labels", "Lead description in calendar", "Unassigned option in sales rep dropdown" and "Reschedule filter shows completed rides" all cite `LeadStatusTransitionService.php` with `PaidBookingVisibilityPostgresTest / Wave2LeadStatusPostgresAcceptanceTest`. These tests do not exercise those UI behaviours. Treat such verdicts as unproven.

## Independent re-verification by this audit

Eight high-risk tasks were re-checked against code and isolated PostgreSQL runs:

| Task | Requirement (Sheet check condition, summarised) | Finding |
|---|---|---|
| T-026 | First payment (partial/full) counts full amount once; second installment not counted again | **CONFIRMED.** Cross-module trace: October achievement 28,700, November none. Incentive, Target, KPI export and Sales Report agree. |
| T-044 | P&L counts full service amount once on first payment | **CONFIRMED.** Chargeable 32,000 (after 1,000 refund) while cash was a 16,500 partial. |
| T-048 | Title exactly "Commision earned" (user spelling), click opens P&L | **CONFIRMED.** [owner-dashboard.blade.php:127](../../../resources/views/admin/pages/dashboards/owner-dashboard.blade.php#L127), link to `admin.report.profit-loss`. Value/subtitle unchanged. |
| T-050 | Owner can do everything Super Admin can; no read-only alerts | **PARTIAL.** Code grants it (Owner → Super Admin mapping, `OwnerReadOnly` deleted). Interactive staff edit and module walkthrough NOT RUN. |
| T-061 | Super Admin deletes a wrong approved payment; other 3 intact; removed from all surfaces | **PARTIAL by design.** Implemented as non-destructive reversal (history kept, effective totals exclude it). Literal delete conflicts with financial-history rules — needs Owner acceptance of the reversal approach. |
| T-064 | Sales Follow-up filter shows matching leads | **CONFIRMED (code + test).** Business-status rule; 10/11 no longer hides paid bookings. |
| T-069 | One Booking Profit formula on all Accounts screens | **CONFIRMED.** Trace: 2,000 in P&L service, P&L report row, invoice view and Owner dashboard. |
| T-088 | 10/11 shown **only** when payment approved | **NOT MET — Codex marked VERIFIED DONE.** [LeadStatusTransitionService.php:137-145](../../../app/Services/LeadStatusTransitionService.php#L137-L145) returns 10 and 11 for unpaid leads, and neither `assertManualTransition()` nor [status-select.blade.php](../../../resources/views/admin/pages/follow-ups/partials/status-select.blade.php) gates them. |

All other tasks keep the Codex verdict and are marked "Not independently re-verified" below. No Sheet "Done" status was accepted as proof.

## Tracker table

| Row | Task | Title | Sheet status | Codex Wave 7 verdict | Independent check (this audit) |
|---:|---|---|---|---|---|
| 2 | T-001 | Ride status | Open | PARTIALLY DONE | Not independently re-verified |
| 3 | T-002 | Auto-fill WhatsApp number from phone number during lead and client creation | Done | NOT VERIFIED | Not independently re-verified |
| 4 | T-003 | Remove Create Lead button from Add Lead Follow-up & Assignment section | Done | NOT VERIFIED | Not independently re-verified |
| 5 | T-004 | Set Daily Work Done dashboard background to white | Done | NOT VERIFIED | Not independently re-verified |
| 6 | T-005 | Move Extra Services out of Add Follow Up and into Products, Services & Requirements | Done | PARTIALLY DONE | Not independently re-verified |
| 7 | T-006 | Extra Services input box has a CSS issue | Done | PARTIALLY DONE | Not independently re-verified |
| 8 | T-007 | Cancelled Queue table has old design, horizontal scrolling and poor UI | Open | NOT VERIFIED | Not independently re-verified |
| 9 | T-008 | Add vendor follow-up purpose options and exempt Refund from service-date validation | Done | VERIFIED DONE | Not independently re-verified |
| 10 | T-009 | Make Lead Tracking Client Name search case-insensitive | Done | NOT VERIFIED | Not independently re-verified |
| 11 | T-010 | Profit/Loss report shows all zeros for Accounts login | Open | PARTIALLY DONE | Not independently re-verified |
| 12 | T-011 | Vendor Report Excel and CSV exports fail | Open | PARTIALLY DONE | Not independently re-verified |
| 13 | T-012 | Customer refund pending card differs between tabs | Done | VERIFIED DONE | Not independently re-verified |
| 14 | T-013 | Allow manual city entry with case-insensitive matching and dynamic city creation | Done | VERIFIED DONE | Not independently re-verified |
| 15 | T-014 | Use one shared CSS across all logins and all table pages | Open | OUT OF CURRENT RELEASE SCOPE | Not independently re-verified |
| 17 | T-016 | Allow Superadmin to add and delete individual and company-wide templates | Done | PARTIALLY DONE | Not independently re-verified |
| 18 | T-017 | Define which statuses should be visible to which roles | Open | BLOCKED | Not independently re-verified |
| 19 | T-018 | Auto-cancel DNP leads older than 30 days and show cancelled leads in View DNP dashboard | Done | PARTIALLY DONE | Not independently re-verified |
| 21 | T-020 | Sales Conversion KPI excludes leads created through Daily Outreach | Done | VERIFIED DONE | Not independently re-verified |
| 22 | T-021 | Sales Conversion KPI payment date has no lower bound for the reporting period | Done | PARTIALLY DONE | Not independently re-verified |
| 24 | T-023 | Recheck Work Done Today (Operations) Review and Vendor follow-up counts against recorded … | Done | PARTIALLY DONE | Not independently re-verified |
| 25 | T-024 | Check whether incorrectly imported attendance can be edited or replaced | Done | VERIFIED DONE | Not independently re-verified |
| 26 | T-025 | Allow Superadmin to add Accounts Executives with manager-level rights | Done | VERIFIED DONE | Not independently re-verified |
| 27 | T-026 | Check earned incentive attribution, count-once and cross-month edge cases | Done | VERIFIED DONE | CONFIRMED · trace: Oct 28,700 counted once, Nov none; incentive = target = KPI = sales report |
| 29 | T-028 | Add pagination to all HR dashboard tables | Open | PARTIALLY DONE | Not independently re-verified |
| 30 | T-029 | Intermittent CRM page-change/loading glitches, including Refunds filter issue | Open | PARTIALLY DONE | Not independently re-verified |
| 33 | T-032 | Review Queue pending review missing from dashboard and filter counts | Open | PARTIALLY DONE | Not independently re-verified |
| 34 | T-033 | Lock Product, Service and Travel Details after approved payment | Open | PARTIALLY DONE | Not independently re-verified |
| 35 | T-034 | Refund notifications not working on WhatsApp and email | Open | BLOCKED | Not independently re-verified |
| 36 | T-035 | Lock Product and Service after approved payment; keep Extra Services addable by Sales | Open | PARTIALLY DONE | Not independently re-verified |
| 37 | T-036 | Allow multiple products and services on a lead | Open | PARTIALLY DONE | Not independently re-verified |
| 38 | T-037 | Customer refund pending card shows 3 but Customer refunds table is empty | Open | PARTIALLY DONE | Not independently re-verified |
| 39 | T-038 | Waiting approval card shows 6; 3 vendor rows visibly labelled Waiting approval | Open | PARTIALLY DONE | Not independently re-verified |
| 40 | T-039 | Add Services and Extra Services management section | Open | NOT VERIFIED | Not independently re-verified |
| 41 | T-040 | Ensure Exceptional Dashboard access for Operations and add notification counter | Open | PARTIALLY DONE | Not independently re-verified |
| 44 | T-043 | Owner dashboard: show achieved/assigned target figures and visual progress | Open | PARTIALLY DONE | Not independently re-verified |
| 45 | T-044 | Count full service amount in Profit & Loss report for partial or full payments | Open | VERIFIED DONE | CONFIRMED · P&L chargeable is full booking (32,000 after refund) independent of 16,500 partial cash |
| 46 | T-045 | Profile and Settings are not functional | Open | NOT VERIFIED | Not independently re-verified |
| 48 | T-047 | Profit/Loss filters reported not working and code shown | Open | PARTIALLY DONE | Not independently re-verified |
| 49 | T-048 | Rename Owner Dashboard card and link it to Profit/Loss report | Open | VERIFIED DONE | CONFIRMED · exact label "Commision earned" (blade line 127) and P&L link; Chrome render at 4 widths |
| 50 | T-049 | Show monthly data on Owner Dashboard Sales graph | Open | PARTIALLY DONE | Not independently re-verified |
| 51 | T-050 | Give Owner the full Superadmin rights without limitations | Open | VERIFIED DONE | PARTIAL · code: Owner maps to Super Admin (UserType::authorizationRole), OwnerReadOnly removed; UI walkthrough NOT RUN |
| 52 | T-051 | Owner Dashboard incoming lead-source data reported incorrect | Open | NOT VERIFIED | Not independently re-verified |
| 53 | T-052 | Add Instagram as an Owner Dashboard incoming lead source | Open | NOT VERIFIED | Not independently re-verified |
| 55 | T-054 | Make Owner Dashboard Automation health accurate from logs and show failure details | Open | PARTIALLY DONE | Not independently re-verified |
| 56 | T-055 | Rename Owner Dashboard Active Bookings card to Bookings and combine payment bookings | Open | PARTIALLY DONE | Not independently re-verified |
| 57 | T-056 | Verify Owner Dashboard 'Rides today' / 'Rides next 48h' (24 / 30): suspected mismatch wit… | Open | BLOCKED | Not independently re-verified |
| 58 | T-057 | Verify Owner Dashboard Attendance today 0 / 0 / 0 for accuracy | Open | BLOCKED | Not independently re-verified |
| 59 | T-058 | Verify Owner Dashboard Average team KPI score 0 (Today, 06 Nov) against the KPI dashboard… | Open | BLOCKED | Not independently re-verified |
| 60 | T-059 | Sales Manager dashboard toolbar CSS/layout issue | Open | NOT VERIFIED | Not independently re-verified |
| 61 | T-060 | New-tab sign-in returns the last session's account | Open | NOT VERIFIED | Not independently re-verified |
| 62 | T-061 | Allow Superadmin to delete a wrongly approved payment from a lead | Open | PARTIALLY DONE | CONFIRMED PARTIAL · non-destructive reversal, not literal delete (conflicts with history rules) |
| 63 | T-062 | Owner dashboard: company and salesperson sales by product | Open | NOT VERIFIED | Not independently re-verified |
| 64 | T-063 | View Leads keeps multiple date-filter chips visible | Done | PARTIALLY DONE | Not independently re-verified |
| 65 | T-064 | View Leads: Sales Follow-up filter shows "No matching leads" (0 of 0) | Done | PARTIALLY DONE | CONFIRMED (code) · Ride Status/visibility use business status; 10/11 activity no longer hides paid bookings |
| 66 | T-065 | Remove Ride Status button from Accounts team login | Open | PARTIALLY DONE | Not independently re-verified |
| 67 | T-066 | Avg time to process summary card shows "--" | Done | NOT VERIFIED | Not independently re-verified |
| 68 | T-067 | Waiting approval summary card reported as incorrect | Done | PARTIALLY DONE | Not independently re-verified |
| 69 | T-068 | Ride call notes show discount (Total 17,000) but invoice shows full 18,000 with no discou… | Done | PARTIALLY DONE | Not independently re-verified |
| 70 | T-069 | Booking Profit/Loss Showing Different Values Across Accounts Login | Done | VERIFIED DONE | CONFIRMED · trace: Booking Profit 2,000 equal in P&L service, P&L report row, invoice view, Owner |
| 71 | T-070 | Google Chat thread-reply notifications missing across all logins | Done | PARTIALLY DONE | Not independently re-verified |
| 72 | T-071 | (empty) | — | NOT VERIFIED | Not independently re-verified |
| 73 | T-072 | (empty) | — | NOT VERIFIED | Not independently re-verified |
| 74 | T-073 | (empty) | — | NOT VERIFIED | Not independently re-verified |
| 75 | T-074 | (empty) | — | NOT VERIFIED | Not independently re-verified |
| 76 | T-075 | (empty) | — | NOT VERIFIED | Not independently re-verified |
| 77 | T-076 | (empty) | — | NOT VERIFIED | Not independently re-verified |
| 78 | T-077 | (empty) | — | NOT VERIFIED | Not independently re-verified |
| 79 | T-078 | (empty) | — | NOT VERIFIED | Not independently re-verified |
| 80 | T-079 | (empty) | — | NOT VERIFIED | Not independently re-verified |
| 82 | T-081 | (empty) | — | NOT VERIFIED | Not independently re-verified |
| 83 | T-082 | Edit Services on lead: 'selected service_ids.0 is invalid' when Service left empty; Servi… | Open | NOT VERIFIED | Not independently re-verified |
| 84 | T-083 | Remove Extra services from Add Follow Up form; keep it only in lead Edit Services | Open | PARTIALLY DONE | Not independently re-verified |
| 85 | T-084 | Add Follow-up History: show payment statuses and per-entry Next Follow-up date/time; Not … | Open | NOT VERIFIED | Not independently re-verified |
| 86 | T-085 | Skyrack call summary: auto-pick Follow-up date, Service date and Product only when provid… | Open | PARTIALLY DONE | Not independently re-verified |
| 87 | T-086 | Operations login: show Operations WhatsApp | Open | PARTIALLY DONE | Not independently re-verified |
| 89 | T-086 (duplicate ID) | Ride status | Open | BLOCKED | Not independently re-verified |
| 90 | T-087 | Skyrack call summary: green Synced / red Not synced status tag for CRM push | Open | OUT OF CURRENT RELEASE SCOPE | Not independently re-verified |
| 91 | T-088 | Sales Follow-up and Close Follow-up statuses should show only on leads with payment appro… | Open | VERIFIED DONE | NOT MET · allowedSalesStatuses() offers 10/11 on unpaid leads (LeadStatusTransitionService.php:137-145); no gate in status-select |
| 92 | T-089 | Remove Cancel Lead button from Add Follow Up page in lead | Open | NOT VERIFIED | Not independently re-verified |
| 93 | T-090 | Payment gateway ID should be searchable in Accounts team login | Open | BLOCKED | Not independently re-verified |

## Completed tab

The 43 Completed rows (C-001…C-025 and moved T-IDs) were not independently re-verified. Codex verdicts for them are in [02-task-tracker-verification.md](../wave7/02-task-tracker-verification.md#completed); most are NOT VERIFIED or PARTIALLY DONE because the archive titles are generic or UI-only.

## Limitations

- Read-only CSV export; cell comments, formatting and hidden columns were not visible.
- UI-only acceptance criteria (layout, button visibility, labels) need authenticated browser walkthroughs, which were NOT RUN (see [06](06-browser-qa.md)).
