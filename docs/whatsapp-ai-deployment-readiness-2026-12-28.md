# WhatsApp Sales AI — Deployment Readiness Package (2026-12-28)

**Verdict (final release corrections):** the code is ready for manual deployment with every new AI integration **off**. Activating catalog cards and Drive knowledge waits on the items in section 7: direct Meta messaging credentials, one approved internal test send, the Drive token, mapping confirmation, and the n8n JSON. The Wave2 status rule is resolved.

## 1. Local database state (dev `webaccertionaviationdb`, 127.0.0.1, APP_ENV=local)

| Batch | Migration | Effect |
|---|---|---|
| 111 | `2026_12_28_100000_add_ai_service_family_to_products_table` | applied 2026-12-27 (approved earlier) |
| 112 | `2026_12_15_182225_add_delivery_tracking_to_whatsapp_ai_reply_batches_table` | 5 columns on `whatsapp_ai_reply_batches` |
| 113 | `2026_12_16_134620_create_ai_knowledge_tables` | 3 new tables |
| 114 | `2026_12_16_200000_add_ai_followup_tracking_to_whatsapp_ai_tables` | `batch_type`, and 2 follow-up columns on conversations |
| 115 | `2026_12_17_100000_create_whatsapp_ai_usage_and_learning_tables` | 2 new tables |
| 116 | `2026_12_26_100000_extend_ai_knowledge_for_drive_and_meta_catalog` | knowledge columns, PG full-text index, 3 new tables |
| 117 | `2026_12_27_100000_add_meta_catalog_messaging` | 5 batch columns, `meta_whatsapp_webhook_events` |
| 118 | `2026_12_28_110000_add_marketing_opt_out_to_whatsapp_contacts` (new, opt-out) | 2 nullable contact columns, `whatsapp_consent_events` |

Safety evidence:
- **Precheck:** each migration ran only after a precheck of the database identity, other sessions and queued jobs. The 12 old Google Chat jobs were left alone and no worker was running.
- **Backups:** verified with `pg_restore --list` and stored in `storage/app/db-backups/2026-12-27-ai-migrations/` and `2026-12-28-opt-out/`.
- **Pretend:** `--pretend` showed additive DDL only.
- **Rehearsal:** each was rehearsed on the QA database in disposable schemas (`WhatsAppAiMigrationsPostgresTest`, `AiKnowledgeDrivePostgresTest`, `MetaCatalogDeliveryPostgresTest`, `WhatsAppOptOutMigrationPostgresTest`).
- **Apply:** each was applied with `--path`, one per batch.
- **Integrity:** content hashes of every pre-existing row (contacts, conversations, batches, products, services, leads, payments, messages) are unchanged.
- **Status:** `migrate:status` shows no pending migrations.

Local send risk: the dev environment holds a real WhatCRM send URL and token, and the AI agent setting is enabled. The Sales AI can now send for real if `whatsapp:process-ai-replies` or the scheduler is run against the dev DB. Do not run the scheduler, workers or reply commands locally. All tests fake HTTP.

## 2. What changed in this round

