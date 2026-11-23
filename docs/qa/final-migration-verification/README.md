# Final migration verification

**Reversal migration fix: PASS in isolated PostgreSQL.** The Owner reported the production cutoff as `2026_11_16_120000_add_msg91_template_reconciliation`, batch 71. Based on that cutoff, the current checkout contains the following four pending migrations in order. Production compatibility remains conditional on the read-only preflight results.

| Migration filename | Affected tables and prerequisites | History risk and code decision |
|---|---|---|
| [2026_11_19_125102_add_channel_to_whatsapp_conversations.php](../../../database/migrations/2026_11_19_125102_add_channel_to_whatsapp_conversations.php) | Alters `whatsapp_conversations`. Expects existing UUID `contact_id` and the PostgreSQL **unique constraint** named `whatsapp_conversations_contact_id_unique` on that column, with a valid backing index. The new `channel` column and index names must be available. Inspect existing contact and message foreign keys. An inbound FK referencing the old unique key would block its removal. | `up()` drops the old unique constraint and installs uniqueness on `(contact_id, channel)`; existing conversations receive `sales` and message rows are preserved. If separate Operations history already exists, verify its classification before applying. The DDL may block writers. Older code using contact-only lookup can select the wrong channel after both channels exist. No migration code change indicated if the catalog matches and there is no unexpected history or key dependency. |
| [2026_11_21_120000_create_customer_payment_reversals.php](../../../database/migrations/2026_11_21_120000_create_customer_payment_reversals.php) | Creates `customer_payment_reversals`. Requires FK-eligible unique UUID IDs on `payment_audit_trail`, `leads` and `users`. Trigger logic also needs UUID `payment_audit_trail.lead_followup_id`, `lead_followups.id/lead_id`, integer `payment_status` and numeric `paid_amount`. Installs triggers on `leads`, `lead_followups`, `payment_audit_trail`, and on existing `lead_refunds`, `vouchers`, `lead_vendor_payments` and `vendor_refunds`. As applicable, checks `lead_refunds.lead_followup_id` and UUID `lead_id` on the other existing history tables, including `followup_deletion_audits`. All corresponding function and trigger names must be free. | No historical rows are rewritten. New triggers reject payment-audit deletes, changes to reversed audits and deletion of leads or follow-ups with financial history. New financial writes take parent row locks. `down()` refuses once reversals exist. **Fixed and verified:** `crm_validate_reversal` now rejects NULL and missing-parent inputs. |
| [2026_11_21_143358_create_invoice_versions_table.php](../../../database/migrations/2026_11_21_143358_create_invoice_versions_table.php) | Creates `invoice_versions`. Requires existing FK-eligible unique UUID keys on `invoices.id` and `users.id`. Adds its own primary key and unique `(invoice_id, version_number)`. | No existing invoice or PDF is changed, and existing invoices get no version rows from this migration alone. Once versions exist, deleting a referenced invoice is restricted. Deleting a user sets the version's nullable `generated_by` to NULL. `down()` refuses once version history exists. No code change indicated if prerequisites match. |
| [2026_11_23_020000_create_operations_whatsapp_reply_attempts.php](../../../database/migrations/2026_11_23_020000_create_operations_whatsapp_reply_attempts.php) | Creates only `operations_whatsapp_reply_attempts` with a UUID request primary key. The DDL adds no FKs and requires no existing table key. The application uses Operations conversations and authenticated actor UUIDs. Use after the channel migration. | No history is deleted or backfilled. The ledger supplies duplicate-send protection for new reservations. `down()` refuses once any reservations exist. No code change indicated if the table and primary-key index names are available. |

## Reversal guard finding

The original audit schema allows NULL `paid_amount`, `payment_status` and `lead_followup_id`. The trigger uses ordinary comparisons inside a PL/pgSQL `IF`. When its test evaluates to NULL, the rejection branch is skipped. A rolled-back QA probe demonstrated two invalid reversals accepted by the database, one with NULL `paid_amount` and one with NULL `payment_status`. The Laravel service independently rejects both. Do not change or delete legacy audit records to accommodate the trigger.

The pending migration now uses this NULL-safe comparison for approval, received amount and parent:

```sql
IF p.id IS NULL
   OR p.payment_status IS DISTINCT FROM 1
   OR p.paid_amount IS NULL
   OR p.paid_amount <= 0
   OR p.paid_amount IS DISTINCT FROM NEW.amount
   OR parent IS DISTINCT FROM NEW.lead_id THEN
  RAISE EXCEPTION 'Invalid approved installment reversal' USING ERRCODE='23514';
END IF;
```

The direct database regressions against the original migration produced three failures and three passes. Against the corrected migration, NULL status, NULL paid amount, missing parent follow-up, missing audit and rejected status all raised SQLSTATE `23514` and left the audit unchanged. A matching approved installment succeeded and preserved the original audit.

The affected PostgreSQL suites passed **122 tests and 1,263 assertions** in 2:25.728, with zero failures, errors, skips or warnings. Two concurrent reversal requests waited at the database lock, then returned HTTP 200 and 409. Exactly one reversal remained and the original payment audits were unchanged.

The fresh isolated rehearsal passed the clean 192-file migration chain and the upgrade from the seeded baseline with four pending migrations. The upgrade preserved ten historical table counts and the synthetic Sales message. A repeat through Laravel's migrator reported `Nothing to migrate`. The QA fixtures were rolled back. The fixed migration is suitable for one application through the Laravel migrator on an existing schema that passes the preflight and has no conflicting objects or partial application.

## Owner commands

Open [production-preflight.sql](production-preflight.sql) to see or copy the exact SQL for all four migrations. All 13 queries ran successfully inside a read-only isolated QA PostgreSQL transaction. Use the intended CRM database and the effective application schema on the session search path. With a DBA-approved read-only libpq service alias:

```sh
psql -X -w -v ON_ERROR_STOP=1 --dbname='service=crm_production_readonly' --file=production-preflight.sql
```

Replace `crm_production_readonly` with the approved service alias. The file wraps the checks in `BEGIN READ ONLY` and `ROLLBACK` and limits query and lock waits. Share only reviewed result rows. Verify role privileges separately for the actual migration runner if the inspection session uses a different role.

Expected evidence is one confirmed batch-71 cutoff row and zero applied rows for each candidate, matching column types, eligible UUID FK targets, the valid old WhatsApp unique constraint with no dependent FK, and no partial-apply name collisions. A named old index without the corresponding constraint is insufficient. If the backing index is replica identity, review the replication impact before replacing it. Any discrepancy needs review before migration.

This fix updated the pending reversal migration, its PostgreSQL regression class and this report. No production connection, production migration or release action was performed.
