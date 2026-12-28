# Sales WhatsApp AI knowledge base: Phase 1 read-only audit (2026-12-26)

Scope: verify what exists, compare production master data with the local database, and propose the import, the mappings and the minimum remaining changes.

Nothing in this phase changed the database, the website, Drive, n8n, Meta or GitHub. The only network calls were:
* one signed read request to the website catalog API, which was refused with 401;
* one Google OAuth token refresh to read the Drive credential's scope, which was refused with `unauthorized_client`.

No Meta call was made, because the token in `.env` has not been confirmed as the rotated one.

## 1. Baseline

| Check | Result |
|---|---|
| GitHub `main` | HEAD = origin/main = `9e71798c`. Nothing committed. |
| Working tree | 65 modified and 80 untracked paths. The sales-report work and the other CRM changes are preserved; nothing was reset. |
| Full regression | Re-run in this phase: see §10. Previous run: 1,939 tests, 0 failures, errors or skips. |
| Local DB lock | PostgreSQL pid 26548, idle in transaction since 15:02. The client process is 28716: `php artisan whatsapp:ai-sandbox --interactive --catalog-fixture=…`, started from a cmd window. This is the interactive sandbox session that was started by hand. It was not terminated. Close that window (or type `exit`) and the lock is released; its transaction is rolled back by design. |
| Local DB schema | The knowledge and catalog migrations (`2026_12_16_134620` … `2026_12_27_100000`) are **not applied** to `webaccertionaviationdb`. The sandbox applies them inside its rolled-back transaction, so knowledge, learning and catalog tables have never held real data locally. |

## 2. Requirement status (code evidence)

Statuses:
* **V**: implemented and verified by tests.
* **U**: implemented but not verified with real data or credentials.
* **P**: partial.
* **M**: missing.
* **B**: blocked.
* **A**: awaiting approval.

