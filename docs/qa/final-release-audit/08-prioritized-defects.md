# 08 · Prioritized defects and release verdict

## Release verdict: BLOCKED — CONFIRMED RISKS REMAIN

The financial calculations themselves reconcile and the existing fee-deducted Sales Target and Incentive rules are preserved. Release is blocked by the deployment process, unverified production infrastructure, one unapproved change to working Sales WhatsApp, and historical financial records that need an approved reconciliation.

## P0 — release blockers

| ID | Defect | Evidence | Minimal fix (not applied) |
|---|---|---|---|
| REL-01 | Deploy runs migrations **after** new containers take traffic, deletes old public assets first, has no backup gate, health gate or rollback; any push to `main` deploys | [deploy.yml:74, 83-85](../../../.github/workflows/deploy.yml#L74) | Record previous digest/assets; backup + verify; one-off migrate container before `up`; health check; restore on failure. Rehearse in staging first |
| REL-02 | Production Compose, workers/scheduler, backup and restore are unverified | `docker-compose.prod.yml` not in repository; no restore evidence | Obtain redacted effective Compose config; perform a timed restore rehearsal |
| FIN-01 | Voucher `2bf6a097…` / `INV-2026-06-0015`: invoice and vendor payable doubled (9,64,000 / 8,79,000 vs 4,82,000 / 4,39,500); Booking Profit −3,97,000 in May 2026 cohort | [05](05-data-integrity-and-migrations.md); render/save guards present | Owner + Accounts approved correction with backup and audit record; then regenerate a saved V1. Until then keep the voucher and invoice on hold |

## P1 — must decide or fix before release

| ID | Issue | Evidence | Recommendation |
|---|---|---|---|
| WA-01 | **Sales WhatsApp behaviour changed**: free-text sends now refused outside a 24 h customer window. Baseline had no such check; legacy tests were edited to seed a recent customer message | [WhatCrmOutboundMessageService.php:269-284](../../../app/Services/WhatCrmOutboundMessageService.php#L269-L284) | Owner to confirm whether the Sales WhatCRM account enforces a 24 h window. If not, scope the guard to the Operations channel only and restore the original Sales tests |
| LS-01 | Unassigned automated leads (Instagram, email, IVR, NA repair, WhatCRM) start Initiated; baseline started Active. Six tests fail | [LeadStatusTransitionService.php:97-109](../../../app/Services/LeadStatusTransitionService.php#L97-L109) | Owner decision; then align either code or the six tests (not both blindly) |
| ST-01 | **T-088 not met** (Codex marked VERIFIED DONE): Sales Follow-up/Close Follow-up offered on unpaid leads | [LeadStatusTransitionService.php:137-145](../../../app/Services/LeadStatusTransitionService.php#L137-L145); no gate in `assertManualTransition()` or [status-select.blade.php](../../../resources/views/admin/pages/follow-ups/partials/status-select.blade.php) | Remove 10/11 from the unpaid list in `allowedSalesStatuses()`; add a PG test for both dropdown and POST |
| FIN-02 | Four orphan vendor payments (36,000) and orphan vendor refund `d47c077f…` | [05](05-data-integrity-and-migrations.md) | Read-only production export with receipts; Accounts reconciliation; no automatic reassignment |
| FIN-03 | 10 vouchers whose customer total exceeds the booking snapshot; some finalized invoices show balances on fully paid bookings | previous read-only audit | Classify each before any correction or regeneration |
| OPS-01 | Operations eligibility excludes status 8 (Approved), so approved bookings are usually ineligible for Operations assignment (baseline behaviour) | [OperationsLeadEligibilityService.php](../../../app/Services/Operations/OperationsLeadEligibilityService.php) | Owner decision |

## P2 — fix soon / housekeeping

| ID | Issue | Evidence |
|---|---|---|
| INV-01 | Invoice list (`index`) is not covered by the duplicate-parent guard and still shows the doubled legacy total | [InvoiceController.php:67](../../../app/Http/Controllers/InvoiceController.php#L67) used only by render/write endpoints |
| INV-02 | Finalized invoices can be regenerated; policy undefined | `regenerateInvoice()` |
| RS-01 | Paid booking whose latest follow-up is a rejected later payment (status 9) is hidden from Ride Status default | `RideController::rideStatus()` business-status list 1–8 |
| UR-01 | Upcoming Rides and calendar status filters use `whereHas('enquiry.latestFollowup')`, which matches any historical follow-up, not only the latest | `RideController` upcoming/calendar filters |
| UI-01 | Status dropdown defense-in-depth filter changes `$allowedStatusOptions` after `$visibleStatusOptions` is computed | status-select.blade.php lines 25-70 |
| FIN-04 | Explicit ₹0 bookings now stay ₹0 in sales amount (baseline used service − discount); 0 local rows | `SalesAmountCalculator::grossTotalForFollowup()` |
| SH-01 | Sheet: duplicate `T-086`; empty T-071…T-079, T-081 | [02](02-google-sheet-verification.md) |
| QA-01 | Many Codex "VERIFIED DONE/PARTIAL" Sheet verdicts cite generic tests that do not exercise the task | [02](02-google-sheet-verification.md) |
| HK-01 | `wave1-financial-audit.csv` (grep output) in the repository root; 27 pre-existing trailing-whitespace findings | `git status`, `git diff --check` |

## What is verified and should be kept

- Fee-deducted Sales Target = Incentive basis = Sales Report = KPI export; count-once by first approved payment month.
- Booking Profit formula and its consistency across P&L, P&L report, invoice view and Owner Dashboard.
- Financial history protections, payment reversals, concurrent payment decisions, voucher history and duplicate-parent guards, invoice version immutability.
- Paid booking visibility after Sales/Close Follow-up; cancelled rides no longer leak into reminders.
- Owner Dashboard "Commision earned" (T-048) and Booking Profit cards; responsive layout at four widths.

## Recommended next steps (stop point for Owner review)

1. Owner decisions: WA-01, LS-01, OPS-01, RS-01, INV-02, FIN-04.
2. Approve the minimal fix for ST-01 (and WA-01 if the Sales window is not required).
3. Approve the deployment-workflow redesign and staging rehearsal (REL-01, REL-02).
4. Approve the FIN-01…FIN-03 reconciliation plan with Accounts.
5. Owner manual QA using [06](06-browser-qa.md).

No code, database, Sheet or Git changes were made in this audit.
