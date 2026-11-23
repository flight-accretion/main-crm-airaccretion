# Final release verification after Phase 2C

**Release verdict: NO-GO pending production evidence and release acceptance.** This review uses local code at baseline `15eda77ab44d4b90466af53e9ca2e02e45b2d1d9` with the existing working-tree changes. The Owner reported that production migrations are applied through `2026_11_16_120000_add_msg91_template_reconciliation`, batch 71. The release has four candidate migrations after that cutoff. Their production ledger and catalog results remain unverified.

## Sequential regression

Both complete suites use the standard PHPUnit bootstrap and a temporary credential-free test configuration. SQLite runs first with in-memory SQLite and the isolated QA marker unset. The PostgreSQL profile starts after SQLite exits and uses the marked loopback-only `accretion_wave1_qa` database and restricted QA role for PostgreSQL acceptance cases. Ordinary tests in that profile keep their local SQLite harness.

| Suite | Cases | Passed | Failed | Errors | Skipped | Assertions | Duration |
|---|---:|---:|---:|---:|---:|---:|---:|
| SQLite | 1,107 | 865 | 0 | 0 | 242 | 25,341 | 2:28.378 |
| Isolated QA PostgreSQL profile | 1,107 | 1,107 | 0 | 0 | 0 | 29,660 | 4:55.529 |

Both full runs exited 0 and recorded zero warnings. The full PostgreSQL run included all six direct trigger cases and the concurrent reversal test. Two concurrent reversal requests reached the lock, returned HTTP 200 and 409, and left one reversal and unchanged payment audits. The earlier affected-test verification passed 122 PostgreSQL cases with 1,263 assertions. The prior migration rehearsal passed the clean 192-file chain and the four-migration seeded upgrade, preserving ten historical table counts with nothing pending on repeat. [Reversal fix and rehearsal](../final-migration-verification/README.md)

## Production schema comparison

The local prerequisites below come from the migration code and isolated rehearsal. All live observations are **NOT VERIFIED** until the Owner supplies the production read-only output. The common ledger check is one cutoff row in batch 71, zero applied rows for each candidate, and no unexpected later ledger entries.

| Pending file in order | Expected baseline and checks | Stop condition or historical behavior |
|---|---|---|
| `2026_11_19_125102_add_channel_to_whatsapp_conversations.php` | `whatsapp_conversations.contact_id` is UUID and the named PostgreSQL constraint `whatsapp_conversations_contact_id_unique` is valid `UNIQUE (contact_id)` with a valid backing index. No FK depends on that key. The `channel` column and new index names are available. Confirm table ownership for the migration runner. | Existing conversations get the `sales` default and messages remain. Stop on schema drift, a dependent FK, an existing `channel` object, or an unreviewed replica-identity dependency. Verify any prior Operations history before allowing an automatic Sales classification. |
| `2026_11_21_120000_create_customer_payment_reversals.php` | UUID `id` with an eligible unique key on `leads`, `users` and `payment_audit_trail`. Audit has UUID `lead_followup_id`, integer `payment_status`, and `numeric(15,2)` `paid_amount`. Follow-up and financial history links match sections 2–3 of the SQL. No conflicting table, index, function or triggers. Confirm schema creation, PL/pgSQL, FK and trigger privileges for the migration runner. | History is retained. Financial deletes and edits to already-reversed audits are blocked, and related writes acquire a lead lock. Nullable legacy fields are supported by the fixed trigger. Stop on unexpected types, missing required objects, privilege gaps, or conflicting objects. |
| `2026_11_21_143358_create_invoice_versions_table.php` | `invoices.id` and `users.id` are UUID with eligible unique keys. The new table, primary-key and composite unique-index names are available. Schema creation and FK reference privileges are confirmed for the migration runner. | No invoice or PDF backfill. Future versions restrict deletion of a referenced invoice. Stop if the foreign-key targets or names differ. |
| `2026_11_23_020000_create_operations_whatsapp_reply_attempts.php` | The new table and primary-key index names are available. The migration runner can create objects in the application schema. The migration DDL has no prerequisite FK. Verify channel migration success before enabling the reply path. | New persistent request IDs protect against duplicate sends. Existing content is retained. Stop on existing or partially applied objects. |

The two edited 2025 migrations precede the cutoff. If already applied, Laravel will keep their ledger entries and will not replay them from modified files. The production export should still confirm the baseline separately if any drift is suspected. [Existing migration findings](../phase-2d/migration-ledger.md)

The exact preflight script ran after both suites on the isolated QA baseline. It returned 13 result sets with `transaction_read_only = on`, 18 expected column types matched, four eligible UUID keys, the valid old WhatsApp unique constraint with zero dependent FKs, and zero candidate ledger entries or conflicting objects. The QA ledger records the cutoff in batch 9. Production batch 71 comes from the Owner's report.

## Workflow review

Reviewed both the tracked baseline and the current working-tree workflow. Both trigger on a push to `main`, publish a mutable `latest` tag, replace the live public directory, and force-recreate the Compose project before `php artisan migrate --force` after an eight-second delay. The working-tree version adds a concurrency group, SHA-tag pull, preliminary Compose validation and eliminates the baseline image prune. It still retags locally before cutover. Neither reviewed version includes an explicit test job, release backup verification, application readiness probe, or a rollback step. The release operator must account for these issues before any production run. The workflow file was read only. [Workflow](../../../.github/workflows/deploy.yml)

## Release checklist

| Gate | Status | Acceptance required |
|---|---|---|
| Code defects | PASS in local regression | Both sequential suites passed. The six reversal cases and concurrent reversal passed in PostgreSQL. Previously open provider and invoice policy questions still require acceptance. |
| Production schema compatibility | NOT VERIFIED | Owner or DBA runs the existing SQL using the DBA-approved production read-only account. Compare migration rows and catalog results against the matrix. Independently confirm actual migration-role permissions and runtime schema. [Operator instructions](production-preflight.md) |
| Browser QA | PREPARED, NOT RUN | Execute the five role workflows in isolated staging on the release candidate. Record evidence for valid and blocked financial actions, history, and inbox permission boundaries. [Browser QA](../final-code-readiness/browser-qa.md) |
| Backup and restore | NOT VERIFIED | Verify current encrypted database and business-document coverage, runtime AES, off-host availability and capacity. Complete staged restore and cutover/recovery rehearsal, record recovery timing. [Backup and restore](../phase-2d/backup-restore.md) · [Rehearsal](../phase-2d/staging-rehearsal.md) |
| Historical financial reconciliation | OPEN | Accounts and Owner review FIN-01 through FIN-04 and record reconciliation decisions or approved operational holds. Historical correction is outside this verification. [Financial exceptions](../phase-2c/release-blockers.md#historical-financial-exceptions) |
| Provider verification | OPEN | Confirm existing Sales and Operations WhatCRM channel contracts and staged behavior, MSG91 acceptance and previously identified credential exposure follow-up. Use approved staging fixtures or provider stubs. [Provider gates](../phase-2d/release-blockers.md) |
| Release execution | OPEN | Obtain approved production identity and recovery evidence, record the exact candidate and previous immutable artifacts, and confirm how the existing workflow's cutover order will be managed. [Proposed sequence](../phase-2d/safe-release.md) |

No production session was opened for this review.