| # | Requirement | Status | Evidence / gap |
|---|---|---|---|
| 1 | Admin Agent Prompt is the runtime business prompt | V | `WhatsAppOpenAiClient::businessPrompt()`. `whatcrm.ai_sales_prompt_version` is empty, so no override is active. Safeguard layer `sales-safeguards-2026.12-v2`. `_prompt_sha256` is recorded. `WhatsAppAiEffectivePromptTest` (8 tests, including a real Admin PUT). |
| 2 | Prompt backup and rollback | V | `whatsapp:ai-prompt status/backup/restore`; backup `storage/app/ai-prompt-backups/…9c2e66b5.json` |
| 3 | Drive knowledge import (hash, evidence, idempotency, partial/failed handling, retire guard, run lock) | V (fixtures) / B (live) | `DriveKnowledgeSyncService`, `N8nKnowledgeDocumentParser`, advisory lock `728413903`, schedule `*/15` behind `AI_KNOWLEDGE_DRIVE_SYNC_ENABLED=false`. Tests run against real collector files. **Live: the credential is rejected** (see §5). |
| 4 | Per-page verification ledger (`wa-verify-<sha256>.json`) | V (CRM parser) / A (n8n) | Parser plus `KnowledgeVerificationLedgerTest`. n8n change is proposed in `docs/n8n-knowledge-verification-ledger-proposal.md`; not applied. |
| 5 | Freshness: 15-day commercial, 21-day non-commercial | V | Drive max age 21 days. Prices and availability never come from Drive; prices come only from the Meta catalog (24 h) or website notes (72 h). |
| 6 | Bounded retrieval (8 items, 3,000 chars, city filter, PG full-text) | V (fixtures) / U | `KnowledgeRetrievalService`, behind `AI_KNOWLEDGE_RETRIEVAL_ENABLED=false`. Never run on imported real items locally (tables not migrated). |
| 7 | Meta Catalog read-only sync | V (fakes) / B | `MetaCatalogSyncService` (GET only, cursor paging, complete-run absence, price parsing, conflict flag). Catalog ID in config = `1843230583459016`. **Never run:** token rotation unconfirmed. |
| 8 | CRM–website–Meta mapping | P | `CatalogProductMapper` and `KnowledgeProductResolver` (exact IDs and URLs only). **0 of 37 products have a website service type ID**, so nothing can map yet (§4). |
| 9 | Service and location discovery without a product name | P | Works for 18 of 37 products. The other 19 have no recognised service family (§4). |
| 10 | Native catalog send (max 5, labels to retailer IDs, same claim, no retry on uncertain, 24 h window, webhook HMAC and dedupe, orders = buying intent) | V (fakes) / B | `MetaCatalogMessageSender` and `MetaWhatsAppWebhookService`; PostgreSQL race tests. **Messaging credentials are all unset** (WABA, phone ID, token, app secret). |
| 11 | A: Hindi urgent air ambulance → deterministic handoff, no AI call | V | `WhatsAppHindiTerms`, router; 31-test file. |
| 12 | B: Hindi discovery | P | Covers 16 cities. **21 of the 33 production service cities have no Hindi spelling**: Delhi, Jaipur, Agra, Dehradun, Jammu, Katra, Daman, Diu, Mundra, Rajkot, Vadodara, Bhopal, Mysuru, Thiruvananthapuram, Kishangarh, Panaji and others. |
| 13 | C: explicit resend from the last eligible set | V / P | `CatalogSelectionService::lastSetForResend` keeps the gap, cap and uncertain rules. Gap: when a resend is refused, the AI's own text still goes out, which may say "sharing the options again" with no cards following. |
| 14 | D: 20 s Sales timeout | V | Timeout chain is consistent. Worst case per batch: 20 s AI + 20 s correction + 2 × 10 s sends ≈ 60 s. Limits: stale-processing recovery 30 min (minimum 5); batch cache lock 3,600 s; scheduler `withoutOverlapping(30)`; database queue `retry_after` 240 s (only used if `WHATCRM_AI_AUTO_DISPATCH=true`); default queue `sync`. Claims use a conversation row lock plus a single-processing check. Measured latency (Admin prompt run): p50 5.6 s, p95 9.2 s. |
| 15 | H: accurate booking and payment reasons | V | `booking_intent` only with an explicit selection this turn or a booking/payment reason. A recommendation alone stays `ai_requested_handoff`. |
| 16 | E: budget alternatives | P | Within budget: filtered. None within: **all** items, cheapest first, marked "above your budget". Missing: max 3, the price difference, strict vs flexible budget, and price-basis comparison (per person / boat / hour). The Meta item has no basis field; the website API returns `price_type`. |
| 17 | F: availability enquiry is not a handoff | P | Safeguard line and guard correction exist. The router has no availability trigger. The AI can still choose `needs_human` for an availability question, so a server rule is needed. |
| 18 | G: specific endings | M | No rule or check exists. |
| 19 | Formatter | V | 31 tests. Covers catalog body, prices, URLs and Hindi. Human, template, Lead Scoring, Review and Operations content is never formatted. |
| 20 | Buffer, debounce, re-entry, one follow-up, inactivity handoff | V | Existing tests in the r8 regression; unchanged. |
| 21 | Continuous learning | U | `WhatsAppAiSalesLearningService` runs weekly behind `whatcrm.ai_sales_learning_enabled=false`. It uses verified outcomes only (approved payment or completed ride), redacts transcripts, rejects prices, discounts and injection, deduplicates by hash and caps active items at 40. Techniques reach the prompt as style guidance. Never run locally. Learns techniques only; FAQs and facts are not learned, which is correct because they need evidence. |
| 22 | Customer links | V | `CustomerLinkResolver`: own domain only, never fetched. |
| 23 | Voice notes and images | B | Placeholder plus "please type". Real WhatCRM media payloads, provider, cost and retention approval are needed (`docs/whatsapp-ai-media-requirements.md`). |
| 24 | Opt-out | M / A | **No code handles STOP or unsubscribe today**: such a message goes to the AI like any other text. Proposal and D1–D5 are in `docs/whatsapp-sales-opt-out-proposal.md`. |
| 25 | Operations, Lead Scoring and Review isolation | V | No file of those areas is changed; the shared OpenAI timeout stays 10 s. |

