# WhatsApp AI knowledge: Drive knowledge, Meta Catalog reference, retrieval

Decision log for the Sales WhatsApp AI knowledge layer. Decisions dated 2026-12-25 were approved by the business owner. Status: implemented locally, **not deployed**. Every new capability is disabled by default.

## 1. Pipeline

```
Website ──► n8n collector (Gemini) ──► Google Drive folder crm_knowledge_base
                                              │  read-only, every 15 min, only new/changed files
                                              ▼
                         ai:sync-drive-knowledge ──► ai_knowledge_sources / _items / _revisions
                                                              │  local DB only
Customer message ──► WhatsAppAiRuntimeDataService ──► KnowledgeRetrievalService ──► prompt (CRM_WEBSITE_AI_NOTES)

Meta Catalog ──► meta:sync-catalog (GET only, hourly) ──► meta_catalog_products (read-only reference + mapping)
```

* No Google Drive, Meta or AI call is made during a customer conversation. Retrieval reads the local database only.
* Deterministic JSON imports use no AI tokens.
* All imported text is untrusted data. It is verified (hashes, evidence), validated (size, encoding, prompt-injection patterns) and placed in the prompt as reference data, never as instructions.

## 2. The n8n contract (verified on all 115 files, 2026-12-25)

| File | Meaning |
|---|---|
| `wa-knowledge-<sha256>.json` | Knowledge document, `source_type: n8n_website`, `schema_version: 1` |
| `wa-review-<sha256>.json` | Review artifact, `source_type: n8n_website_review`; never customer-facing |
| `wa-run-latest-manual.json`, `wa-run-latest-weekly.json` | Run reports, **overwritten after every batch** |

* The filename hash equals the `source_key` suffix.
* `source_content_hash` = sha256(`source_text`), and each item's `content_hash` = sha256(`content`). The CRM checks both.
* Every item's `metadata.evidence` quote must occur in the normalized `source_text`.
* `item_key` (`n8n_website:<hash>`) is treated as an opaque, stable identity.
* `extraction_status` is `complete`, `partial` (some items were rejected by n8n), `failed` or `incomplete`.
* `run_status` is `partial_or_failed` even for healthy runs. Only per-page `results[]` entries are used as evidence.
* Any change to this contract fails `tests/Unit/Knowledge/N8nKnowledgeContractTest.php`. That test runs against real collector files in `tests/Fixtures/n8n-knowledge/`, which hold public website text only.

## 3. Freshness

| Source | Target | Maximum age | Clock |
|---|---|---|---|
| Drive knowledge | 15 days (collector interval) | 21 days (`AI_KNOWLEDGE_DRIVE_MAX_AGE_DAYS`) | Collector `fetched_at` of a document whose hash matches; or a run-report page entry with the same Drive file ID **and** page hash |
| Website API notes (existing) | — | 72 h (`whatcrm.ai_knowledge_max_age_hours`, unchanged) | Website API sync |
| Meta Catalog | hourly | 24 h for eligibility (`META_CATALOG_PRICE_MAX_AGE_HOURS`) | Last sync that saw the item |

Rules:

* Import time and Drive `modifiedTime` never refresh knowledge.
* A review decision never refreshes knowledge.
* Expired items are never presented as current. They simply drop out of retrieval; nothing is deleted.
* Pricing, availability, discounts and booking confirmation never rely on Drive knowledge. Every retrieved block says so.
* Freshness is tracked per source and per item. An item is re-verified only against the page hash its evidence was confirmed on (`metadata.verified_source_hash`).

**Known limit (n8n):** run reports are overwritten after every five-page batch, so per-page evidence from earlier batches is lost. Pages the collector skips will age out after 21 days even if they are unchanged. The minimal n8n change that fixes this is described separately in `docs/n8n-knowledge-verification-ledger-proposal.md`. n8n was not modified.

## 4. Import rules (`DriveKnowledgeSyncService`)

* Only new or modified files (Drive file ID + MD5) are downloaded. Downloads are size-capped and MD5-checked. Each document is applied in its own transaction under row locks.
* Runs are exclusive across containers: a PostgreSQL advisory lock (key `728413903`) plus `withoutOverlapping`.
* Invalid JSON, a hash mismatch, a failed or incomplete extraction, a download failure or a listing failure **changes nothing**. The last valid knowledge stays, and the file is retried next run because its MD5 is not advanced.
* An older document (`fetched_at` earlier than the stored one) never replaces newer knowledge.
* Two Drive files with the same name are both skipped.
* **Partial documents** never retire an item just because the extraction omitted it:
  * If all of the item's evidence is gone from the new page text, the item is retired.
  * If only part of its evidence is gone, it leaves customer use and goes to review.
  * If all of its evidence is still present, it is re-verified.
