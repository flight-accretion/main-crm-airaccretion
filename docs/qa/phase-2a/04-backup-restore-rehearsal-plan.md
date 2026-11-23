# 04 · Backup and restore rehearsal plan

**Never restore into production.** Every command below is for an authorized operator. Commands marked *production* are read-only or write only to the backup destination.

## 1. Gaps in the existing backup (`crm:backup-daily`)

| Gap | Effect |
|---|---|
| `storage/app/` excluded | Payment receipts, vendor receipts, follow-up files, invoice PDFs and immutable invoice versions are **not backed up**. |
| Plain SQL, not encrypted | The dump and code ZIP on Google Drive are readable by anyone with folder access. The dump contains customer data and the WhatsApp template token stored in `whatsapp_messages.raw_payload` ([06](06-sales-whatsapp-security-findings.md)). |
| `CRM_BACKUP_INCLUDE_ENV=true` in `.env.example` | If `.env` exists inside the container, every secret goes to Drive unencrypted. |
| Runs inside the app container at 02:30 | Requires a working scheduler. Its success is visible only in `logs/crm-backup.log` inside the storage volume. |
| No restore test | Recoverability is unproven. |

## 2. Release backup (production, step E of [03](03-safe-deployment-and-rollback-sequence.md))

```sh
TS=$(date -u +%Y%m%dT%H%M%SZ); B=/root/main-crm-backups/$TS; umask 077; mkdir -p "$B"
# database (custom format; replace service/user names with the real ones)
docker compose -f docker-compose.prod.yml exec -T <db-or-app-service> \
  pg_dump -Fc --no-owner -h <db-host> -U <db-user> -d <db-name> > "$B/db.dump"
pg_restore --list "$B/db.dump" > "$B/db.toc"            # proves the archive is readable
# storage (receipts, invoice PDFs and versions)
docker run --rm -v <app_storage_volume>:/s:ro -v "$B":/b alpine \
  tar -C /s -cpf /b/storage.tar app
# release metadata
docker compose -f docker-compose.prod.yml images > "$B/images.txt"
docker inspect --format '{{.Name}} {{.Image}}' $(docker compose -f docker-compose.prod.yml ps -q) > "$B/running.txt"
( cd "$B" && sha256sum db.dump storage.tar db.toc images.txt running.txt > SHA256SUMS )
# encrypt for off-host copy (age or gpg public key held by the owner)
age -r <owner-public-key> -o "$B.tar.age" <(tar -C "$B" -cf - .)
```

**Access:** the backup directory is mode 700 and root only. The off-host copy is encrypted with a key held by the owner, not by the server. Keep the GitHub deploy key separate from the backup decryption key.

## 3. Isolated restore destination (staging)

Before restoring, prove isolation:

- A separate host or VM with its **own** database and storage volume. No route to the production database.
- A `.env` with **every outbound integration disabled or pointed at a sink**: WhatCRM Sales and Operations send URLs and tokens, MSG91, mail (`MAIL_MAILER=log`), Google Chat, OpenAI, Skyrack, VI IVR, Google Drive backup (`CRM_BACKUP_ENABLED=false`), n8n webhooks. Use `QUEUE_CONNECTION=sync` or no workers, and **no scheduler** during verification.
- Outbound firewall: deny all egress except the package mirror. Verify with `curl` to each provider host; every one must fail.

## 4. Restore steps (staging)

```sh
sha256sum -c SHA256SUMS
createdb -h <staging-db> -U <user> crm_restore
pg_restore -h <staging-db> -U <user> -d crm_restore --no-owner --exit-on-error db.dump
tar -C /restore/storage -xpf storage.tar
# start the candidate image against crm_restore in maintenance mode; run migrate in the rehearsal
```

Record `T0` (backup start), `T1` (restore start) and `T2` (verification complete). **RTO = T2 − T1** (plus the deploy time). **RPO = time between the last write and the backup cutoff** (zero if writes were frozen at step D).

## 5. Verification queries (run on production read-only at backup time, and on the restored copy; values must match)

```sql
BEGIN; SET TRANSACTION READ ONLY;
SELECT 'leads', count(*) FROM leads UNION ALL
SELECT 'lead_followups', count(*) FROM lead_followups UNION ALL
SELECT 'vouchers', count(*) FROM vouchers UNION ALL
SELECT 'lead_vendor_payments', count(*) FROM lead_vendor_payments UNION ALL
SELECT 'invoices', count(*) FROM invoices UNION ALL
SELECT 'invoice_versions', count(*) FROM invoice_versions UNION ALL
SELECT 'customer_payment_reversals', count(*) FROM customer_payment_reversals UNION ALL
SELECT 'whatsapp_messages', count(*) FROM whatsapp_messages;
SELECT count(*), sum(paid_amount) FROM payment_audit_trail WHERE payment_status = 1;      -- approved payments
SELECT count(*), sum(refund_amount) FROM lead_refunds;                                       -- customer refunds
SELECT count(*), sum(paid_amount) FROM vendor_payments;                                      -- vendor payments
SELECT count(*), sum(refund_amount) FROM vendor_refunds;                                     -- vendor refunds
SELECT invoice_id, version_number, pdf_sha256 FROM invoice_versions ORDER BY 1, 2;           -- immutable versions
SELECT count(*) FROM (SELECT voucher_id, vendor_id FROM lead_vendor_payments GROUP BY 1,2 HAVING count(*) > 1) d;  -- duplicate parents
SELECT count(*), sum(paid_amount) FROM vendor_payments vp WHERE lead_vendor_payment_id IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM lead_vendor_payments p WHERE p.id = vp.lead_vendor_payment_id);  -- orphan vendor payments
SELECT count(*) FROM vendor_refunds r WHERE lead_vendor_payment_id IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM lead_vendor_payments p WHERE p.id = r.lead_vendor_payment_id);   -- orphan vendor refunds
SELECT migration FROM migrations ORDER BY id DESC LIMIT 10;
ROLLBACK;
```

Invoice files: for each `invoice_versions` row, `sha256sum` of the file at `pdf_path` in the restored storage must equal `pdf_sha256`.

Reference values from the **local development copy** (not production), for format only: 947 approved payments totalling ₹5,57,13,397.98; 122 customer refunds totalling ₹26,27,113.99; 819 vendor payments totalling ₹2,74,90,531.60; 5 vendor refunds totalling ₹14,500; 529 invoices (516 finalized); 3 invoice versions; 0 reversals; 3 duplicate-parent groups; 4 orphan vendor payments totalling ₹36,000; 1 orphan vendor refund.

## 6. Acceptance

The rehearsal passes only when all counts, totals and hashes match, the candidate migrates the restored copy, its health checks pass, no outbound request leaves staging, and RTO and RPO are recorded and accepted by the owner.