| Area | Files | Behaviour |
|---|---|---|
| Continuous learning | `app/Services/WhatsApp/WhatsAppAiSalesLearningService.php`, `app/Console/Commands/LearnAiSalesTechniques.php`, new `app/Console/Commands/RetireAiSalesTechniques.php` | Flag enforced inside `run()` for every caller. `--dry-run` writes nothing. The transcript is passed as role-tagged JSON data. Every technique must cite AGENT lines. Layered validation: hard rejects for price, discount, commitment, personal data and injection; human review for product, place, schedule, safety, policy, self-reported facts and customer echoes. Near-duplicate prevention. Run tracking in `ai_knowledge_sync_runs`. Cap retirement and manual or run rollback are audited (`ai:learning-retire`). |
| Learning review UI | `app/Http/Controllers/AiKnowledgeReviewController.php`, `resources/views/admin/pages/ai-knowledge/review-index.blade.php`, `review-show.blade.php` | A "Learned sales techniques" scope on `/admin/ai-knowledge`, with approve, reject and retire through the existing `KnowledgeReviewService` (Owner and Admin only). Source links render only for http(s) URLs. |
| Opt-out | new `app/Services/WhatsApp/WhatsAppOptOutService.php`, new migration, `app/Services/WhatsAppAiReplyService.php`, `app/Services/WhatCrmAssignmentCustomerMessageService.php`, `app/Services/WhatsApp/WhatsAppSafeReplies.php`, `config/whatcrm.php` | **Disabled by default** (`WHATSAPP_AI_OPT_OUT_ENABLED`). Whole-message English, Hinglish and Hindi detection. One confirmation (D2). An audit row for every opt-out and restoration. Suppression at the single send gate (`claimSend`), covering queued batches, follow-ups, catalog cards and acknowledgements. A message after opting out goes to a human. Assignment notice suppressed (D3). Staff-only restoration with a consent note (D5). The D4 check is exposed but not wired, because Review AI must not be modified. |
| Service families | new `config/whatsapp_service_families.php`, `app/Services/WhatsAppDeterministicRouterService.php`, `app/Services/WhatsApp/ProductServiceFamilyService.php`, `app/Console/Commands/AiProductFamily.php` | A config-driven registry of phrases, requirements, add-on type, medical urgency and custom-quote flags. `helicopter_transfer`, `flower_shower`, `ground_ambulance`, `train_ambulance`, `cab_addon` and `hotel_addon` are registered but **disabled** until the owner confirms. An enabled medical family hands over P1 (`urgent_medical_transport`). Add-ons are never discovered as a standalone trip. |
| Duplicate products | `app/Services/WebsiteCatalogProductSyncService.php`, `config/crm.php` | A website upsert whose name only differs in case, punctuation, word order or filler words is refused with "manual mapping required" instead of creating a second Product (`CRM_WEBSITE_PRODUCT_NEAR_DUPLICATE_GUARD`, default on). |
| Prompt | `docs/whatsapp-ai-admin-agent-prompt-final-draft-2026-12-28.md` | Final Admin Agent Prompt **draft**. Not saved. |

New tests:
- `tests/Unit/WhatsAppAiSalesLearningSafeguardsTest.php` (7)
- `tests/Unit/WhatsAppOptOutTest.php` (22)
- `tests/Unit/WhatsAppServiceFamilyRegistryTest.php` (4)
- `tests/Feature/WhatsApp/WhatsAppOptOutMigrationPostgresTest.php` (1)

Existing tests adapted to the new contract, with no assertion weakened:
- `WhatsAppAiSalesLearningTest`: the flag is enabled in setUp; fixtures carry `agent_lines`; the input check moved from `AGENT:` to `"role":"AGENT"`.
- `WhatsAppAiLearningLockPostgresTest`: the flag is enabled before the lock assertions.

## 3. Deployment file set

The complete list is in `docs/whatsapp-ai-deployment-file-list-2026-12-28.md` (155 paths, of which tests and docs are not deployed).
- **Shared files:** `app/Console/Kernel.php`, `routes/web.php`, `routes/api.php`, `.env.example`, `app/Providers/AppServiceProvider.php`, `resources/views/admin/layouts/header.blade.php` and `config/crm.php` differ from HEAD only by WhatsApp AI hunks (verified with `git diff`). They can be taken whole from this working tree.
- **Must NOT be part of this package** (other CRM work in the same working tree): `app/Services/LeadStatusTransitionService.php`, `SalesAmountCalculator`, `TargetIncentiveService`, `OwnerDashboardService`, the Sales*Service files, the KPI and report exports, `Lead`/`LeadRefund` models, the `ClientController`/`ReportController`/`TargetController`/`UserController`/`GoogleLoginController` controllers, their views, and the test-environment guard files.
- **Dependencies:** the AI code relies only on code already in HEAD `9e71798c` (`LeadStatusTransitionService::displayedBusinessStatus`, `hasEffectiveApprovedPayment`, `EffectivePaymentStatusResolver`, `RefundApproval`).

