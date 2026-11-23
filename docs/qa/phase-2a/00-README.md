# Phase 2A · Production architecture, deployment safety and data preservation

**Release status: BLOCKED — DEPLOYMENT NOT APPROVED.**

This phase is an audit only. No code, workflow, database, Sheet or Git change was made. No production host, production database, Docker daemon or provider was accessed: **no approved read-only production access was available to this audit.** Every production fact below is either taken from repository files (marked *repo*) or marked **NOT VERIFIED** with the exact command an authorized operator can run (see [08](08-production-information-required.md)).

Read-only data checks ran on the local development copy (`webaccertionaviationdb`) inside `BEGIN … SET TRANSACTION READ ONLY … ROLLBACK`, cutoff 2026-11-23 12:12. Production may differ.

## Test status carried in from Phase 1 (verified, not re-run in 2A)

| Run (final candidate after Phase 1) | Tests | Result |
|---|---:|---|
| Full suite, SQLite bootstrap | 1,060 | 0 failures, 0 errors, 215 skipped (PostgreSQL-only) |
| Full suite, isolated QA PostgreSQL | 1,060 (9,033 assertions) | 0 failures, 0 errors, 0 skipped |

Phase 2A changed no code, so these results still apply to the working tree.

## Documents

1. [Current production architecture inventory](01-production-architecture-inventory.md)
2. [Deployment workflow risk analysis](02-deployment-workflow-risk-analysis.md)
3. [Proposed safe deployment and rollback sequence](03-safe-deployment-and-rollback-sequence.md)
4. [Backup and restore rehearsal plan](04-backup-restore-rehearsal-plan.md)
5. [Historical financial exception register](05-historical-financial-exception-register.md)
6. [Sales WhatsApp credential and security findings](06-sales-whatsapp-security-findings.md)
7. [Release blockers and evidence](07-release-blockers.md)
8. [Exact production information still required](08-production-information-required.md)

## Phase 1 items preserved (not modified in 2A)

Automated-lead Active on customer enquiry; reopened-lead terminal rule; Operations eligibility for Approved (8); paid booking Ride Status visibility; T-088; Customer Calls PostgreSQL fix; fee-deducted Sales Target/Incentive; Booking Profit; invoice versions and financial safeguards. The Sales WhatsApp 24-hour guard is unchanged.

**Owner decision still open:** the completed-ride-without-approved-payment exception in `LeadStatusTransitionService::allowedSalesStatuses()`. Local data: 535 of 535 completed rides have an approved payment, so the exception matches no real record. **Recommendation: remove it** (one block plus one test expectation). It has not been changed.
