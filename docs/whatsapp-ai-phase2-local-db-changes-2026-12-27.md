# Sales WhatsApp AI: Phase 2 local database changes and owner checklist (2026-12-27)

Approved changes A and B were applied to the local development database `webaccertionaviationdb` (127.0.0.1, `APP_ENV=local`). Nothing else changed in any database. Production, GitHub, n8n, Meta, Drive and the website were not touched, and no customer message was sent.

## A. Minimal master data import (applied)

| Check | Result |
|---|---|
| Target | `webaccertionaviationdb` on 127.0.0.1, environment `local`. The script refuses any other target. |
| Old sandbox transaction | Closed: no other session was connected and no lock was held on `products` or `services`. |
| Backup | `storage/app/db-backups/2026-12-27-master-reference/` (git-ignored): `products_services.dump` (`pg_dump -Fc`, verified with `pg_restore --list`, both table-data entries present), `products_services_schema.sql`, `manifest-before.json` (counts, content sha256, dump sha256), `import_plan.json` (the dry-run plan with the export files' sha256). |
| Constraints checked | `products`: primary key, `products_name_unique`, `products_website_service_type_id_unique`; referenced by `email_lead_product_user_assignments` and `whatsapp_lead_integrations`. `services`: primary key; referenced by `service_extra_service`. No triggers. |
| Import | One transaction with `SHARE ROW EXCLUSIVE` locks on both tables. It aborts if the export files or the tables changed since the plan and backup, on any existing ID or name, any excluded record, any `product_ids` reference that does not resolve, or any value mismatch. A rehearsal was rolled back first. |
| Inserted | Products: Mundra Plane Ride `b1bc0b81…`, Daman Plane Ride `38a03d7d…` (`user_ids`, `vendor_id`, `website_service_type_id` NULL). 33 sellable services with their original IDs. |
| Not imported | Late Fee, the 7 fee and charge services, extra services, service–extra-service pairs, service addresses, and the 5 invalid location links. |
| Counts | Products 34 → **36**, services 188 → **221**. |
| Existing rows | The content sha256 of the 34 existing products and 188 existing services is identical before and after: no price, `fees_percent`, term, status or description changed. |
| Record | `manifest-after.json` lists the 35 inserted IDs. |

**Behaviour of the new products (verified read-only, in a rolled-back transaction):**
* Lead service selection: `resolveService` resolves "Mundra To Rajkot By Plane" for Mundra Plane Ride and "Daman To Diu By Plane" for Daman Plane Ride. Mundra has 6 linked services, Daman 2.
* Assignment: NULL `user_ids` means no product restriction in `LeadAllocationService` (step 3), so the lead goes to the general available, opted-in pool. This is unchanged, because all 36 local products have NULL `user_ids` and `vendor_id`.
* Discovery: both are `plane_joyride` from their names.
* Prices: no Sales AI code reads `service_amount` or `fees_percent` (searched `WhatsAppOpenAiClient`, `WhatsAppAiRuntimeDataService`, `WhatsAppAiReplyService`, `WhatsApp/**`, `Knowledge/*`, `MetaCatalog/*`). Imported CRM prices never become AI quotes.

**Rollback** (does not delete anything referenced by later CRM activity):
1. For each of the 35 IDs in `manifest-after.json`, check for references: `leads.product_ids` / `leads.service_ids` (JSON), `lead_followups`, `lead_rides`, `email_lead_product_user_assignments.product_id`, `whatsapp_lead_integrations.product_id`, `service_extra_service.service_id`, and services whose `product_ids` contain a removed product.
2. Delete only the IDs with no reference, in one transaction: services first, then products.
3. For an ID that has a reference, deactivate it instead (`status = 0`), so the history stays intact.
4. Only if nothing references any of them, the dump can be restored instead (`pg_restore --clean -t products -t services`), but this also undoes any later edit to those tables, so step 1–3 is the default.

## B. Service-family migration (applied)

* Ran only `php artisan migrate --path=database/migrations/2026_12_28_100000_add_ai_service_family_to_products_table.php` (batch 111), after a second backup in `…/before-family-migration/` and a `--pretend` review. The SQL is one `ALTER TABLE products ADD COLUMN` of four nullable columns: `ai_service_family varchar(60)`, `ai_discoverable boolean`, `ai_family_updated_by varchar(100)`, `ai_family_updated_at timestamp`.
* Every value is NULL, so every product behaves exactly as before (families from names). No other pending migration ran.
* Code without the columns keeps working: `ProductServiceFamilyService::columnsAvailable()` guards every use. This is tested on SQLite with and without the columns.
* PostgreSQL: `tests/Feature/Knowledge/ProductServiceFamilyPostgresTest.php` runs up, use and down inside the rolled-back QA transaction.
* Rollback: `php artisan migrate:rollback --path=database/migrations/2026_12_28_100000_add_ai_service_family_to_products_table.php` (the only migration in its batch).
* Product-by-product approval table: `docs/whatsapp-ai-product-family-approval-2026-12-27.md`. No ambiguous mapping is active.

## C. Remaining WhatsApp AI migrations (not applied; awaiting approval)

Pending in the development DB, in the order they must run (one batch each, `--path` only):

| # | Migration | Affects | Depends on | Backup before | Rollback |
|---|---|---|---|---|---|
| 1 | `2026_12_15_182225_add_delivery_tracking_to_whatsapp_ai_reply_batches_table` | `whatsapp_ai_reply_batches` + `delivery_status`, `outbound_body`, `send_started_at`, `send_accepted_at`, `provider_message_id` | existing table | `pg_dump -t whatsapp_ai_reply_batches` (0 rows today) | `migrate:rollback --path=<file>` |
| 2 | `2026_12_16_134620_create_ai_knowledge_tables` | new `ai_knowledge_sources`, `ai_knowledge_items`, `ai_knowledge_revisions` (internal foreign keys) | none | none (new tables) | rollback drops the three tables |
| 3 | `2026_12_16_200000_add_ai_followup_tracking_to_whatsapp_ai_tables` | `whatsapp_ai_reply_batches.batch_type`; `whatsapp_conversations.ai_followup_sent_at`, `ai_followup_activity_version` | existing tables | `pg_dump -t whatsapp_ai_reply_batches -t whatsapp_conversations` (5 conversations today) | rollback drops the columns |
| 4 | `2026_12_17_100000_create_whatsapp_ai_usage_and_learning_tables` | new `whatsapp_ai_usage_events`, `ai_sales_learning_examples` | none | none | drops both |
| 5 | `2026_12_26_100000_extend_ai_knowledge_for_drive_and_meta_catalog` | extends `ai_knowledge_sources` and `ai_knowledge_items` (on PostgreSQL, also a full-text index via `DB::statement`); new `ai_knowledge_sync_runs`, `meta_catalog_products`, `meta_catalog_sync_runs` | #2 | none beyond #2 | rollback removes them |
| 6 | `2026_12_27_100000_add_meta_catalog_messaging` | `whatsapp_ai_reply_batches` + `delivery_channel`, `catalog_*`; new `meta_whatsapp_webhook_events` | #1 (same table) | covered by #1/#3 dump | rollback |

Notes:
* The local Sales AI runs today without delivery tracking (#1), because the code checks `hasColumn` first. Applying #1 and #6 locally enables the single-send claim and the catalog delivery records, which local acceptance needs.
* Nothing is enabled by migrating: the Drive, Meta, retrieval and learning flags stay `false`.
* Rollback is in reverse order (6 → 1). Rolling back #1, #3 or #6 drops delivery or follow-up data written after the migration.

## D. QA failures

* **Lead-status test** (`Wave2LeadStatusPostgresAcceptanceTest`): not changed. It fails because of the separate completed-ride Super Admin change in `LeadStatusTransitionService.php` (edited 2026-12-26 18:48). That work's acceptance criteria need to cover: Owner and Sales restrictions unchanged; Super Admin only; mandatory reason; audit trail.
* **Payment-reversal concurrency** (`FinancialProtectionPostgresTest::test_genuinely_concurrent_http_requests_create_one_reversal`):
  * In r10 the product behaviour was correct: statuses [200, 409] and exactly one reversal of 3,000, with audits unchanged. Only the overlap check failed, with 0 waiters.
  * Cause: test synchronisation. The test held the lock for a fixed 15 s; under the full-suite load the two PHP workers had not yet booted and reached the lock, so they ran one after another.
  * Fix: the test now holds the lock until both workers are observed waiting on it, up to 35 s (the workers' own timeout is 40 s), or until a worker exits. No assertion changed (`waiters >= 2`, [200, 409], one reversal, amounts, audits).
  * Verified: 3 runs alone and 1 under parallel load, each with `simultaneous_waiters: 2`.
* The full regression is re-run after the status-change work is resolved.

## E. AI behaviour configuration (verified)

* Effective safeguards: `sales-safeguards-2026.12-v3` (configured value, no prompt override, config not cached). Rollback: `WHATSAPP_AI_SALES_SAFEGUARDS_VERSION=sales-safeguards-2026.12-v2` or `legacy`.
* Formatter and generic-ending filter: on.
* Refused resends: the "shared above" line is used only when the provider confirmed the last catalog set (accepted, sent, delivered or read). After an uncertain, failed or rejected send, the reply says the cards cannot be sent again just now and claims no delivery. Test: `test_c_a_refused_resend_after_an_uncertain_send_claims_no_delivery`.
* Mandatory handoffs, CRM-rendered prices and budget gaps, eligibility, the uncertain-never-retried rule and duplicate prevention are unchanged and covered by the catalog suite (117 tests).

## F. Owner checklist

| # | Item | Owner | Exactly what is needed | How it is verified here |
|---|---|---|---|---|
| 1 | Drive `unauthorized_client` | Google Workspace / Cloud admin | An OAuth client and refresh token **from the same client**, scope `https://www.googleapis.com/auth/drive.readonly` only, issued by an account that can read the `crm_knowledge_base` folder. Put them in `GOOGLE_DRIVE_KNOWLEDGE_CLIENT_ID`, `_CLIENT_SECRET`, `_REFRESH_TOKEN`, `_FOLDER_ID`. The current values do not belong together. Never reuse the backup credentials. | `php artisan ai:sync-drive-knowledge --dry-run` (read-only listing and validation) |
| 2 | Website API 401 | Website owner | The value the website expects for `WEBSITE_CATALOG_NOTES_SECRET`. The CRM signs `X-Accretion-Timestamp` + `X-Accretion-Signature = HMAC-SHA256(timestamp + "." + body)`. Confirm the scheme is unchanged on the website, and the `WEBSITE_CATALOG_DATA_URL`. | One signed read of the catalog index (GET-equivalent, no website change) |
| 3 | Website identifiers | Website owner | Either fix 2 and send the list of website service types, or run the existing `product.upsert` push once per type, sending the CRM product ID with each. A push with `reconcile=true` and a name that matches no CRM product would **create** a CRM product, so names must match exactly or the ID must be sent. | `php artisan ai:product-mapping-report` |
| 4 | Meta Catalog read | Meta Business admin | Confirm that `META_CATALOG_ACCESS_TOKEN` is the newly rotated system-user token with catalog read access to `1843230583459016`. If it is not, put the new one in `.env`. | `php artisan meta:sync-catalog` (GET only) and `meta:catalog-mapping-report` |
| 5 | Direct Meta messaging | Meta Business admin + WhatCRM | `META_WHATSAPP_WABA_ID`, `META_WHATSAPP_SALES_PHONE_NUMBER_ID`, `META_WHATSAPP_ACCESS_TOKEN`, `META_WHATSAPP_APP_SECRET`, `META_WHATSAPP_WEBHOOK_VERIFY_TOKEN`. WhatCRM must confirm whether the Sales number runs on the Cloud API and may also be used directly. Nothing is migrated or reconnected. | `php artisan meta:whatsapp-verify` (GET only); an internal test send needs separate approval |
| 6 | n8n verification ledger | n8n workflow owner | Apply `docs/n8n-knowledge-verification-ledger-proposal.md` to the collector (writes `wa-verify-<sha256>.json` per verified page). Not changed from here. | CRM parser already tested; first real ledger file is checked by the Drive dry run |
| 7 | Controlled learning | You | Approve migrations #4 (and #2, #5) of section C. The weekly job stays off (`WHATCRM_AI_SALES_LEARNING_ENABLED=false`). Decide whether learned techniques need a person's approval before use: today `ai:learn-sales-techniques` (option `--max` only, no dry run) **publishes** every technique that passes validation. A review-first mode is a small change, made only if you want it. Local data has 5 conversations, too few to learn from. | Run on QA fixtures; then a first run on real verified outcomes with each technique reviewed |
| 8 | Opt-out D1–D5 | You | D1 transactional messages exempt? D2 confirmation wording / send at all? D3 block the assignment message under `all`? D4 review requests promotional? D5 who may revoke? (Recommendations in `docs/whatsapp-sales-opt-out-proposal.md`.) **Not implemented until decided.** | New tests after implementation |
| 9 | Voice and images | You + WhatCRM | Redacted real WhatCRM webhook payloads for a voice note and an image; a provider choice (transcription / vision), a monthly cost cap and a retention period (`docs/whatsapp-ai-media-requirements.md`). | Fixture tests from the real payloads |
| 10 | Service families | You | Decisions in `docs/whatsapp-ai-product-family-approval-2026-12-27.md` | `ai:product-family list` |
| 11 | Remaining migrations | You | Approve section C (all six, or #1 and #6 first for local acceptance) | Up, down and up on QA first, then the development DB with backups |

When items 1–4 and 10 are done, the real knowledge and catalog mappings can be built, and the final Admin Agent Prompt is then prepared for your approval (Phase 3).