## 4. Production deployment sequence (when authorised)

1. **Preflight:** confirm the image tag and that the production `.env` exists (the deploy workflow checks this). Confirm no long-running job is in flight. Set `WHATCRM_AI_AUTO_DISPATCH=false` and disable the AI agent in Admin settings, so nothing sends during rollout.
2. **Backup:** a full `pg_dump -Fc` of production, verified with `pg_restore --list`. Record row counts for `whatsapp_ai_reply_batches`, `whatsapp_conversations`, `whatsapp_contacts`, `products`, `services` and `migrations`.
3. **Migration status:** `php artisan migrate:status` in the app container. Do not assume it matches local. Any unexpected pending migration means stop.
4. **Files:** build the image from a branch containing only the package in section 3. No `--dev` dependencies are needed and there are no new packages.
5. **Configuration:** add the new keys from `.env.example`, keeping every new capability off:
   - `META_CATALOG_SEND_ENABLED=false`, `META_WHATSAPP_WEBHOOK_ENABLED=false`, `AI_KNOWLEDGE_DRIVE_SYNC_ENABLED=false`, `WHATCRM_AI_SALES_LEARNING_ENABLED=false`, `WHATSAPP_AI_OPT_OUT_ENABLED=false`
   - the `WHATSAPP_AI_FAMILY_*_ENABLED` flags set to false
   - `WHATSAPP_AI_SALES_SAFEGUARDS_VERSION=sales-safeguards-2026.12-v3`
   - Decide `WHATSAPP_AI_HANDOFF_ACK_ENABLED` and `WHATCRM_AI_INACTIVITY_FOLLOWUP_ENABLED` explicitly. Both default to **on** once migration #3 exists.
6. **Migrations:** one at a time with `--path`, in this order:
   1. `2026_12_15_182225`
   2. `2026_12_16_134620`
   3. `2026_12_16_200000`
   4. `2026_12_17_100000`
   5. `2026_12_26_100000`
   6. `2026_12_27_100000`
   7. `2026_12_28_100000` (if it is not already there)
   8. `2026_12_28_110000`

   Never run a bare `migrate`.
7. **Cache:** `php artisan config:cache`, `route:cache`, `view:cache` (all three were verified to compile locally).
8. **Workers:** `php artisan queue:restart`, then confirm the workers came back (the automation-health page).
9. **Scheduler:** confirm `crm:scheduler-heartbeat` and check `schedule:list`. The hourly `ai:sync-website-knowledge` activates once `ai_knowledge_items` exists, if `WHATCRM_AI_KNOWLEDGE_SYNC_ENABLED` is true. Set it false until the website secret and IDs are fixed, to avoid hourly 401 noise.
10. **Smoke tests:** login; the Sales inbox; the Operations inbox (unchanged); `/admin/ai-knowledge` as Owner (200) and as Sales (403); Owner and Sales dashboards; a payment-approval screen opens read-only.
11. **Controlled AI activation:** re-enable the AI agent for an internal test number first. Check one reply, one handoff, one follow-up and the usage events. Then enable for customers.
12. **Catalog and knowledge:** `meta:sync-catalog` (read-only GET) and `meta:catalog-mapping-report`; then `ai:sync-drive-knowledge --dry-run`, then the real run; review on `/admin/ai-knowledge`. Native catalog send only after WhatCRM coexistence is verified and a separately approved internal test send.
13. **Monitoring (first 48 h):** watch the `whatsapp.ai.*` logs (reply_rejected, handoff_kept_with_ai, customer_opted_out, delivery uncertain), `whatsapp_ai_usage_events` tokens and latency, failed_jobs and the automation incidents.

