# 08 · Release blockers

**Final status: IMPLEMENTED LOCALLY — PRODUCTION VERIFICATION PENDING.** Deployment is **not** approved: the production configuration and a complete backup/restore rehearsal are unverified.

## P0: unsafe to release

| ID | Blocker | Needed |
|---|---|---|
| PC-01 | Active `deploy.yml` still deletes old assets first, restarts containers before migrations, retags `latest` early, and has no backup, health gate or rollback; a push to `main` deploys | Owner approval of [05](05-deployment-workflow-proposal.md), placeholders filled from the real Compose file, staging rehearsal |
| PC-02 | Production Compose topology, deployed SHA and migration ledger unknown | Operator output from [phase-2a/08](../phase-2a/08-production-information-required.md) |
| PC-03 | No encrypted backup configured, documents not yet included, no restore rehearsal | Set `CRM_BACKUP_ENCRYPTION_PASSWORD`; confirm disk space and quota, then `CRM_BACKUP_INCLUDE_STORAGE=true`; rehearse restore using `crm:backup-verify` ([04](04-backup-implementation.md)) |
| FIN-PAY | **Duplicate vendor payable can be paid twice** through `POST /admin/vendor-payments` (reproduced) | Approve the targeted guard in [09](09-vendor-payment-guard-proposal.md) (failing-first test ready); until then, written FIN-01 payment hold |

## P1: before owner acceptance

| ID | Item |
|---|---|
| SEC-01 | Rotate the WhatCRM Sales tokens (they are in logs and database dumps); then the approved historical `raw_payload` cleanup ([02](02-credential-redaction.md)) |
| SEC-02 | Docker Hub visibility check; old image tags containing `booking_reminder_log_extract.txt`; decision on removing the file from Git (and optionally its history) ([03](03-docker-image-privacy.md)) |
| SEC-03 | Confirm AES ZIP support inside the production PHP image (command in [10](10-phase-2c-handover.md)) |
| FIN-01…04 | Accounts/Owner reconciliation ([phase-2a/05](../phase-2a/05-historical-financial-exception-register.md)) |
| BR-01 | Owner decision: remove the completed-ride-without-payment exception (patch ready in [06](06-historical-financial-safeguards.md)) |
| BR-02 | Sales WhatsApp 24-hour guard: written provider contract (kept unchanged) |
| QA-01 | Owner manual browser QA by role |
| FIN-SET | Ride cancellation creates one vendor settlement per parent row; a duplicated vendor can be settled twice (not patched, see [09](09-vendor-payment-guard-proposal.md) §2) |
| CI-01 | A real `docker build` of the allowlisted context in CI (not run locally: Docker unavailable) |

## P2: may be deferred with approval and monitoring

Invoice list showing the FIN-01 doubled total; finalized-invoice regeneration policy; inbound webhook 422 and window-closed logging; delivery-status callbacks (need the provider contract); duplicate-scheduler protection (`onOneServer`).

## Separation

| Requires historical data correction (approval) | Safely isolated for a controlled release |
|---|---|
| FIN-01 doubled voucher/invoice, FIN-02 orphan payments, FIN-03 mismatches, FIN-04 orphan refund, token values in old `raw_payload` rows and backups | New credential leaks (redaction), image contents (allowlist), unencrypted backups (opt-in encryption), double payment of duplicates (**only once the guard is approved**), voucher/invoice duplicate guards |