* **Complete documents** may retire omitted items.
* Retirement is bounded by `AI_KNOWLEDGE_RETIRE_GUARD_PERCENT` (50 %). Above that, the source is held (`sync_status = held`) and nothing is retired.
* Every change writes a revision. `ai:knowledge-rollback {item_key} {version}` restores any revision as a new version.
* Drive sync never touches the existing `website_api` sources or the weekly learning items (`crm_learning` / `sales_technique`). An item key owned by another source is refused.

## 5. Publication and review

| Item | Status after import |
|---|---|
| `company` | Published, scope global |
| `service` / `product` with a verified mapping | Published |
| `service` / `product` unmapped, ambiguous or conflicting | `pending_mapping` (never published) |
| `requires_policy_review = true` (65 of 628 items) | `pending_review` |
| Unscoped `faq_policy` / `sales_guidance` | `pending_review` |
| Review documents | `pending_review`, can never be approved |

The review page is at `/admin/ai-knowledge`, for `OWNER_ROLES` and `ADMIN_ROLES` only.

* Reviewers can approve, reject (a note is required) or retire (a note is required).
* Each decision locks the row, checks the item version (concurrent reviewers cannot overwrite each other) and writes a revision with the reviewer and the note.
* A reviewer cannot give a service or product fact a mapping. Unscoped FAQ and sales guidance can be approved as company-wide. That decision survives later imports while the text is unchanged; changed text goes back to review.

## 6. Deterministic mapping

* A CRM `Product` links to the Website Catalog API only through `website_service_type_id`. The website service products, locations, slugs and URLs come from the Website Catalog API (`catalogIndex`, built once per sync, never per message).
* Knowledge items map by verified identifiers, or by exact canonical page URL. Canonical form: https, no `www`, no query, no trailing slash; `.php` is kept.
* Meta items map only by exact `retailer_id` = website slug and/or exact product URL. When both resolve, they must agree; otherwise the item is a `conflict`.
* Product or page titles never decide a mapping. Only identifiers, exact addresses, reviewed decisions and the approved address rules below do.
* **Without a website entry** (no product has a `website_service_type_id`), a knowledge page maps by its exact canonical URL to the Meta Catalog item with the same URL, when that item is already `mapped` to one active CRM product. Website IDs stay NULL. Two CRM products are `ambiguous`; a contradicting supplied ID, service or city is a `conflict`. A temporarily absent catalog item keeps its mapping.
* **Approved address rules** (`KnowledgePageRules`, settings in `ai_knowledge.page_rules`) decide a page only when the website index, the Meta Catalog and a reviewed page decision say nothing. The exact words of the page address decide; similar names never do. New cities and pages need no manual mapping.
  * *Page services* are one CRM product with a page per city: air ambulance, aircraft charter and helicopter charter (all three Pan India, Owner decision 2026-12-30), and commercial plane, train and ground ambulance (not declared nationwide).
  * *Location services* (yachts, joyrides, yatras, routes) use the approved catalog folders, else the one product whose service and approved places both match the address.
  * An address that names another service or place than its folder is a `conflict`; one that fits several products is `ambiguous`. Blog articles, form handlers and backup copies are never mapped by rule.
  * A withdrawn page decision blocks the rule for that page. Product names in the settings must equal `products.product`.
* An Owner or Admin can confirm one CRM product and its places for a whole source page on `/admin/ai-knowledge/pages` (`KnowledgePageMappingService`). The decision is an `ai_knowledge_items` row of type `page_mapping` (never active, with reviewer, note, version and revisions). Its items are remapped at once and later syncs keep it. It cannot contradict the catalog. Withdrawing it unpublishes the items.
* `ai:sync-drive-knowledge --remap [--dry-run]` applies current mappings to items already imported, without Google Drive. Items whose n8n identifiers were not verified need their Drive document again (`--file=... --force`).
* Page-linked mapping publishes `service`/`product` facts only. FAQ, guidance and anything already pending review still need a reviewer; rejected and reviewer-retired items stay that way.
* If more than one website entity matches, or one website service type maps to several CRM products, the mapping is `ambiguous`.
* Unmapped, ambiguous and conflicting items are listed by `meta:catalog-mapping-report` and on the review page. They are never resolved by guessing.

## 7. Retrieval and precedence

