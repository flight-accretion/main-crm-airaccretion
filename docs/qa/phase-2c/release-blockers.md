# Phase 2C release blockers and historical exceptions

**BLOCKED — DEPLOYMENT NOT APPROVED.** FIN-PAY, FIN-SET, the remaining-payable cap and BR-01 are resolved in the local candidate. Remaining acceptance evidence and decisions are below.

| Classification | Item | Remaining evidence or decision |
|---|---|---|
| PROPOSED ONLY | PC-01 deployment workflow | The active workflow still carries automatic main-branch deployment and unsafe asset, migration and rollback ordering. The Phase 2B workflow proposal needs verified Compose settings, backup and health scripts, a staging rehearsal, and Owner approval before activation. |
| PRODUCTION VERIFICATION REQUIRED | PC-02 and PC-04 release identity and infrastructure | Confirm deployed digest/SHA, redacted Compose topology, DB and migration ledger, storage/mounts, worker/scheduler topology and rollback artifact. |
| PRODUCTION VERIFICATION REQUIRED | PC-03 and SEC-03 backup and restore | Confirm production encryption configuration, PHP AES ZIP support, storage archive coverage, Drive destination and capacity. Rehearse decrypting and restoring database and documents in staging, with timings and record-count/document checks. |
| PRODUCTION VERIFICATION REQUIRED | CI-01 and SEC-02 image privacy | Build and inspect the candidate Docker image in CI/staging. Check Docker Hub visibility and previously published image tags. |
| OWNER DECISION REQUIRED | SEC-01 and SEC-02 historical exposure | Schedule credential rotation with the provider, approve any historical data cleanup, and decide disposition of previously published images and the tracked extract. |
| PRODUCTION VERIFICATION REQUIRED | BR-02 and provider acceptance | Obtain the written Sales WhatsApp 24-hour contract, confirm external caller dependencies, and complete staged Operations WhatCRM/MSG91 provider verification. |
| PRODUCTION VERIFICATION REQUIRED | QA-01 | Owner role-based browser acceptance in staging, including the payment/settlement hold, authorized notes, and Operations workflows. |
| OWNER DECISION REQUIRED | BR-03 and invoice list | Decide policy for regeneration of finalized invoices. The legacy invoice-list totals can still show existing duplicates. |

## Historical financial exceptions

**OWNER DECISION REQUIRED.** Reconcile from a read-only production export before any approved corrections. Values below come from the Phase 2A local snapshot.

| ID | Remaining exception |
|---|---|
| FIN-01 | Duplicate legacy voucher/invoice. Recorded local totals were ₹9,64,000 customer and ₹8,79,000 vendor against ₹4,82,000 and ₹4,39,500 respectively. Accounts and the Owner must resolve parent, payment and invoice history. The new local guards prevent further payments and settlements on ambiguous liabilities. |
| FIN-02 | Four orphan vendor payments totaling ₹36,000 need Accounts reconciliation with receipts. |
| FIN-03 | 38 voucher/booking discrepancies, 11 above and 27 below the referenced booking snapshot, need classification before any invoice correction. |
| FIN-04 | One orphan ₹0 vendor refund needs approved reconciliation. |

The detailed source is the [Phase 2A exception register](../phase-2a/05-historical-financial-exception-register.md). Use the [Phase 2B release blockers](../phase-2b/08-release-blockers.md) and [operator evidence and rehearsal checklist](../phase-2b/10-phase-2c-handover.md) for staging and production acceptance.
