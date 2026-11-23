# 01 · Phase 2B changed-file register

All changes are local and uncommitted. Several files already carried earlier (Waves 1–7 / Phase 1) uncommitted changes; only the Phase 2B edits are described here.

| File | Status | Phase 2B change | Detail |
|---|---|---|---|
| `app/Support/SecretRedactor.php` | new | Credential masking helper | [02](02-credential-redaction.md) |
| `app/Support/SafeLogContext.php` | modified | Strings and exception messages pass through `SecretRedactor` | [02](02-credential-redaction.md) |
| `app/Services/WhatCrmOutboundMessageService.php` | modified | Stored and returned request/response copies redacted; provider requests unchanged | [02](02-credential-redaction.md) |
| `app/Services/Review/ReviewWhatsAppService.php` | modified | 3 log statements use `SecretRedactor::message()` | [02](02-credential-redaction.md) |
| `app/Services/WhatsAppAiReplyService.php` | modified | 2 error writes (batch row + log) redacted | [02](02-credential-redaction.md) |
| `app/Services/WhatCrmAssignmentCustomerMessageService.php` | modified | `storeError` and log redacted | [02](02-credential-redaction.md) |
| `.dockerignore` | modified | Allowlist build context | [03](03-docker-image-privacy.md) |
| `app/Services/Backup/BackupArchiveProtector.php` | new | Encryption, document archive, integrity inspection | [04](04-backup-implementation.md) |
| `app/Console/Commands/BackupCrm.php` | modified | Encryption gate, `.env` only when encrypted, optional documents archive, verification, manifest, extra uploads; `createDatabaseDump` protected; `code_root` | [04](04-backup-implementation.md) |
| `app/Console/Commands/VerifyCrmBackup.php` | new | `crm:backup-verify` (read-only) | [04](04-backup-implementation.md) |
| `config/crm_backup.php` | modified | New opt-in keys | [04](04-backup-implementation.md) |
| `config/services.php` | modified | `google_drive_backup.storage_folder_id` | [04](04-backup-implementation.md) |
| `.env.example` | modified | `CRM_BACKUP_INCLUDE_ENV=false`; new keys documented, empty | [04](04-backup-implementation.md) |
| `tests/Feature/WhatsApp/WhatsAppCredentialRedactionPostgresTest.php` | new | 5 tests (failed 5/5 before the fix) | [02](02-credential-redaction.md) |
| `tests/Unit/DockerBuildContextTest.php` | new | 3 tests (failed 3/3 before the fix) | [03](03-docker-image-privacy.md) |
| `tests/Feature/BackupProtectionTest.php` | new | 9 tests (closure added: encryption failure blocks upload, manifest pairing, no overwrite/delete, lock) | [04](04-backup-implementation.md) |
| `tests/Unit/SecretRedactorTest.php` | new (closure) | 6 edge-case tests; 2 failed before the encoded-variant fix | [07](07-regression-results.md) |
| `app/Support/SecretRedactor.php` (closure) | modified | Also masks URL-encoded `%3Ftoken%3D…` and urlencoded / rawurlencoded / JSON-escaped forms of configured secrets | [07](07-regression-results.md) |
| `docs/qa/phase-2b/vendor-payment-guard/*` | new | Proposed patch + proposed test (`.txt`, not in suite); NOT applied | [09](09-vendor-payment-guard-proposal.md) |
| `docs/qa/phase-2b/*` | new | This report set, including the non-executing [deploy.proposed.yml.txt](deploy.proposed.yml.txt) | — |

## Explicitly NOT changed

`.github/workflows/deploy.yml`, `Dockerfile`, production `.env`, production Compose, the database, any historical record, Sales Target/Incentive and Booking Profit logic, the Sales WhatsApp 24-hour guard and provider request formats, the completed-ride exception (patch prepared in [06](06-historical-financial-safeguards.md)), and the vendor payment duplicate guard (proposed only, [09](09-vendor-payment-guard-proposal.md); `VendorPaymentController.php` SHA-256 still `055776be…`). The tracked `booking_reminder_log_extract.txt` was not deleted and Git history was not rewritten.

Scratch-only (not in the repository): `scratchpad/phase2b/DuplicatePayableBypassReproTest.php`, the reproduction of the vendor payment bypass.