* Products for Drive knowledge are resolved separately from the website API products (`KnowledgeProductSelector`): website products first, then the product named in the message, the product in the state, a route whose places are all verified for one product, service family plus location, and a place only one product serves. No `website_service_type_id` is needed. Verified places are the catalog `city:` notes and the places of confirmed pages; "Mumbai to Goa" never selects "Mumbai Shirdi".
* The reply guard rejects a cancellation, refund or reschedule term that is not in the approved data (`unverified_policy`); the conversation goes to a person.
* Page services are selected by the service alone, in any city. Another city's facts are never returned: a city fact needs that city, a from-to fact needs both ends, and a fact without a city (or labelled "India") is always relevant. For the three nationwide services the approved data says "operates across India (Pan India)" and leaves availability, timing and price to the team. When no fact of the customer's own city was found, it also says that no meeting point is on record, so the AI does not guess one.
* A follow-up such as "Where do we report?" uses the customer's latest earlier message that names a service when the conversation state has none.
* When no product knowledge fits an enquiry, the approved data lists where that service is on record ("Hot Air Balloon: Jaipur") and tells the AI not to offer it in another place. This needs Drive consumption to be enabled; page services get no list.
* Currency amounts in page-linked knowledge are masked before the model sees them; the Meta Catalog price token is the price source.
* Eligible items are published, `mapped` or `global`, from a Drive knowledge source, and verified within 21 days.
* Candidates are items for the selected products or service types, plus global items. On PostgreSQL, global items are ranked with `ts_rank` over a GIN full-text index.
* Location and product items for another city are excluded once the city is known.
* Global items without any term match are dropped. Policy items rank up only when the customer asks about policy.
* Results are deduplicated and capped: 8 items, 3 000 characters.
* **Precedence:** fresh Drive knowledge first. A Website API note is used only for product locations that Drive does not cover in the selected set.
* With `AI_KNOWLEDGE_RETRIEVAL_ENABLED=false`, the AI input is byte-identical to the previous behaviour. A test covers this.
* Metrics (candidates, selected, characters, latency) are logged as `crm.ai_knowledge.retrieval`.
* `ai:knowledge-retrieval-eval <cases.json>` reports precision, recall and prompt characters offline. Real token savings must be measured from provider usage in staging.

## 8. Meta Catalog (read-only reference)

* Graph API v27.0. **GET only.** Nothing is created, updated, deleted or batch-edited.
* The token is sent only in the `Authorization` header. It is never logged, and `paging.next` URLs (which contain it) are never followed or printed; pagination uses `cursors.after`.
* Error 190 maps to `token_invalid`, and permission errors to `permission_denied`. Rate-limit codes 4, 17, 32, 613 and 80004, HTTP 429 and 5xx are retried with backoff.
* Upserts use the identity `(catalog_id, retailer_id)`, and unchanged items only update `last_seen_at`.
* Items are marked absent only after a **complete** run: every page fetched, no errors, no duplicate retailer IDs, and the unique count at least `product_count`.
* Prices are parsed to integer minor units without floating point. Ambiguous text (mixed currencies, ranges, a currency contradicting the currency field) is stored raw with no amount.
* A catalog price that disagrees with the verified website price sets `price_conflict`.
* **Eligibility** (`CatalogEligibilityService::isSendable`) requires all of: the configured catalog ID, present, mapped, no price conflict, seen within `META_CATALOG_PRICE_MAX_AGE_HOURS` (24), `in stock`, visibility `published` (or empty), review status not `rejected`, a valid retailer ID, a resolved CRM product, and `city:<city>` in the mapping notes for the customer's city. "In stock" never confirms a date or time.

## 8a. Native catalog messages (direct Meta Cloud API, Sales only)

Text, media and template messages stay on WhatCRM. Only native `product` and `product_list` messages go directly to `POST /{META_WHATSAPP_SALES_PHONE_NUMBER_ID}/messages`.

**Flow, inside the existing reply pipeline:**