## 3. Production export vs local database (by original IDs)

Export: `Downloads\crm-master-export`. 6 files, 1,233 records, all valid JSON. Counts match the expected table.

| Table | Export | Local | Same | Changed | Missing locally | Local only |
|---|---:|---:|---:|---:|---:|---:|
| products | 37 | 34 | 34 | 0 | 3 (Mundra Plane Ride, Daman Plane Ride, Late Fee) | 0 |
| services | 226 | 188 | 11 | 175 | 40 | 2 |
| extra_services | 79 | 66 | 40 | 21 | 18 | 5 |
| service_extra_service | 671 | 32 | 15 | – | 656 | 17 |
| service_locations → service_addresses | 187 | 150 | 150 | 0 | 37 | 0 |
| cities | 33 | 151,026 | 33 | 0 | 0 | – |

Changes in `services`:
* `fees_percent` differs on 175 rows. Production has 2.75 % (138 rows), 18 % (28) or 5 % (9), where local has 0.00. **This is a fee field.**
* `service_amount` differs on 11 rows (for example Lagoon 560 Mumbai 120,000 vs 80,000; Bagdogra–Gangtok private 85,500 vs 123,750; Indore–Omkareshwar–Ujjain 0 vs 37,500).
* Also: `terms_and_conditions` (13 rows), `description` (2), `status` (1, Zia Bella), and one rename ("5 Seater Speed Boat From Mumbai To Mandwa" → "Speed Boat From Mumbai To Mandwa and return").

Changes in `extra_services`: `status` (13 rows), names or descriptions (8), and amounts on 4 banners.

Facts verified:
* No duplicate IDs, and no product-name conflicts with the `products_name_unique` index.
* All service `product_ids` reference exported products; no service is linked to more than one product.
* All 33 cities, with their states and countries, already exist locally.
* Products: `service_ids`, `user_ids`, `vendor_id` and `display_image` are NULL in all 37 records. **The product → service relationship exists only as `services.product_ids`.** All 37 have `website_service_type_id = NULL`.
* Three products have no services: Helicopter Ride in Ahmedabad, Flower Shower, Empty.

Production data issues (report only, never fix by guessing):
* One location references a service missing from the export (`ee69e952…`, product Mumbai Shirdi Mumbai).
* Four locations pair a service with the wrong product. For example, the location for "Indore to Ujjain Helicopter – 4 people" is attached to **Yacht in Goa**, which would show Goa yachts at Indore. Another pairs "Jeanneau 34 Yacht In Mumbai" with Yacht in Chennai.

**Service locations cannot go into `service_addresses`:** `contact_person_name`, `address` and `contact_number` are NOT NULL there, and the export does not contain them. The 37 missing locations belong to 8 products.

## 4. Mapping coverage

| Group | Products |
|---|---|
| Recognised family (18) | Air Ambulance, Helicopter Joyride Pune, Helicopter Ride Mussoorie, Helicopter Ride Ahmedabad (no services), Hot Air Balloon, Chardham Yatra, Ujjain/Indore/Omkareshwar, Vaishnodevi Yatra, Daman Plane Ride, Mundra Plane Ride, Plane Ride Aligarh (0 active services), Plane Ride Mumbai, Private Plane Charters, Helicopter Charters, Speed Boat Mumbai, Yacht in Chennai, Yacht in Goa, Yacht in Mumbai |
| Sellable, family not recognised (10) | Helicopter Tour Mumbai, Helicopter Tour Bangalore, Gangtok–Bagdogra helicopter (27 services), Do Dham Yatra, Mumbai Shirdi Mumbai, Private Plane Joyride Ahmedabad, Private Plane Tour Hyderabad, Private Plane Tour Surat, Flower Shower, Commercial Plane / Ground / Train Ambulance (medical) |
| Add-ons, probably not discoverable (2) | Cab service, Hotel |
| Administrative placeholders (5) | Call Not Connected, Empty, Incoming Lead, No Requirement, Late Fee. Never renamed, disabled or deleted. |

