# 07 · Release blockers and evidence

**Verdict: BLOCKED — DEPLOYMENT NOT APPROVED.** Production configuration is unverified and no restore has been tested.

Priority: **P0** unsafe to release · **P1** must resolve before owner acceptance · **P2** may be deferred with explicit approval and monitoring.

## 1. Code defects

| ID | Pri | Finding | Evidence |
|---|---|---|---|
| CD-01 | P1 | WhatsApp template token persisted in `whatsapp_messages.raw_payload`; outbound exception messages can log the token-bearing URL | [06](06-sales-whatsapp-security-findings.md) §1 |
| CD-02 | P2 | Invoice list (`InvoiceController::index`) not covered by the duplicate-parent guard; shows the doubled FIN-01 total | [05](05-historical-financial-exception-register.md) FIN-01 |
| CD-03 | P2 | Vendor payment entry against a duplicate parent is not blocked | FIN-01 |
| CD-04 | P2 | Silent failures: unlogged inbound 422s, window-closed API 422s, review-link failures; no delivery-status update path | [06](06-sales-whatsapp-security-findings.md) §3 |
| CD-05 | P2 | `WhatsAppMessage` lacks `$hidden` for `raw_payload` | [06](06-sales-whatsapp-security-findings.md) §2 |

## 2. Business-rule decisions

| ID | Pri | Decision | Recommendation |
|---|---|---|---|
| BR-01 | P1 | Completed-ride-without-approved-payment exception (still in code) | Remove: 0 of 535 real completed rides need it |
| BR-02 | P1 | Sales WhatsApp 24-hour guard (kept unchanged) | Keep pending written provider confirmation; add logging (CD-04) |
| BR-03 | P2 | Can finalized invoices be regenerated? | Define the policy before any FIN correction |

## 3. Historical-data issues (need Accounts/Owner approved correction; isolated by guards)

| ID | Pri | Finding | Can it be isolated for a controlled release? |
|---|---|---|---|
| FIN-01 | **P0 for financial acceptance** | Voucher `2bf6a097` doubled: Booking Profit −₹3,97,000 (May 2026), excess vendor payable ₹4,39,500, double-payment risk | **Yes, partially.** Writes and invoice rendering are blocked; the invoice list and payable views still show it. Operational hold: Accounts must not pay vendor `ea6545d4…` for this voucher until corrected. |
| FIN-02 | P1 | 4 orphan vendor payments, ₹36,000, in Paid Out but not in any booking's cost | Yes. No new orphans can be created; reconciliation only. |
| FIN-03 | P1 | 38 voucher/booking differences (11 voucher higher, 27 lower) | Yes, if regeneration of these invoices is frozen until classified. P&L is not affected. |
| FIN-04 | P2 | Orphan vendor refund ₹0 | Yes |

These do **not** require correction before the code can be deployed, because the guards prevent them from growing. They **do** require correction before the Owner accepts May 2026 P&L, Paid Out, or the affected invoices.

## 4. Production configuration gaps

| ID | Pri | Gap | Evidence |
|---|---|---|---|
| PC-01 | **P0** | Deploy order: old assets deleted first, containers recreated before migrations, `latest` retagged before verification, no backup, health check or rollback; any push to `main` deploys | [02](02-deployment-workflow-risk-analysis.md) |
| PC-02 | **P0** | Production Compose topology unknown (database inside Compose? workers? scheduler? volumes?) | [01](01-production-architecture-inventory.md) items 2, 4-7 |
| PC-03 | **P0** | No verified backup of `storage/` (receipts, invoice PDFs and versions); no restore rehearsal; RTO and RPO unknown | [04](04-backup-restore-rehearsal-plan.md) §1 |
| PC-04 | **P0** | Production migration ledger and deployed SHA unknown | [01](01-production-architecture-inventory.md) items 1, 10 |
| PC-05 | P1 | Duplicate-scheduler risk (no `onOneServer`, file cache) | [01](01-production-architecture-inventory.md) item 5 |
| PC-06 | P1 | Unencrypted Drive backups; `CRM_BACKUP_INCLUDE_ENV=true` may put `.env` in them | [04](04-backup-restore-rehearsal-plan.md) §1 |
| PC-07 | P1 | Customer-like data (26 phone-like and 23 email-like strings) in tracked `booking_reminder_log_extract.txt`, shipped in every Docker image; Docker Hub visibility unknown | [01](01-production-architecture-inventory.md) |
| PC-08 | P1 | No CI test gate; unpinned base images and actions | [02](02-deployment-workflow-risk-analysis.md) |
| PC-09 | P2 | Rollback checklist describes a `git pull` deployment | [deployment-rollback-checklist.md](../../deployment-rollback-checklist.md) |

## 5. External provider dependencies

| ID | Pri | Item |
|---|---|---|
| EX-01 | P1 | Rotate WhatCRM Sales tokens (exposed in logs and dumps) |
| EX-02 | P1 | Written WhatCRM/Meta contract for the Sales account: 24-hour window, webhook event types, status callbacks |
| EX-03 | P1 | Identify external callers of `/api/whatcrm/send-message` |
| EX-04 | P1 | Operations WhatCRM and MSG91 acceptance (carried from Wave 7) |

## 6. Manual browser QA gaps

| ID | Pri | Item |
|---|---|---|
| QA-01 | P1 | Authenticated role walkthroughs at four widths were not run by Claude ([final-release-audit/06](../final-release-audit/06-browser-qa.md)), including the T-088 dropdown, Customer Calls page with approved bookings, Ride Status, and the voucher duplicate-row message |

## Minimum path to "READY FOR CONTROLLED DEPLOYMENT APPROVAL"

1. Operator provides the information in [08](08-production-information-required.md) (PC-02, PC-04).
2. Staging rehearsal of [03](03-safe-deployment-and-rollback-sequence.md) and [04](04-backup-restore-rehearsal-plan.md) passes, with RTO and RPO recorded (PC-01, PC-03).
3. Token rotation scheduled (EX-01), and the owner decides BR-01 and BR-02.
4. FIN-01 vendor payment hold confirmed in writing by Accounts.
5. Owner manual QA (QA-01).