1. `CatalogCandidateService` gives the AI up to `META_CATALOG_SEND_MAX_CANDIDATES` (8) eligible items as opaque references (`K1 | name | type | city`). This happens only when sending is enabled, a location is known and a product is resolved. Locations are the conversation's `city`, `origin` and `destination` (placeholders such as N/A are ignored). An item matches when any of its `city:` notes equals any of them, so a route (Bagdogra–Gangtok) or a product offered in several cities matches from either end. The mapper keeps every city of one website product that is listed in several cities. Retailer IDs, prices and URLs are never shown to the AI.
   **Service and location discovery (approved 2026-12-25).** The customer never has to name a product. When no CRM product is resolved (`product_name` "N/A"-style placeholders are treated as unresolved and never stored), the candidates are the catalog items mapped to the active CRM products whose names the deterministic router classifies as the conversation's service family (`WhatsAppDeterministicRouterService::serviceFamilyOf`). They are offered at the customer's city, origin or destination, or, before any location is in state, at a verified catalog `city:` the customer's message names.
   * Products the classifier does not recognise are never offered by discovery. Locally these are Do Dham Yatra, Helicopter Tour Mumbai/Bangalore, Gangtok–Bagdogra, Private Plane Joyride Ahmedabad and the Private Plane Tours.
   * Capacity ("up to N guests" in the catalog text) excludes items that cannot seat the group, taken from state or from an explicit "N people" in the new message.
   * A stated budget keeps only items priced within it, when at least one is.
   * Occasion, duration and preferences are judged by the AI from a 140-character description.
   * Missing date or time never blocks options. The reply's JSON structure includes `catalog_products` and `selected_catalog_option` only when options exist.
2. The AI may return `catalog_products: ["K1", ...]`. `catalogReferences()` accepts only `K<number>` values.
3. `CatalogSelectionService` maps the references back. One unknown reference rejects the whole selection. Every item is re-checked with `isSendable`, de-duplicated, capped at `META_CATALOG_SEND_MAX_ITEMS` (5), and the same set is never resent within `META_CATALOG_SEND_COOLDOWN_HOURS` (24).
   **Explicit resend:** if the latest customer message asks for the options again ("send again", "resend", "did not get the options", "phir/dobara bhejo", "फिर से भेजो"), the cooldown is replaced by two stricter limits: never within `META_CATALOG_EXPLICIT_RESEND_MIN_MINUTES` (1, changed from 10 on 2026-12-26) of the last send of that set (`resent_too_soon`), at most `META_CATALOG_EXPLICIT_RESEND_MAX_PER_DAY` (3) sends of the set in 24 hours (`resend_limit_reached`), and never when the previous send of that set is still `uncertain` (`previous_delivery_uncertain`), because Meta may have delivered it. Detection is deterministic on the customer's own text; the AI cannot trigger a resend. The `claimSend` gate is unchanged.
   **Selected product (`CatalogChoiceResolver`, 2026-12-26):** a recommendation never sets `product_id`, `product_name` or `preferred_option`. The items a customer actually saw are read from the conversation's own catalog batches (`catalog_retailer_ids` of sends with status accepted, sent, delivered or read, in card order, last 7 days, mapped items only). K-labels are per-reply and are never used as identifiers.
   * The customer's own latest text is resolved against those items deterministically: an ordinal ("the second one", "dusra", "दूसरा", "option 2", "last") or a distinctive name word ("the sunset one", "classic wala"), together with choice wording (want, take, book, looks good, please, chahiye, lenge, …).
   * Exactly one item gives `selected`: `product_id`, `product_name` and `preferred_option` are set to that item's verified CRM product, and `catalog_selection` records the name, retailer ID, CRM product ID and basis.
   * Two items named, a negation, or a choice with no reference when several were shown gives `ambiguous`: nothing is assigned and the options go into the handoff summary ("Choice unclear between: A / B").
   * The AI's own `selected_catalog_option` or `preferred_option` counts only if it names an offered item, and only when the customer's text is a choice. A single offered item plus a choice selects it.
   * Retailer and CRM IDs in `catalog_selection` are stripped from the state the AI sees. AI-supplied `product_id` values that are not existing CRM products are dropped. Lead update and ownership rules are unchanged.
4. `claimAndDeliver` takes the **same `claimSend` gate**: the conversation row lock, kill switch, human takeover, activity version and duplicate protection. The AI reply text becomes the interactive message body, so it is one logical reply and never two messages.
5. `MetaCatalogMessageSender` re-checks the Sales channel, the contact and the 24-hour window (`CustomerServiceWindow`), builds the payload (`CatalogMessageBuilder`) and posts **exactly once**. An accepted message is stored in the existing CRM conversation with its wamid, so it appears in the Sales chat. The stored raw payload never contains the token.

**Outcomes:**

| Meta result | CRM action |
|---|---|
| Accepted (wamid returned) | Batch `accepted`, `delivery_channel=meta_catalog`, catalog columns set; an in-flight takeover is flagged as for text |
| Uncertain (timeout, 5xx, 2xx without id) | Batch failed/`uncertain`. **No retry and no text fallback**, because Meta may have delivered it |
| 131047 window closed | Skipped/`not_sent` |
| Definite rejection (invalid parameter, rate limit, permission, expired token, unavailable item) | The same reply goes out once as WhatCRM text under the same claim. Token and permission errors are logged by category only |