* Fully mapped: 0.
* Website service type IDs: 0 of 37.
* Meta retailer IDs: unknown (catalog never synced).
* Ambiguous or duplicate mappings: none can be computed until both identifier sets exist.

Do Dham and Char Dham are separate CRM products (`f15d4a20…` and `d4da9f08…`) and must stay separate mappings.

**Why the families are a problem.** Families are hardcoded phrases in `WhatsAppDeterministicRouterService`. A new website or Meta product therefore needs a PHP change before discovery finds it, which breaks the "no new PHP for future changes" requirement.

### Identifier sources

| Identifier | Source | State |
|---|---|---|
| CRM product / service ID | CRM | present |
| Website service type ID | Website pushes `product.upsert` to `POST /api/website-catalog/products` (`WebsiteCatalogProductSyncService`, HMAC, idempotent by `event_id`; `reconcile=true` sets the ID on an exact, unique product name) | **never pushed to production** |
| Website product ID, location ID, slug, URL, price, `price_type`, capacity | Website catalog API (`WebsiteCatalogDataService::catalogIndex`), keyed by service type ID | **401 locally**: the local signing secret is not accepted |
| Meta retailer ID, internal product ID, price, availability, review status | `meta:sync-catalog` | blocked on token confirmation |

**Smallest compatible way to get the website service type IDs:**
1. The website owner runs the existing reconcile push once per website service type, with no API change. Exact unique names are set automatically; anything else returns 409 and is listed.
2. Note: with `reconcile=true`, a name that matches **no** CRM product creates a new CRM product. For the first run, the website owner should send the list instead, or we accept a CSV of `website_service_type_id → CRM product ID` that an admin approves. No name similarity is ever applied automatically.

## 5. Credentials and integrations

| Integration | Local state |
|---|---|
| Drive knowledge (`GOOGLE_DRIVE_KNOWLEDGE_*`) | All four set; Google rejects the token refresh with `unauthorized_client`, meaning the client ID and refresh token do not belong together. New dedicated `drive.readonly` credentials are needed. |
| Website catalog API | URL and secret set; API answers 401. The correct local secret is needed (or run the index on the server). |
| Meta Catalog read (`META_CATALOG_*`) | Token, catalog ID (`1843230583459016`, matches) and business ID are set. **Not used:** you need to confirm it is the newly rotated token. |
| Meta messaging (`META_WHATSAPP_*`) | All unset. Whether the Sales number can run Cloud API alongside WhatCRM is only answerable by `php artisan meta:whatsapp-verify` (GET only) once they are set. If WhatCRM holds the number through a non-Cloud connection, direct catalog sending is not possible without a migration, which needs separate approval. |
| n8n collector | Not visible to the n8n connector. 371 pages at five per run cannot meet a 15-day sweep. Runs report `partial_or_failed` even when healthy. The CRM never trusts the overall status, only per-page entries, so a failed discovery cannot mark the site refreshed on the CRM side. |

## 6. Proposed local import (awaiting approval)

**Target.** A new isolated PostgreSQL database, `accretion_ai_acceptance`, on the local server. It is a `pg_dump` copy of `webaccertionaviationdb`, so the development DB and `accretion_wave1_qa` stay untouched. The knowledge and catalog migrations are applied there with `migrate --path=<file>` only.

**Backup.**
1. `pg_dump -Fc` of the new database before the import.
2. Pre-import row counts and the sha256 of each export file are stored in the report.