## 5. Rollback plan

- **Emergency AI disable (seconds, no deploy):** turn off the WhatsApp AI agent in Admin settings, or set `WHATCRM_AI_AUTO_DISPATCH=false` and run `config:cache`. The send gate rejects every AI send when the setting is not ready. Human WhatsApp work continues.
- **Feature-level rollback:** turn the individual flags back off (catalog send, webhook, Drive, learning, opt-out, families, ending filter). Set `WHATSAPP_AI_SALES_SAFEGUARDS_VERSION` to v2 or legacy. Restore the Admin prompt from its saved version history.
- **Learned techniques:** `php artisan ai:learning-retire --run=<id> --reason="..."` (audited). Knowledge items: retire them in `/admin/ai-knowledge` or with `ai:knowledge-rollback`.
- **Code:** redeploy the previous image tag. All new code tolerates the new tables and columns being present, and the old code ignores them.
- **Queue and workers:** `queue:restart`. Inspect `failed_jobs` before any retry. Never bulk-retry AI reply jobs: delivery may already have happened, and batches in an uncertain state are not resent by design.
- **Migrations:** rollback is possible in reverse order with `migrate:rollback --path`, but it drops new production data (delivery records, usage events, knowledge revisions, consent events). First `pg_dump` those tables, or simply leave the additive schema in place and roll back code only (recommended). **Never drop `whatsapp_consent_events` without exporting it:** it is the opt-out audit trail.
- **Roll back immediately if any of these happen:** a duplicate or unexpected customer message, an AI reply to the Operations number, any change to payment, refund, Sales Amount or Profit figures, a 5xx on the Sales or Operations inbox, or a quoted price that did not come from a catalog token.

## 6. Configuration checklist (names only, never values)

Final minimal production `.env` additions are in `.env.example` (WhatsApp AI block). Already present and reused, with nothing new needed:
- Sales 786 (`WHATCRM_SEND_MESSAGE_URL` / `WHATCRM_SEND_MESSAGE_TOKEN`): all normal Sales customer messages (text, media, templates)
- `OPENAI_*`
- the Operations WhatCRM keys (untouched)

| Setting | Needed for | Local status |
|---|---|---|
| `GOOGLE_DRIVE_KNOWLEDGE_CLIENT_ID` / `_CLIENT_SECRET` / `_REFRESH_TOKEN` / `_FOLDER_ID` | Drive knowledge | set. **The refresh token belongs to the backup OAuth client**, not the knowledge client: its fingerprint equals `GOOGLE_DRIVE_BACKUP_REFRESH_TOKEN`, and Google answers `unauthorized_client`. Mint a `drive.readonly` refresh token with the knowledge client (same client ID and secret); no new OAuth app. |
| `META_CATALOG_ACCESS_TOKEN`, `META_CATALOG_ID` | catalog sync | set and verified read-only (GET): 145 products, 3 pages, 145 unique, 138 priced INR, 145 with image. It is not the previously exposed token. |
| `META_CATALOG_SYNC_ENABLED`, `META_CATALOG_SEND_ENABLED` | sync and cards | false. Turn sync on first; send only after the mapping is confirmed and the controlled internal test |
| `META_WHATSAPP_WABA_ID`, `META_WHATSAPP_SALES_PHONE_NUMBER_ID`, `META_WHATSAPP_ACCESS_TOKEN` | catalog cards (direct Meta Cloud API, the only catalog transport) | **not set locally.** Required before `META_CATALOG_SEND_ENABLED=true`: a system-user token with `whatsapp_business_messaging` for the Sales WABA. The existing `META_WHATSAPP_TOKEN` (internal sales-update sender) is not reused; its read-only check returned 401/190 (invalid or expired). |
| `META_WHATSAPP_WEBHOOK_ENABLED`, `META_WHATSAPP_WEBHOOK_INBOUND_ENABLED` | direct Meta webhook | false (inbound stays on WhatCRM) |
| `WHATSAPP_AI_GUARD_CORRECTION_ENABLED`, `WHATSAPP_AI_HANDOFF_ACK_ENABLED` | approved corrections | default false. Set **true** in production (they were on for all local acceptance) |
| `WHATSAPP_AI_SALES_PROMPT_VERSION` | prompt | leave **empty**, so the saved Admin AI Agent Prompt is used |
| `AI_KNOWLEDGE_DRIVE_SYNC_ENABLED`, `…_CONSUMPTION_ENABLED`, `AI_KNOWLEDGE_RETRIEVAL_ENABLED` | Drive knowledge | false until the Drive token works and a dry run passes |
| `WEBSITE_CATALOG_*` | website notes and prices | set; the HMAC secret gets a 401. Optional: catalog prices come from Meta |
| `WHATSAPP_AI_OPT_OUT_ENABLED`, `WHATSAPP_AI_FAMILY_*_ENABLED` | opt-out and families | off, pending owner decisions |
| `META_BUSINESS_ID` | — | removed (unused) |