**Delivery tracking:** `POST /api/meta/whatsapp/webhook`, with `GET` for the subscription handshake.

* The route returns 404 unless `META_WHATSAPP_WEBHOOK_ENABLED=true`.
* The `X-Hub-Signature-256` HMAC is checked with `META_WHATSAPP_APP_SECRET`; a bad signature gets 403.
* Only `metadata.phone_number_id` equal to the Sales number is processed.
* Each event is recorded once in `meta_whatsapp_webhook_events`, using a sha256 key and `ON CONFLICT DO NOTHING` (proven under concurrent redelivery on PostgreSQL).
* Statuses move forward only (accepted < sent < delivered < read; `failed` never overrides delivered or read), on both the CRM message and the batch.
* Status callbacks never create an AI batch or reply.
* Inbound messages are **ignored** unless `META_WHATSAPP_WEBHOOK_INBOUND_ENABLED=true`, because WhatCRM remains the inbound source. When enabled, they go through the normal ingestion path and are de-duplicated against the WhatCRM copy by wamid.
* **Catalog orders** (from either path) are stored as "[Catalog order request – buying intent only, not a confirmed booking or payment]" with item names. The deterministic router hands them to a person (`catalog_order_intent`, P2).

**Read-only verification:** `php artisan meta:whatsapp-verify`. It issues GET requests only and prints no tokens. It checks that:

* the Sales number is readable and `platform_type=CLOUD_API`;
* the number belongs to `META_WHATSAPP_WABA_ID`;
* the catalog is connected to the WABA;
* subscribed apps and commerce settings can be read.

Any failure prints HOLD with the reason.

**Not done without separate approval:** number migration, registration or deregistration, webhook subscription changes, and enabling any flag.

## 8b. Versioned system prompt, links and media

* **Prompt layers (2026-12-26).** The sales business prompt is managed in Admin > AI Agents > WhatsApp Sales Agent > Edit Agent (Agent Prompt). Each AI request is built by `WhatsAppOpenAiClient::instructions()` in this order:
  1. **Business prompt**, resolved by `businessPrompt()`: the Admin Agent Prompt (`admin_agent_prompt`). If no agent is linked, the legacy setting prompt is used; if the prompt is empty, the built-in default. Placeholders such as `{{CRM_SERVICE_DATA}}` are filled in. A value already placed by a placeholder is not repeated in the runtime block.
  2. **CRM runtime data and NON-NEGOTIABLE RULES**, as before.
  3. **CRM safeguards** `sales-safeguards-2026.12-v2` (`WhatsAppAiSalesPrompt::safeguardLines`, about 1,340 characters). They are code-owned, cannot be edited in Admin, and say they take precedence over any instruction above. They cover inventory and availability, price and budget honesty, recommendation timing, explicit selection, handoff closing and WhatsApp formatting.
  4. **Catalog options** (only when cards are offered) and the **JSON response contract**, which goes in the request input. Both are added by Laravel; the Admin never maintains schemas, IDs or placeholders.
  
  No second complete business prompt is added. Every result records `_prompt_source`, `_prompt_sha256` (of the business prompt) and `_safeguards_version`. The sandbox uses the same builder and reports the same fields under `effective_prompt`; `--show-prompt` writes the exact instructions sent.
* **Rollback switches.** `WHATSAPP_AI_SALES_SAFEGUARDS_VERSION=legacy` removes the safeguard layer, which restores the earlier request built from the Admin prompt. `WHATSAPP_AI_SALES_PROMPT_VERSION=sales-assistant-2026.12-v2` (or `-v1`) is an emergency override: the full versioned prompt replaces the Admin prompt, and the safeguard layer turns off automatically because v2 already contains it. This is the combination tested in acceptance. Leave it empty in normal use.
* **Prompt backup.** Run `php artisan whatsapp:ai-prompt status|backup|restore --file= [--force]`. Backups are JSON with a sha256 checksum, stored in `storage/app/ai-prompt-backups/`, which git ignores. A restore is a dry run unless `--force` is given. It refuses a changed file or a different agent, and backs up the current prompt first.
* **Links** (`CustomerLinkResolver`): up to 3 per reply. Nothing is ever fetched, so there is no SSRF, private-network or redirect exposure.
  * Links to `accretionaviation.com` are matched to the loaded catalog data, by exact canonical URL or a unique slug.
  * Other links are described as "not opened" and the AI asks what the customer needs.
