# Final application code readiness

**Code deployment verdict: NO-GO pending production migration evidence.** The production ledger and baseline catalog were not supplied as verified artifacts. This review used the existing local working tree and isolated QA only. Production backup, restore rehearsal and release operations are tracked separately in [Phase 2D](../phase-2d/README.md).

## Confirmed application fixes

| Issue | Candidate behavior |
|---|---|
| Backup scratch and artifact collisions | Each run creates its own exclusive scratch directory and adds a random suffix to upload filenames so retries in the same second cannot reuse filenames. Cleanup occurs only after verified uploads and refuses a symlink as the cleanup root. The regression seeds a pre-existing directory with a business document, runs two backups at the same time stamp and checks the original document, receipt and prior archive bytes. |
| Duplicate-parent invoice display and finalization | The queue and drawer show Financial Review Required and suppress ambiguous computed totals, balance and profit. The hold blocks new finalization. Saved invoice versions, their exact PDF bytes and payment history still have their authorized read paths. Normal invoices retain the existing calculations and actions. |
| Sales status choices | The Blade view now filters paid Sales actions before constructing the visible list. The backend rules and Owner/Super Admin boundaries remain in effect. |
| Upcoming Rides and Calendar filters | Explicit status selection uses the current business status and ignores note-only follow-ups. The default upcoming list retains bookings with an earlier effective approved payment after a rejected later installment. Cancelled bookings stay excluded. |
| WhatsApp legacy payload exposure | Eloquent hides `raw_payload` when messages are serialized. Trusted server-side consumers can still read it, including attachment metadata. Existing data and provider request formats are preserved. |

The failing-first checks reproduced all five issues. The original invoice regression explicitly asserted the doubled live value in the drawer. It now checks that a normal invoice keeps its amount, an ambiguous current total is suppressed, and the saved V2 amount and PDF remain available.

## Migration compatibility

The isolated migration harness passed all 192 migration files on an empty disposable PostgreSQL schema and checked that the four release migrations can be reapplied after an empty-schema rollback. On the seeded QA baseline, exactly four migrations were pending, all applied, and a repeat reported nothing to migrate. The harness verified ten historical table counts, synthetic Sales message preservation, channel uniqueness and key/trigger definitions. The new WhatsApp, invoice version and reply-attempt migrations refused rollback when synthetic history existed. Financial reversal history protection is exercised separately by the regression suite. [Known migration compatibility boundaries](../phase-2d/migration-ledger.md)