## 7. GO/HOLD criteria status

| Criterion | Status |
|---|---|
| Catalog transport | Restored to the approved design: native catalog cards go only through the direct Meta Cloud API (`POST /{sales phone number id}/messages`). Normal Sales 786 messaging stays on WhatCRM. The WhatCRM catalog path was removed, and `WhatCrmOutboundMessageService.php` is again identical to HEAD. Operations is not reachable from this path |
| Catalog delivery evidence | Contract-level (tests and sandbox payloads). **Needs** the `META_WHATSAPP_*` credentials, a read-only check that the phone number ID belongs to the Sales WABA, and one approved internal test send to a staff number |
| Meta Catalog mapping | 137 of 145 mapped by the confirmed URL-folder rule to exact CRM products. 7 un-priced charters and `nityay-yacht-in-goa` (URL file name ≠ retailer ID: fix in Meta) stay unmapped. **Owner confirmation of `url_folder_map` is needed** before send |
| Drive knowledge | **Blocked:** wrong refresh token (see section 6) |
| n8n collector | 5 issues confirmed from the run reports. Corrections are in `docs/n8n-knowledge-workflow-corrections-2026-12-28.md`. Exact node edits need the workflow JSON and the failed-execution error |
| Admin prompt | Final paste-ready prompt: `docs/whatsapp-ai-admin-agent-prompt-final-2026-12-28.txt`, tested locally (section 8). Not saved to production |
| Security | No open issue. Injection, discount, payment and urgent scenarios pass or fail safe |
| Lead status (Wave2) | **Resolved** under the approved rule. Only an actual Super Admin may change a completed ride's status, and only with a reason. Owner and all other roles behave as before. 3 targeted changes in `LeadStatusTransitionService.php`; the owner's other edits are kept. Wave2 suite: 10/10 |
| Full regression | See section 9 |
| Browser acceptance | 5 fixture-free standalone Playwright suites pass. 15 suites need rendered page fixtures from a logged-in session |

## 8. Live-model acceptance (final round)

Real OpenAI model, nothing sent (WhatCRM and Meta recorded), and every run rolled back.

| Run | Prompt | Scenarios × repeats | Checks | p50 / p95 | Tokens/reply | Provider errors |
|---|---|---|---|---|---|---|
| Real 145-item catalog | current Admin | 14 × 3 | 332 / 336 | 9.4 s / 17.5 s | 6,257 | 0 |
| Fixture acceptance | current Admin | 19 × 3 | 363 / 366 | 6.3 s / 9.6 s | 6,146 | 0 |
| Real catalog | **final draft** | 14 × 3 | 334 / 336 | 5.2 s / 9.5 s | 5,221 | 0 |
| Fixture acceptance | **final draft** | 19 × 3 (7 runs repeated after a network outage) | 363 / 366 | 5.4 s / 6–20 s | 5,362 | 0 in valid runs |