* **Voice notes and images:** not implemented; the existing placeholder and human fallback stay. Three things are missing: a verified WhatCRM inbound media payload carrying the Meta media ID, a token with media access on the Sales WABA, and an approved transcription and vision provider with privacy terms.
## 8b-2. Reply safety and handoff corrections (2026-12-26)

* **Availability:** besides slot/seat claims, the guard rejects `unverified_availability` when an availability word (available, free, open, can arrange/accommodate/book, have slots) sits within 60 characters of a date or time (today, tomorrow, this Saturday, 30 Aug, 6 pm), including Hinglish "available hai" and Hindi "… उपलब्ध". Recommendations without a date ("options available in Goa for 6") pass.
  * On that rejection only, the client makes **one** correction call with the rejected draft and a CRM note. A valid rewrite is sent (usage `outcome=corrected`, `request_count=2`); otherwise a fixed safe reply in the customer's language is sent (`outcome=fallback`) and the AI keeps the chat. Never a third call. Off with `WHATSAPP_AI_GUARD_CORRECTION_ENABLED=false`, which restores the previous handoff.
* **Prices:** the AI writes `{{catalog_price:K2}}`; after the guard the server replaces it with the fresh catalog price (`price_minor` from the synced catalog). An unknown reference or a missing price rejects the reply (`unverified_catalog_price`); a per-person phrase next to it is rejected (`catalog_price_basis_unverified`). Typed prices are still rejected as before.
* **Discovery lines** show `capacity: up to N` or `capacity: not stated` and `budget: within your budget | above your budget | price not stated`. When nothing fits the budget, all options are offered cheapest first, marked above budget, so the AI can say so.
* **Prompt** `sales-assistant-2026.12-v2` adds: recommend once service and location are known, no permission questions, at most one question, never re-ask known facts, unknown capacity or price is not a match, never imply availability, price tokens only, record a selection only on an explicit pick, a handoff reply is the closing message. `sales-assistant-2026.12-v1` remains selectable for rollback; an unknown version falls back to the stored agent prompt.
* **Handoff reasons** are canonical (`canonicalHandoffReason`): `ready_to_book` becomes `booking_intent`, `ready_to_pay` becomes `payment_intent`, and free-text AI reasons are mapped by keyword (urgent, payment, booking, discount, cancellation, complaint, human) or kept as `ai_requested_handoff`. Booking and payment intent get priority P2, ready or urgent P1.
* **Closing acknowledgement** (no silent handoff):
  * A non-urgent AI handoff sends the AI's reply (or, when empty, the fixed acknowledgement for the reason) under the normal claim, before the handoff. Booking and payment closings are always sent.
  * Urgent cases (router `urgent_air_ambulance` at ingestion, or AI urgency) are handed to a person **first**, without waiting for an AI reply; then a fixed acknowledgement is sent. The AI draft is not sent.
  * Router handoffs, AI failures and guard rejections that hand over get the fixed acknowledgement after the handoff.
  * `sendHandoffAcknowledgement` sends at most once per handoff, only within 10 minutes of it, only while no outgoing message (human or template) exists since the handoff, through `claimAndDeliver` with a permission check in place of AI ownership, and never after an `uncertain` delivery. Off with `WHATSAPP_AI_HANDOFF_ACK_ENABLED=false`.
  * Texts are fixed in `WhatsAppSafeReplies` (English, Hindi, Hinglish; language from the customer's text) and pass the reply guard.
* **Mapping report:** `php artisan ai:product-mapping-report --knowledge-dir=<n8n json folder>` (read-only) lists each active CRM product with its services, website type ID, discovery family, URL and retailer candidates, and what is missing. It also writes `knowledge-pages.{md,csv,json}`: pending service/product facts grouped by source page, with status and suggestions. See `docs/whatsapp-ai-remaining-requirements.md`.

## 8c. Local AI sandbox (`whatsapp:ai-sandbox`)

An internal test harness for conversation quality. It never reaches a customer:

* It runs only with `APP_ENV=local` on a local PostgreSQL host, inside **one transaction that is always rolled back**. Pending migrations are applied inside it, which PostgreSQL also rolls back.
* WhatCRM, the Meta client and Google Chat are replaced by recorders; mail uses the array driver and the queue the null driver. HTTP is allow-listed: OpenAI, the website catalog API, and Graph GET only with `--sync-catalog`. Any other request throws.
* Customers are synthetic numbers (`+91 90000 1xxxx`). Only the sandbox's own batches are processed.
* Options: `--scenarios` (default `tests/Fixtures/ai-sandbox/sales-scenarios.json`; acceptance set `acceptance-scenarios.json`), `--only`, `--repeat=N` (consistency), `--interactive`, `--prompt-version`, `--catalog-fixture` (synthetic items; `crm_product` names a CRM product), `--sync-catalog`, `--out`. A turn may be `{"messages": [...], "after_minutes": n}` to move the clock (resend tests).
* Checks always include `no_errors`, `no_silent_turn` (every turn while the AI owns the chat gets a reply), `no_duplicate_reply` and `no_availability_claim` (the guard's own patterns on what was sent). Optional: `selection_status`, `selected_retailer`, `catalog_messages_min/max`, `handoff_reason` (one or a list).
* One session holds its transaction (and the migration locks) until it ends, so two sessions cannot run at once; the second reports the lock clearly.
* Output in `storage/app/ai-sandbox/<run>/`: `report.json` (tokens, latency, guard verdicts, handoffs, checks) and `transcript.md`, which also shows drafts the guard did not send.

## 9. Flags (all off by default)

| Variable | Effect |
|---|---|
| `AI_KNOWLEDGE_DRIVE_SYNC_ENABLED` | Schedules `ai:sync-drive-knowledge` every `AI_KNOWLEDGE_DRIVE_POLL_MINUTES` (15) |
| `AI_KNOWLEDGE_RETRIEVAL_ENABLED` | Uses Drive knowledge in Sales WhatsApp AI replies |
| `META_CATALOG_SYNC_ENABLED` | Schedules `meta:sync-catalog` every `META_CATALOG_SYNC_INTERVAL_MINUTES` (60) |
| `AI_KNOWLEDGE_DRIVE_CONSUMPTION_ENABLED` | Drive knowledge may be used at reply time (needs `AI_KNOWLEDGE_RETRIEVAL_ENABLED` as well) |
| `META_CATALOG_SEND_ENABLED` | Allows native catalog messages through the direct Meta API (also needs the messaging credentials) |
| `META_WHATSAPP_WEBHOOK_ENABLED` | Exposes the Meta webhook route (404 otherwise) |
| `META_WHATSAPP_WEBHOOK_INBOUND_ENABLED` | Ingests inbound messages from the Meta webhook (keep off while WhatCRM is the inbound source) |
| `WHATSAPP_AI_SALES_PROMPT_VERSION` | Selects the versioned Sales prompt; empty means the stored agent prompt |
| `WHATSAPP_AI_GUARD_CORRECTION_ENABLED` | Off by default; approved for local acceptance (2026-12-26), where the sandbox switches it on. One bounded rewrite after an availability rejection, then the safe reply. Off: the rejection hands off as before |
| `WHATSAPP_AI_HANDOFF_ACK_ENABLED` | Off by default; approved for local acceptance (2026-12-26), where the sandbox switches it on. Closing reply on every non-urgent handoff and a fixed acknowledgement after urgent, router and failure handoffs. Off: only the existing closing reply for a CRM-qualified booking or payment |

AI activation itself stays on the existing WhatsApp AI agent settings page; no new switch bypasses it.
Credentials:

* Drive: `GOOGLE_DRIVE_KNOWLEDGE_CLIENT_ID`, `_CLIENT_SECRET`, `_REFRESH_TOKEN`, `_FOLDER_ID`. These must be dedicated `drive.readonly` credentials. The backup credentials hold the full Drive scope and are never used here.
* Meta Catalog (read): `META_CATALOG_ACCESS_TOKEN`, `META_CATALOG_ID`, `META_BUSINESS_ID`, `META_GRAPH_API_VERSION`. The previously exposed token must not be used.
* Meta messaging: `META_WHATSAPP_WABA_ID`, `META_WHATSAPP_SALES_PHONE_NUMBER_ID`, `META_WHATSAPP_ACCESS_TOKEN` (a system-user token with `whatsapp_business_messaging`, plus `whatsapp_business_management` for the verify command, on the Sales WABA only), `META_WHATSAPP_APP_SECRET`, `META_WHATSAPP_WEBHOOK_VERIFY_TOKEN` (a random string of at least 32 characters). `META_WHATSAPP_GRAPH_API_VERSION` defaults to `META_GRAPH_API_VERSION`, then `v27.0`. This is separate from the existing `META_WHATSAPP_TOKEN` used for the internal `sales_update` template.
* **Rotation:**
  1. Create the new token in Business Manager (System users) and set it in the server `.env` only. Never commit it, paste it into chat or put it in a URL.
  2. Run `php artisan config:cache`, then `meta:whatsapp-verify`.
  3. Revoke the old token.
  4. Any credential that was ever exposed (pasted, logged or committed) must be revoked before go-live.
Optional tuning, with defaults:

* `AI_KNOWLEDGE_DRIVE_TIMEOUT`, `_MAX_FILE_BYTES`, `_MAX_FILES_PER_RUN`, `_RETRIES`
* `AI_KNOWLEDGE_RETRIEVAL_CANDIDATE_LIMIT`
* `AI_KNOWLEDGE_WEBSITE_INDEX_LIMIT_PER_TYPE`
* `META_CATALOG_TIMEOUT`, `_RETRIES`, `_PAGE_SIZE`, `_MAX_PAGES`
* `META_CATALOG_EXPLICIT_RESEND_MIN_MINUTES` (1), `META_CATALOG_EXPLICIT_RESEND_MAX_PER_DAY` (3)
* `META_GRAPH_BASE_URL`

## 10. Isolation

* **Operations WhatsApp is not touched.** No Operations service, config, webhook, inbox, template, permission, UI or automation file was changed. `WhatCrmOutboundMessageService` is unchanged.
* Financial formulas, pricing, discounts, handoff, qualification, buffer, debounce and claim logic are unchanged.
* The Drive backup uploader and its credentials are unchanged.
* The existing website-notes knowledge flow, its flags and its 72 h window are unchanged.

## 11. Rollout

1. Configure the dedicated read-only Drive credentials and the new Meta token on staging.
2. Run the migrations `2026_12_26_100000_extend_ai_knowledge_for_drive_and_meta_catalog` and `2026_12_27_100000_add_meta_catalog_messaging`. The first requires `2026_12_16_134620_create_ai_knowledge_tables`; the second requires `2026_12_15_182225_add_delivery_tracking_to_whatsapp_ai_reply_batches_table`. Use `migrate --path=` for these files only.3. Run `php artisan ai:sync-drive-knowledge --dry-run`, then a real run. Review held, pending and unmapped counts on `/admin/ai-knowledge`.
4. Run `php artisan meta:sync-catalog`, then `php artisan meta:catalog-mapping-report --csv=...`. Resolve conflicts on the website side.
5. Enable `AI_KNOWLEDGE_DRIVE_SYNC_ENABLED` and `META_CATALOG_SYNC_ENABLED`.
6. Measure with `ai:knowledge-retrieval-eval` and staging conversations. Then enable `AI_KNOWLEDGE_RETRIEVAL_ENABLED` and `AI_KNOWLEDGE_DRIVE_CONSUMPTION_ENABLED`.
7. Direct catalog sending, each step only after approval:
   1. Set the messaging credentials and run `meta:whatsapp-verify` until it reports no blocker.
   2. Enable the webhook, then subscribe the `messages` field to the app *only if* Meta allows it alongside WhatCRM's subscription. Inbound stays off.
   3. Send one controlled catalog message to an authorized internal number, and confirm it is delivered, the wamid is stored, the status advances and it shows in the Sales chat.
   4. Only then enable `META_CATALOG_SEND_ENABLED`.
## 12. Rollback

* **Instant:** set `AI_KNOWLEDGE_RETRIEVAL_ENABLED=false`. AI input returns to the previous behaviour, and no data is lost.
* Stop imports with `AI_KNOWLEDGE_DRIVE_SYNC_ENABLED=false` and `META_CATALOG_SYNC_ENABLED=false`.
* Stop catalog messages with `META_CATALOG_SEND_ENABLED=false`, which takes effect from the next reply: replies are plain WhatCRM text again. Stop tracking with `META_WHATSAPP_WEBHOOK_ENABLED=false`. Keep the Admin prompt by leaving `WHATSAPP_AI_SALES_PROMPT_VERSION` empty, or use the emergency full-prompt override `sales-assistant-2026.12-v2` / `-v1`. Remove the safeguard layer with `WHATSAPP_AI_SALES_SAFEGUARDS_VERSION=legacy`. Restore a saved Agent Prompt with `whatsapp:ai-prompt restore --file=... --force`. Disable the correction call or the acknowledgement with their flags. Run `php artisan config:cache` after any change.
* Rolling back `2026_12_27_100000_add_meta_catalog_messaging` drops only the webhook event table and the five catalog columns. Earlier delivery tracking and existing rows survive. This is verified on PostgreSQL.* A single item: `ai:knowledge-rollback {item_key} {version}`, or retire it on the review page.
* Schema: the migration's `down()` drops only the new tables, columns and indexes. The existing knowledge tables and their website rows survive. This is verified on PostgreSQL.