**Import.** One PHP command in one transaction. Dry run first, which prints exactly the counts below.

| Table | Action |
|---|---|
| products | insert 3; no updates; NULL user, vendor and service-ID fields stay NULL |
| services | insert 40; update the 175 changed rows to the production values (**including `fees_percent` and 11 `service_amount` values; needs your approval**); keep the 2 local-only rows |
| extra_services | insert 18; update 21; keep 5 local-only |
| service_extra_service | insert 656 pairs; keep the 17 local-only pairs |
| service_addresses | **nothing** (incomplete records) |
| cities | nothing |
| users, vendors, leads, payments, WhatsApp data | nothing |

* Original IDs are kept, and nothing is truncated or deleted.
* Any foreign-key or unique error aborts the whole transaction.
* The service locations are kept as a read-only input to the mapping report instead: 186 usable rows; the 1 orphan and the 4 mismatched pairs are reported.

**Rollback.** Drop `accretion_ai_acceptance`, or restore its dump. The development DB is never touched.

## 7. Minimum changes for Phase 2 (after approval)

1. **Master data import** into the isolated DB (§6).
2. **Service families as data.** Today families are PHP phrases. Proposal: a reviewed family mapping that an Owner or Admin edits on the existing `/admin/ai-knowledge` page, stored with provenance. It needs one additive migration: a nullable `products.ai_service_family` plus `ai_discoverable` (default false), or a small mapping table. The router phrases stay as the customer-text classifier. Your family decisions for the 10 unrecognised sellable products and the 2 add-ons are needed; proposals are in §4.
3. **E budget:**
   * offer at most 3 closest alternatives;
   * show the price difference;
   * ask before going above a stated strict limit ("max", "not more than", "tak hi");
   * compare per-person budgets only when the item's price basis is known (from the website `price_type`), otherwise say the basis must be confirmed.
4. **F:** when the AI's only handoff reason is availability, keep the chat with the AI and send its reply with the availability disclaimer. Mandatory triggers keep priority.
5. **G:** a safeguard line plus a guard check that rewrites a generic closing ("let me know if…") once. It never adds a question to handoff, acknowledgement, opt-out or closing replies.
6. **C:** when an explicit resend is refused, send a fixed safe line ("I've just shared the options above; if they didn't arrive, our team will help") instead of the AI's "sharing again" text.
7. **B:** add Hindi spellings for the remaining 21 production cities.
8. **Opt-out:** implement only after D1–D5 are decided. Until then it is reported as not implemented.

## 8. Decisions needed from you

1. Approve the isolated acceptance DB and the import plan in §6, including applying the production `fees_percent`, `service_amount`, terms and status values to services in that DB only.
2. Approve the data-driven family mapping (migration) and the families for the 12 unrecognised products.
3. Confirm whether the Meta token in local `.env` is the newly rotated one.
4. Provide new dedicated read-only Drive credentials and the correct local website catalog secret (or let the website owner run the reconcile push).
5. E: what counts as a strict budget, and may the AI offer options above budget when the budget is stated as approximate?
6. Opt-out D1–D5.
7. Real redacted WhatCRM voice and image payloads, if media support is wanted now.

## 9. GO / HOLD (Phase 1)

| Area | Verdict | Reason / next action |
|---|---|---|
| Local code | GO for continued local work | Regression clean (§10); E, F and G pending at the time; see §11 |
| Local master data | HOLD | §6 superseded by the minimal plan in §11.2 |
| Website knowledge accuracy | HOLD | Live Drive items never imported; credential invalid |
| Live Drive sync | HOLD | `unauthorized_client`; owner: you (Google Cloud console) |
| Verified product mappings | HOLD | 0 website type IDs, 0 retailer IDs |
| Meta Catalog sync | HOLD | Token rotation unconfirmed |
| Direct Meta catalog sending | HOLD | Messaging credentials unset; coexistence with WhatCRM unverified |
| Continuous learning | HOLD | Built, never run on real data; tables not migrated locally |
| Final Admin prompt | HOLD | Written after mappings are verified (Phase 3) |
| Customer-facing AI | HOLD | |
| Production deployment | HOLD | |

