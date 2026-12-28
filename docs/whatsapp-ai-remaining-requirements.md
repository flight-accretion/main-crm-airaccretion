# Sales WhatsApp AI: remaining requirements

Status at 2026-12-26: local only. Nothing in this document has been sent to WhatsApp, Meta or n8n. Operations WhatsApp and the live n8n workflow are unchanged.

Each item lists what exists today, what is still needed, and who must provide it.

| Item | State | Blocked on |
|---|---|---|
| Opt-out | Proposal complete (`docs/whatsapp-sales-opt-out-proposal.md`) | Your decisions D1–D5 |
| Voice notes | Not supported (placeholder); providers, costs and retention in `docs/whatsapp-ai-media-requirements.md` | Real redacted webhook samples, provider and retention approval |
| Images | Not supported (placeholder) | Real webhook samples, vision approval |
| Links | Implemented (own site, no fetching) | Nothing; optional wider support needs approval |
| n8n verification ledger | Proposal only | Workflow owner approval and a test copy |
| Product mappings | Report ready, nothing mapped | Your confirmation per product, catalog sync |
| Meta catalog | Read-only sync built, never run | Rotated token |

## 1. Opt-out (STOP / unsubscribe)

**Today.** Nothing is implemented. The full design is in `docs/whatsapp-sales-opt-out-proposal.md`: scopes (`ai`, `catalog`, `promotional`, `all`), deterministic detection of STOP, unsubscribe and their Hindi forms, a new opt-out table with an audit trail, and checks at every Sales send point.

**Needed from you.** Decisions D1–D5 in that proposal:
- whether transactional messages are blocked
- the confirmation wording
- the assignment message
- review requests
- who may revoke an opt-out

**Credentials or samples.** None.

**Plan once decided.**
1. Write one additive migration.
2. Add a detector before the deterministic router.
3. Add an enforcement check in `WhatCrmOutboundMessageService` for the Sales channel only, so Operations is untouched.
4. Add an admin revoke action that requires a note.
5. Add tests for each scope.

About two days of work. A migration on the shared or production DB needs separate approval.

## 2. Voice notes

**Today.** An inbound voice note is stored as a placeholder. The AI is told it cannot hear it and asks the customer to type.

**Needed from you.**
1. Two or three real inbound WhatCRM webhook payloads for voice notes, with personal data replaced. The local DB has no inbound messages, so the media field names, the download URL format and its expiry cannot be seen locally.
2. Approval of a transcription provider and its cost. For example, OpenAI audio transcription on the existing key, which still requires your approval because customer audio leaves the CRM.
3. A retention rule for the audio and the transcript.

**Plan.**
1. A queued job downloads the media through WhatCRM using the existing Sales credentials.
2. Size and duration are capped.
3. The audio is transcribed with a timeout.
4. The transcript is stored on the message as untrusted customer text, and then the normal reply flow runs.
5. On any failure the CRM keeps today's "please type" reply, so nothing goes silent.
6. A flag keeps this off by default.

## 3. Images

**Today.** Images are placeholders. The AI says it cannot view images.

**Needed from you.**
- Real inbound image payloads (same as voice notes).
- Approval for a vision model to see customer images, with its cost and a retention rule.
- A decision on what an image may be used for. Recommended: describe it only (for example "a screenshot of the Goa yacht page"). Never read prices, payment proofs or IDs from an image; those go to a person.

**Plan.**
1. Same download path as voice notes.
2. The image is described by a vision call, and the description is passed as untrusted text.
3. Payment screenshots and ID documents are detected and handed over to a person without AI interpretation.
4. Off by default.

## 4. Links customers send

**Today: implemented.** `App\Services\WhatsApp\CustomerLinkResolver` is used in `WhatsAppOpenAiClient`.
- A link to accretionaviation.com is matched to a product by canonical URL, then slug, using catalog data already loaded.
- Any other link is reported to the AI as "not opened".
- The CRM never fetches a customer link, so there is no SSRF or redirect risk.

**Needed only if you want more.** Opening third-party links (for example a competitor's price page) would need your approval, plus an allow-list and a fetch sandbox. This is not recommended.

## 5. n8n per-page verification ledger

**Today.** Freshness comes from `wa-knowledge-*` files and the overwritten `wa-run-latest-*` reports. The design for a durable `wa-verify-<hash>.json` per verified page is in `docs/n8n-knowledge-verification-ledger-proposal.md`. The CRM side already reads only and never writes to Drive.

**Needed.**
- The workflow owner's approval.
- A test run on a **copy** of the workflow.
- The existing collector Drive credential, which is used inside n8n only.

The CRM needs dedicated read-only Drive credentials (`GOOGLE_DRIVE_KNOWLEDGE_*`); the backup credentials must not be used.

**Plan.** Add one node after each verified page, then confirm on the copy and switch over. The CRM parser for `wa-verify` files is a small addition, made once a sample file exists.

## 6. Product mappings (discovery coverage)

**Today.** `php artisan ai:product-mapping-report --knowledge-dir=<n8n json folder>` writes `report.json`, `report.md` and `report.csv`. Each row has the CRM product ID, CRM service names and IDs, website service type ID, discovery and proposed family, URL candidates with scores, and Meta retailer candidates. It is read-only and only suggests.

Local result:
- **34 active CRM products.**
- **28 need mapping**: none has a `website_service_type_id`, and the Meta catalog has never been synced locally.
- **6 are flagged `confirm_sellable`, not excluded**: Call Not Connected, Empty, Incoming Lead and No Requirement read like lead statuses; Hotel and Cab service may be add-ons. Nothing is excluded until you decide.
- Every product the router does not classify has a **proposed family** or a decision question in the report (`proposed_family`, `proposal_note`). Nothing is applied.
- **22 have a URL candidate.** None is applied.

Products named in the brief:

| Product | Discovery family | Best URL candidate (to confirm) |
|---|---|---|
| Do Dham Yatra by Helicopter | not recognised | `/chardham-yatra-by-helicopter-package/char-dham-yatra-by-helicopter.php` (ambiguous) |
| Helicopter Tour Mumbai | not recognised | `/helicopter-joy-ride-in-mumbai.php` |
| Helicopter Tour Bangalore | not recognised | `/bangalore-helicopter-joyride.php` |
| Gangtok to Bagdogra / Bagdogra to Gangtok | not recognised | `/helicopter-ride-in-gangtok/bagdogra-to-gangtok-helicopter.php` |
| Private Plane Joyride Ahmedabad | not recognised | `/sightseeing-plane-ahmedabad.php` |
| Private Plane Tour Hyderabad / Surat | not recognised | `/private-plane-joy-ride-in-hyderabad.php`, `/sightseeing-plane-ride-surat.php` |

"Not recognised" means the AI can offer the product only when the customer names it, not from a service and location. Fixing this needs:
1. Your confirmation of each product's service family (for example: is "Helicopter Tour Mumbai" a joyride?). Business rule, not guessed.
2. Its `website_service_type_id` from the website admin.
3. A Meta catalog sync after token rotation, so retailer IDs can be matched and you can confirm them.

## 7. Meta catalog

The read-only sync (`meta:sync-catalog`, GET only) is built and has never been run. The previously exposed token must be rotated and the new one placed in `.env` by you. After that:
1. run one sync on the local DB
2. re-run the mapping report
3. confirm the mappings
4. run an approved test send to your own number only

