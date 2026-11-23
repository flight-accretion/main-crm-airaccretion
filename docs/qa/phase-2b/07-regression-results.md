# 07 · Regression results (Phase 2B closure)

All suites were run **sequentially**, never in parallel. QA PostgreSQL means the isolated database `accretion_wave1_qa` (`CRM_WAVE1_QA_ROOT=tests/Support/.wave1-qa-runtime`). No production database was touched. PHPUnit 9.6.34, PHP 8.2.

## 1. Full suites, before the closure redactor fix

| Suite | Tests | Passed | Failed | Errors | Skipped | Assertions | Duration |
|---|---|---|---|---|---|---|---|
| SQLite (default) | 1073 | 853 | 0 | 0 | 220 | 25,218 | 3:19 |
| QA PostgreSQL | 1073 | 1073 | 0 | 0 | 0 | 29,342 | 9:21 |

The 220 SQLite skips are the PostgreSQL-only tests, which skip themselves without the QA database. All of them run in the QA PostgreSQL suite.

Earlier (parallel) attempt: one backup-lock failure was caused by the two runs sharing `storage/framework/crm-backup.lock`. It was fixed by isolating `storage_path` in `BackupProtectionTest`. Runs are now sequential only.

## 2. Full suites, after the closure redactor fix

The post-fix sequential run (`SecretRedactor` encoded variants plus the new `SecretRedactorTest`) is recorded in §2a. A suite is reported only once it has finished.

### 2a. Post-fix result

| Suite | Tests | Passed | Failed | Errors | Skipped | Assertions | Duration |
|---|---|---|---|---|---|---|---|
| SQLite (default) | 1083 | 863 | 0 | 0 | 220 | 25,331 | 2:48 |
| QA PostgreSQL | 1083 | 1083 | 0 | 0 | 0 | 29,455 | 4:48 |

The 10 additional tests are the 6 in `SecretRedactorTest` and the 4 new backup tests.

**This is the final state of the closure.**

## 3. Targeted suites

| Area | File | Result |
|---|---|---|
| Redaction edge cases | `tests/Unit/SecretRedactorTest.php` | 6/6, 99 assertions. Failing-first: 2 failed before the fix (URL-encoded `%3Ftoken%3D`, urlencoded/JSON-escaped secret) |
| WhatsApp credential redaction | `tests/Feature/WhatsApp/WhatsAppCredentialRedactionPostgresTest.php` | 5/5, 81 assertions (QA PG) |
| Docker build context | `tests/Unit/DockerBuildContextTest.php` | 3/3, 20,193 assertions |
| Backup protection | `tests/Feature/BackupProtectionTest.php` | 9/9, 49 assertions |
| Phase 1 business rules | `tests/Feature/Phase1ReleaseBlockersPostgresTest.php` | 13/13 inside the QA PG full run |

### Redaction coverage

The coverage spans these tests: unit (6), feature (5), and `SafeLogContext`.

| Area | Covered |
|---|---|
| Sales text and template (send / template tokens) | ✅ |
| Operations text / template | ✅ |
| Query-string `?token=`, `&TOKEN=`, URL-encoded `%3Ftoken%3D` | ✅ |
| Bearer / Authorization header | ✅ |
| Nested JSON payload keys; audit fields (`sendTo`, template name, `wamid`) kept | ✅ |
| Provider responses echoing the token | ✅ |
| Exceptions (`SecretRedactor::message`) | ✅ |
| External API controller, AI reply, review, assignment log paths | ✅ |
| URL-encoded / rawurlencoded / JSON-escaped (`\/`) secret values | ✅ (fixed in closure) |
| Partial leak through truncation (redact before cutting at 500 chars) | ✅ |
| Malformed / host-less / multi-line strings | ✅ |
| Short values (under 8 chars) not treated as secrets | ✅ |

Historical messages and `raw_payload` rows were **not** altered, and credentials were not rotated.

## 4. Vendor payment guard (proposal)

The proposed test is run against current code: 3 FAIL (the bypass reproduced) and 2 pass (single-parent partial payments, multi-vendor voucher). The bypass reproduction paid ₹8,68,000 against a real liability of ₹4,34,000.

The patch was **not applied, even temporarily**, so the with-patch result is **NOT RUN**. `VendorPaymentController.php` SHA-256 is unchanged at `055776be…6cacd`. See [09](09-vendor-payment-guard-proposal.md).

## 5. Docker

**NOT RUN.** The `docker` command is not available on this machine. The allowlist is verified only by `DockerBuildContextTest`, which evaluates `.dockerignore` rules (last match wins, `**/`) against the real working tree:
- included: app code, `composer.*`, `artisan`;
- excluded: `.env*`, `**/*.sql`, `*.dump`, `*.bak`, `vendor/`, `node_modules/`, `storage/logs`, sessions, cache, `storage/app/**` private files, `booking_reminder_log_extract.txt`, `.git`, `tests/`, `docs/`.

A real `docker build` is required in CI or staging (CI-01).

## 6. Backup: the 10 points

| # | Point | Evidence | Result |
|---|---|---|---|
| 1 | Encryption failure prevents upload | `test_encryption_failure_prevents_any_upload` | ✅ |
| 2 | Missing passphrase fails safely (required mode exits 1, no upload; optional mode warns "NOT encrypted") | 2 tests | ✅ |
| 3 | `.env` disabled by default; never in an unencrypted archive | `.env.example` `CRM_BACKUP_INCLUDE_ENV=false`; test | ✅ |
| 4 | Storage coverage (invoice versions, receipts; earlier backups excluded); opt-in | 2 tests | ✅ |
| 5 | Integrity (SHA-256 in manifest, `crm:backup-verify`) | test | ✅ |
| 6 | Wrong passphrase rejected | test | ✅ |
| 7 | Tampered archive rejected | test | ✅ |
| 8 | Manifest pairing (a manifest from another run is rejected) | test | ✅ |
| 9 | No overwrite / delete of existing backups | test | ✅ |
| 10 | Lock isolation (a second concurrent run does nothing) | test | ✅ |
| — | Production PHP AES-256 ZIP support | local libzip 1.7.1 supports it; production **NOT VERIFIED** (command in [10](10-phase-2c-handover.md)) | ⚠️ |

**No restore rehearsal has been performed.** `crm:backup-verify` proves integrity, not restorability. The rehearsal is in the staging checklist ([10](10-phase-2c-handover.md) §B).

## 7. Preserved business logic

The full QA PG suite stayed green, including Phase 1, Wave 2 and the Sales/Operations suites. No change was made to:
- Sales Target fee deductions, the incentive formulas, the first-approved-payment cohort, or Booking Profit;
- the Lead Initiated/Active rules, the reopened-lead terminal rule, or T-088;
- Operations approved-payment eligibility or Owner permissions;
- the Sales WhatsApp provider set-up and its 24-hour guard, or the Operations shared inbox.

The completed-ride-without-payment exception is still present; its removal is only proposed (BR-01).