## 10. Regression (this phase)

Full SQLite suite (249 test files, run r9, 2026-12-26): 1,939 tests, 40,226 assertions, 0 failures, 0 errors, 0 skipped. Identical to the r8 baseline. No code was changed in Phase 1.

## 11. Revised Phase 2 plan (user revision, 2026-12-26)

The isolated `accretion_ai_acceptance` database is **not** created. The six export files are a read-only reference for authoritative CRM identifiers and relationships, not a source to synchronise the local database. Local prices, `fees_percent`, terms, statuses and every financial value stay as they are. Customer-facing prices come only from the website and the approved Meta Catalog, never from local CRM prices.

### 11.1 What the AI actually reads from CRM master data

| Table | Used by the Sales AI | Needed for discovery / mapping |
|---|---|---|
| `products` | Discovery (family), mapping (CRM product ID ↔ website type ID ↔ Meta retailer), lead `product_ids` | **Yes** |
| `services` | Only to fill the lead's `service_ids` after a handoff (`resolveService`) | Only for sellable services of AI-served products |
| `extra_services`, `service_extra_service` | Never (used by quotes, invoices, vendor pricing) | **No** |
| `service_addresses` | Never | **No** (and incomplete in the export) |
| `cities` | Never directly; catalog `city:` notes are used | **No** (all 33 already local) |

### 11.2 Minimal import (dry run only; awaiting approval)

Inserts only; no update, delete or truncate. Original IDs. One transaction.

| Records | Count | Detail |
|---|---:|---|
| Products to insert | 2 | Mundra Plane Ride (`b1bc0b81…`), Daman Plane Ride (`38a03d7d…`). `website_service_type_id`, `user_ids`, `vendor_id` stay NULL. |
| Products excluded | 1 | Late Fee (administrative) |
| Services to insert | 33 | Gangtok–Bagdogra 9, Mundra 6, Yacht in Goa 5, Ujjain/Indore/Omkareshwar 3, Yacht in Chennai 2, Helicopter Tour Bangalore 2, Daman 2, Helicopter Charters 1, Speed Boat Mumbai 1, Helicopter Joyride Pune 1, Helicopter Tour Mumbai 1. New rows carry their production `service_amount` and `fees_percent`; **no existing row changes**. |
| Services excluded | 7 | Late fee ×2, Late Arrival Fee, Banner printing / holding charges, Jetty entry pass, Payment collection fee |
| Extra services, pairs, addresses | 0 | Not used by the AI |

Invalid production service-location relationships (reported, never imported):
1. Location `ad8e345d…` (Mumbai Shirdi Mumbai) references service `ee69e952…`, which is not in the export.
2. Location `676519d6…` (Cab service) uses "Bagdogra -Gangtok Cab" of the Gangtok–Bagdogra helicopter product.
3. Location `42a3a465…` (Yacht in Mumbai) uses "12 Seater Speed Boat From Mumbai To Alibaug" of Speed Boat Mumbai.
4. Location `30ce2c01…` (Yacht in Goa) uses "Indore to Ujjain Helicopter (One way) - 4 people".
5. Location `b97803cf…` (Yacht in Chennai) uses "Jeanneau 34 Yacht In Mumbai".

Safety: `pg_dump -Fc` of the two tables before the import; pre and post row counts; export sha256 recorded in the plan file. Rollback: delete exactly the 35 inserted IDs (they are new, so nothing else references them until used), or restore the dump.

The family migration (§11.3) is also a persistent change to the development DB and is applied with `migrate --path=database/migrations/2026_12_28_100000_add_ai_service_family_to_products_table.php` only after approval.