The QA ledger establishes the isolated starting state only. A current, redacted production ledger and catalog export are still required for comparison, especially for the two edited 2025 migrations and the expected old WhatsApp index. Application rollback after creating multi-channel conversations or new financial history requires its own compatibility evidence. [Ledger evidence checklist](../phase-2d/readonly-evidence.md#database-and-ledger)

## Current tests and browser status

The harness routes PostgreSQL acceptance and locking cases to the marked local QA database and retains in-memory SQLite for ordinary cases. Test providers and backup targets use local stubs and synthetic credentials.

| Test run | Executed | Passed | Failed | Errors | Skipped | Assertions | Duration |
|---|---:|---:|---:|---:|---:|---:|---:|
| Focused application regression | 98 | 98 | 0 | 0 | 0 | 885 | 39.290 s |
| Separate concurrency rerun | 7 | 7 | 0 | 0 | 0 | 76 | 26.439 s |
| Full isolated PostgreSQL profile | 1,101 | 1,101 | 0 | 0 | 0 | 29,624 | 6:24.552 |

The concurrency run included four vendor payment and settlement cases, one approval reversal case, one competing extra-service edit and one DNP cancellation. Ten touched PHP files passed syntax checking. The SHA-256 values of the workflow and Dockerfile match their starting values.

Full-suite evidence includes 27 financial-protection cases, 19 invoice and voucher history cases, 13 vendor finance cases, four two-step customer refund cases and 32 fixed-amount and history cases. Lead and Operations behavior was exercised in 13 Phase 1 release-blocker cases and 12 paid-booking visibility cases. Four Owner permission cases exercised Owner and Super Admin boundaries. WhatsApp coverage included 14 Operations inbox access cases, seven WhatCRM channel contract cases and six credential redaction cases. The backup protection class passed all 10 cases. All three suite runners exited 0 with zero warnings.

A separate synthetic, in-memory SQLite HTTP probe passed one test with 20 assertions in 0.842 s. Operations was denied correction, Accounts marked a partial refund for correction once, and a retry was rejected. The original transaction ID, amount, method, date, creator, receipt bytes and linked approved payment audit remained intact while the remaining refund balance updated.

Role-based browser checks are [prepared](browser-qa.md). This is separate from authenticated HTTP and rendered Blade coverage in PHPUnit.

## Environment settings

No new setting was introduced by these final application fixes. The accumulated candidate needs the following settings where the corresponding integration is enabled. Use environment checks that return presence and safe boolean state only.

| Feature | Configuration contract |
|---|---|
| Sales WhatCRM | Keep the existing Sales `WHATCRM_WEBHOOK_TOKEN`, `WHATCRM_SEND_MESSAGE_URL` and `WHATCRM_SEND_MESSAGE_TOKEN`. For Sales templates retain `WHATCRM_TEMPLATE_MESSAGE_URL` and `WHATCRM_TEMPLATE_MESSAGE_TOKEN`, or the existing `WHATSCRM_API_URL` and `WHATSCRM_API_TOKEN` fallbacks. |
| Operations WhatCRM | Set `OPERATIONS_WHATSAPP_WEBHOOK_TOKEN` and a separate `OPERATIONS_WHATSAPP_SEND_TOKEN`. The send token can use the existing Operations-only `OPERATIONS_WHATSAPP_API_KEY` fallback. Set `OPERATIONS_WHATSAPP_SEND_URL` if overriding the configured Operations send endpoint. Operations credentials do not borrow Sales settings. |
| Optional rollout features | `OPERATIONS_RESCHEDULE_WINDOW_AUTOMATION` and `OPERATIONS_BOOKING_CONFLICT_CHECKS` default to false. MSG91 campaigns and the associated outbound capabilities remain controlled by the existing `MSG91_CAMPAIGNS_*` flags and credentials. Enable only the intended application features. |
| Encrypted business-document backups | For the intended protected backup profile, confirm `CRM_BACKUP_ENABLED`, configure `CRM_BACKUP_ENCRYPTION_PASSWORD`, enable `CRM_BACKUP_REQUIRE_ENCRYPTION` and `CRM_BACKUP_INCLUDE_STORAGE`, and keep `CRM_BACKUP_INCLUDE_ENV=false`. Retain existing Google Drive backup OAuth and DB/code folder settings. `GOOGLE_DRIVE_BACKUP_STORAGE_FOLDER_ID` is optional and defaults to the DB folder. The storage root and scratch directory normally use application defaults. |

## Remaining issues and boundaries

- **Migration evidence.** No verified production ledger/catalog export is available. Production compatibility remains unconfirmed even after clean and seeded QA rehearsals.
- **Provider and authorization policies.** The Sales window contract, requested diagnostic logging for webhook/window failures and potential delivery-status callbacks remain listed in prior QA. Any behavior change needs an agreed provider contract and specific acceptance criteria. The policy for regenerating finalized invoices also requires Owner approval.
- **Historical exceptions.** Invoice, vendor-liability and orphaned financial records identified in Phases 2A–2C still require separately approved Accounts reconciliation. The holds contain the risk in the application. The application changes preserve history.
- **Operations.** Production backups, recovery timing and release-operation sign-off are separate from this code review. No production database connection or mutation was made during this work. [Phase 2C exceptions](../phase-2c/release-blockers.md) · [Phase 2D release gates](../phase-2d/release-blockers.md)
