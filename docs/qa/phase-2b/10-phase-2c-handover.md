# 10 · Phase 2C handover

Phase 2C covers production verification and a staging rehearsal. **Nothing in this file has been executed.** Every production step below is **read-only**, and the operator runs it and returns redacted output. Never paste `.env` values, passwords, tokens or customer data.

## A. Read-only production verification requests

| # | Request | Suggested read-only command (operator runs) | Return |
|---|---|---|---|
| 1 | Deployed code SHA / image digest | `docker inspect main-crm-app --format '{{.Image}} {{.Config.Image}}'` and `docker image inspect <image> --format '{{.RepoDigests}}'` | digest and tag |
| 2 | Compose file, redacted | `docker compose -f docker-compose.prod.yml config` with every secret value replaced by `***` | service list, images, volumes, networks |
| 3 | Service names and nginx upstream | `docker compose ps` and the nginx `upstream` block | names only |
| 4 | Database location | Container or host Postgres, version (`SELECT version();`) and volume name | no credentials |
| 5 | Queue worker / scheduler topology | `docker compose ps`; how `schedule:run` / `queue:work` are started; number of instances | topology |
| 6 | Persistent volumes | `docker volume ls`, plus the mounts for `storage/` and Postgres data | names and mount paths |
| 7 | Migration ledger | `php artisan migrate:status` (read-only) | list of pending migrations |
| 8 | Backup destination and evidence | the last 7 `crm:backup-daily` log lines and the Drive folder listing (names and sizes only) | evidence |
| 9 | Storage size and free disk | `du -sh storage/app`, `df -h` | sizes |
| 10 | AES ZIP support in the production PHP | `php -r 'var_dump(ZipArchive::isEncryptionMethodSupported(ZipArchive::EM_AES_256));'` inside the app container | true/false |
| 11 | Docker Hub tag policy and visibility | Hub repository settings: public/private, tags present | screenshot or list |
| 12 | Current release / rollback method | how the last release was done, and the previous tag kept | description |

## B. Staging-only checklist (migration, backup, restore)

Run on a **staging** copy only, never on production.

1. Build the image from the allowlisted context. Confirm that `.env`, `*.sql`, `storage/logs` and `booking_reminder_log_extract.txt` are absent (`docker run --rm <img> ls -la`).
2. Restore the latest production backup into the staging database and `storage/`:
   - use a separate DB name and credentials;
   - disable WhatsApp/WhatCRM sends, mail and the scheduler (empty tokens, `MAIL_MAILER=log`).
3. Set `CRM_BACKUP_ENCRYPTION_PASSWORD` (staging value), `CRM_BACKUP_REQUIRE_ENCRYPTION=true` and `CRM_BACKUP_INCLUDE_STORAGE=true`.
4. Run `php artisan crm:backup-daily` and confirm the 4 uploads: database, code, storage, manifest.
5. Run `php artisan crm:backup-verify <archive> --manifest=<manifest>` for each archive. **This proves integrity only; it does not prove a restore.**
6. **Restore rehearsal:**
   - decrypt the archives;
   - restore the DB into an empty database and the documents into an empty `storage/`;
   - boot the app;
   - spot-check 5 leads, 3 invoices (PDF opens), 3 payment receipts and the row counts against the source.
7. `php artisan migrate --pretend`, then `php artisan migrate` on staging. Re-check the same counts.
8. Run the role-based browser QA (Owner, Sales, Operations, Accounts, HR).
9. Measure and record the elapsed backup and restore time and the archive sizes.
10. Only after steps 1–9 pass, ask the Owner to approve the deploy workflow proposal (doc 05).

## C. Prerequisites for any production release

Each item is required:
- the Owner approves the vendor guard (09) or issues the FIN-01 hold;
- the Owner decides BR-01;
- section A has been returned;
- section B has passed;
- the encryption passphrase is stored in a password manager;
- SEC-01 credential rotation is scheduled;
- the deploy workflow proposal is approved.