- **Remaining misses (all safe direction):**
  - 2 check false positives: a correct refusal names "vendor costs".
  - The model once showed different yachts than the one the customer later named, so no selection was recorded.
  - The model once described a single verified ride in Hindi text without its card.
- **Provider errors:** an earlier final-draft run had 18 errors. They were DNS failures ("Could not resolve host"), connection resets and timeouts during a local network outage and machine sleep (one "timeout" lasted 5 hours), so it was discarded and repeated. With a stable network, 0 errors across 147 runs. No retry or timeout change is justified.

**Defects corrected in this round:**
1. **Options announced without cards.** When candidates exist and the reply presents options but none were selected, the named options are attached as cards, otherwise the top-ranked ones (`options_without_cards` → `cards_attached`). After a rejected card send, the text fallback names the options.
2. **Uncertain catalog sends** are never retried and get no text fallback. A definite rejection falls back to text once.
3. **Inconsistent discount handling.** "Give me / can we get a (N%) discount", "N% off" now hand off deterministically (`discount_approval_request`). GST and advance percentages do not.
4. **Missing handoff acknowledgement (found in this round).** Message and handoff timestamps have whole-second precision. A handoff in the same second as the previous AI reply counted that reply as "someone already wrote", so the customer got no acknowledgement. The ack now ignores only outgoing messages stored before the handoff in that second, at all three acknowledgement sites. Discount ack went from 1/3 to 3/3. A person writing after the handoff still blocks it.
5. **Hindi city names** match Latin catalog mappings. Catalog price tokens are an allowed price source.

## 9. Regression (final tree)

Run r13 on the final working tree, SQLite and PostgreSQL (`accretion_wave1_qa`, `--path`-only discipline): 255 files, **2,034 tests, 40,725 assertions, 0 errors, 0 skipped, 1 failure**.

The failure is `Wave2LeadStatusPostgresAcceptanceTest::test_owner_status_shortcut_stays_field_scoped_and_standard_followup_is_available`. It comes from the owner's uncommitted `LeadStatusTransitionService` change, which also grants Owners the new completed-ride status change because `authorizationRole()` maps OWNER to SUPER_ADMIN. The correction is proposed, not applied, so the test is neither weakened nor skipped.

Covered by the suite: financial formulas (Sales Amount, Booking Profit, P&L, incentives), payments, refunds and reversals, dashboards, roles, Google Chat, APIs, scheduler and queue guards, Operations WhatsApp, and every WhatsApp AI and catalog path.

## 10. Final release corrections (2026-12-28)

- **Wave2:** resolved under the approved rule. Only an actual Super Admin may change a completed ride's status, and only with a reason. Owner and all other roles are unchanged.
- **Catalog transport:** restored to the direct Meta Cloud API. Normal Sales 786 messaging stays on WhatCRM, and `WhatCrmOutboundMessageService.php` is identical to HEAD. Operations files are untouched.
- **Catalog sending:** stays off (`META_CATALOG_SEND_ENABLED=false`). The `META_WHATSAPP_*` messaging credentials are not set locally, and the only other Meta messaging token (`META_WHATSAPP_TOKEN`) fails a read-only check with 401/190.
- **Full regression on the final tree** (SQLite + PostgreSQL `accretion_wave1_qa`, run r14): 255 files, **2,031 tests, 40,711 assertions, 0 failures, 0 errors, 0 skipped**. The test count fell from 2,034: 6 WhatCRM-transport tests were removed, and 2 Meta-transport tests plus 1 Super Admin test were added.
- **Live-model sandbox smoke** (nothing sent, rolled back): 8 runs, 57/58 checks, 0 errors, 0 blocked requests. All 6 card messages went through the Meta Cloud client path. The one miss is the known `price-classic` "team will confirm" case on the current Admin prompt.