### 11.3 Data-driven service family (built)

* Migration `2026_12_28_100000_add_ai_service_family_to_products_table.php`: nullable `ai_service_family`, `ai_discoverable`, `ai_family_updated_by`, `ai_family_updated_at`. Additive and reversible. NULL means unchanged behaviour.
* `ProductServiceFamilyService`: the stored family wins when it is a known family; `ai_discoverable = false` excludes; otherwise the product name is classified exactly as before. Used by service discovery and the mapping report.
* `php artisan ai:product-family list | set | clear` (Owner/Admin, `--by` required, `--dry-run`), logged before/after. No family value is set anywhere yet: the proposals for the 12 unrecognised products remain decisions for you.

### 11.4 Findings implemented

| Finding | Change |
|---|---|
| E | Within budget first. When nothing fits: at most 3 closest priced options, each with `{{catalog_budget_gap:Kn}}`, which the CRM renders from the same verified price; an invented gap rejects the reply. Strict wording ("max", "not more than", "tak hi", "से ज़्यादा नहीं") sends no cards and asks first. A per-person budget is never compared with a catalog price whose basis is unknown. Budget alone is not a handoff. |
| F | When the AI's only handoff reason is availability (or budget), the AI keeps the conversation. A handoff-worded draft is replaced by the fixed availability reply. Booking, payment, explicit selection, urgent, air ambulance, discount, cancellation, complaint, human request, quote and charter requests still hand off. |
| G | Safeguard line, plus a filter that removes a generic closing sentence. It only removes text, never a sentence with a digit, price token or URL, and never leaves a near-empty reply. Flag `WHATSAPP_AI_GENERIC_ENDING_FILTER_ENABLED`. |
| C | When an explicit resend is refused (just sent, uncertain or daily cap), a fixed line pointing to the options above replaces the AI's "sharing again" text. |
| B | Hindi spellings for all 33 production service cities. |

Safeguards are now `sales-safeguards-2026.12-v3` (v2 plus the E, F and G lines). Rollback: `WHATSAPP_AI_SALES_SAFEGUARDS_VERSION=sales-safeguards-2026.12-v2`. If the local `.env` pins v2, v2 stays in force until it is changed.

### 11.5 Still blocked (unchanged)

Website IDs (local catalog secret refused, 401), Drive (`unauthorized_client`), Meta Catalog (token rotation unconfirmed), Meta messaging (credentials unset), opt-out (D1–D5), media (payload samples).

Acceptance tests use the QA database, throwaway schemas and rollback fixtures; no separate acceptance database is needed for any test written so far.

## 12. Regression after the §11 changes (run r10)

Full suite, 250 test files, including the 42 PostgreSQL files on `accretion_wave1_qa`: **1,977 tests, 40,371 assertions, 2 failures, 0 errors, 0 skipped.** All the new tests pass (17 in `MetaCatalogMessagingTest`, 19 in `WhatsAppAiFindingsBGTest`). Both failures are outside the WhatsApp AI code:

1. `FinancialProtectionPostgresTest::test_genuinely_concurrent_http_requests_create_one_reversal`: "Both HTTP workers must overlap at the database lock". This is a timing-dependent concurrency test; run alone, all 33 tests pass.
2. `Wave2LeadStatusPostgresAcceptanceTest::test_owner_status_shortcut_stays_field_scoped_and_standard_followup_is_available` fails on every run: it expects 422 and gets 200. Cause: `app/Services/LeadStatusTransitionService.php` was edited at 18:48 on 2026-12-26, outside this task (a Super Admin may change the status of a completed ride when a reason is given). It passed in r9, before that edit. This file is not changed here; the owner of that change needs to decide whether the test or the change is correct.

The new `tests/Feature/Knowledge/ProductServiceFamilyPostgresTest.php` runs the migration up, use and down inside the rolled-back QA transaction. It passed twice in a row, so the QA schema is unchanged.
