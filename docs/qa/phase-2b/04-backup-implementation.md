# 04 · Backup implementation, tests and remaining dependencies

**Status: IMPLEMENTED LOCALLY. PRODUCTION CONFIGURATION AND RESTORE REHEARSAL PENDING.** Tests use a fake Google Drive and a fake database dump in an isolated temp directory. No real backup was created, uploaded, deleted or restored.

## Storage locations identified

| Data | Location | Previously backed up? |
|---|---|---|
| PostgreSQL database | `pg_dump` (plain SQL) | Yes (zip, unencrypted) |
| Application code | image, `base_path()` | Yes (code zip, unencrypted; optionally with `.env`) |
| Payment receipts, follow-up files, vendor receipts, refund proofs, voucher uploads | `storage/app/public/**` (`public` disk) | **No** |
| Invoice PDFs and immutable invoice versions | `storage/app/invoice-versions/**` and the `local` disk | **No** |
| Private documents, attendance imports, lead chat media | `storage/app/private`, `storage/app/attendance-imports`, `storage/app/lead-chat` | **No** |
| Legacy uploads under `public/` | fallback read in `VoucherController` | Not backed up. `public/` is deleted and re-extracted on every deploy, so nothing persistent can live there. |
| Earlier backup temp files | `storage/app/private/crm-backups` | Must **not** be re-archived (excluded) |

The local development copy has 411 MB under `storage/app`. Production size is unknown.

## Changes

| File | Baseline | Risk | Minimal change | Compatibility |
|---|---|---|---|---|
| `app/Services/Backup/BackupArchiveProtector.php` (new) | — | — | AES-256 ZIP encryption (`ZipArchive::EM_AES_256`), directory archiving with exclusions, streamed integrity inspection (per-entry SHA-256 and size check) | — |
| `app/Console/Commands/BackupCrm.php` | DB zip and code zip, unencrypted; `.env` included when `CRM_BACKUP_INCLUDE_ENV=true`; documents excluded | Unencrypted customer data and secrets on Drive; no documents; no integrity record | (1) refuse when `require_encryption` is set and no passphrase exists, before creating anything; (2) warn when unencrypted; (3) `.env` is **never** added to an unencrypted archive; (4) optional business-document archive (`include_storage`), excluding the backup temp directory and `private/crm-backups`; (5) every archive inspected, encrypted, re-inspected (decrypted hashes must equal the plain hashes); (6) manifest JSON with archive SHA-256, sizes, entry counts, per-entry SHA-256 and DB dump SHA-256 (no secrets); (7) storage archive and manifest uploaded with the existing size and MD5 verification; (8) `createDatabaseDump` made `protected` as a test seam; `code_root` configurable | Default behaviour without new env values is identical, except `.env` is skipped when unencrypted and a manifest is uploaded. File names, folders, schedule, retention and local deletion are unchanged. |
| `app/Console/Commands/VerifyCrmBackup.php` (new) | — | No way to verify a downloaded backup | `crm:backup-verify {archive} --manifest=`: checksum, decryption, per-entry hashes, DB dump hash. Read-only; never restores | — |
| `config/crm_backup.php` | — | — | `encryption_password`, `require_encryption` (false), `include_storage` (false), `storage_root`, `storage_exclude`, `code_root` | Opt-in |
| `config/services.php` | — | — | `google_drive_backup.storage_folder_id` (falls back to the DB folder) | Opt-in |
| `.env.example` | `CRM_BACKUP_INCLUDE_ENV=true` | Template encouraged secrets in backups | `false`, plus the new keys documented and left empty | Template only; production `.env` untouched |

**Encryption key handling:** the passphrase comes only from `CRM_BACKUP_ENCRYPTION_PASSWORD`. It is never written into an archive, manifest or output (asserted by a test). Store it in the owner's secret manager **and** offline, because a lost passphrase means unrecoverable backups.

## Regression test

`tests/Feature/BackupProtectionTest.php`. Before the change, the command ignored the test roots, began zipping the whole repository and had no encryption-required check; runs did not finish within 200 s. After the change: **5 of 5 pass, 35 assertions.**

1. Encrypted run: DB, code, storage and manifest uploaded to the fake Drive. Entries are unreadable without the passphrase and readable with it. The invoice version PDF and the receipt are present. The earlier-backup folder is excluded. `.env` is inside the encrypted code archive. Manifest hashes match the uploaded files. No passphrase appears in the manifest or output. `crm:backup-verify` passes for DB and storage.
2. No passphrase: the backup still runs (compatibility), warns "NOT encrypted", and `.env` is excluded.
3. `require_encryption` without a passphrase: exit 1, nothing uploaded.
4. `include_storage=false`: warning shown; no storage archive (existing behaviour).
5. Verify fails on a wrong passphrase and on a single flipped byte.

## Remaining dependencies (operator / owner)

1. Generate the passphrase, store it in the secret store, and set `CRM_BACKUP_ENCRYPTION_PASSWORD`. After the first verified encrypted backup, set `CRM_BACKUP_REQUIRE_ENCRYPTION=true`.
2. Check production free disk space against the `storage/app` size (the temp ZIP is written inside the storage volume) and the Drive quota. Then set `CRM_BACKUP_INCLUDE_STORAGE=true` and, optionally, `GOOGLE_DRIVE_BACKUP_STORAGE_FOLDER_ID`.
3. Set `CRM_BACKUP_INCLUDE_ENV=false` in production unless encryption is enabled.
4. The PHP image's libzip must support AES. Local libzip 1.7.1 does. The Debian bookworm build is expected to, but must be confirmed with `php -r 'var_dump(ZipArchive::isEncryptionMethodSupported(ZipArchive::EM_AES_256));'` in the container.
5. **Restore rehearsal** in an isolated environment ([phase-2a/04](../phase-2a/04-backup-restore-rehearsal-plan.md)): download, `crm:backup-verify`, extract with the passphrase, `psql` restore, compare counts and totals, hash invoice versions.
6. Full daily document archives may be large. An incremental approach is a later improvement and is not in scope.
