# Proposal: Sales WhatsApp opt-out

Status: **proposal for approval. Nothing is implemented.** Operations WhatsApp is out of scope and stays unchanged.

Today the CRM has no opt-out at all. In the sandbox, "Please stop messaging me" is treated as an ordinary conversation (see the sandbox report).

## 1. Scopes

Opt-outs are stored per customer phone number, so they also cover a new conversation or lead from the same number.

| Scope | Blocks | Still allowed |
|---|---|---|
| `ai` | AI replies, AI follow-ups and AI catalog cards. The conversation goes to a person | Human Sales replies, transactional messages |
| `catalog` | Native catalog cards (AI or manual) | AI text replies, everything else |
| `promotional` | MSG91 campaigns and any marketing template | Conversation replies, transactional messages |
| `all` | Everything in the three rows above, and staff-initiated templates | Only a human reply to a message the customer sends next, inside the 24-hour window |

**Transactional messages** are booking confirmations, vouchers, ride reminders, payment and refund updates. They are **not** blocked by any scope until you decide otherwise (decision D1).

## 2. Detection rules (deterministic; no AI guessing)

An explicit request is a customer message whose whole normalized text matches one of the phrases below. Matching ignores case, punctuation and emoji.

* **Stop everything (`all`):** `stop`, `stop all`, `unsubscribe`, `opt out`, `remove me`, `do not message me`, `don't message me`, `stop messaging`, `stop sending messages`, `band karo`, `message mat karo`, `msg mat bhejo`, `मैसेज मत भेजो`, `बंद करो`
* **Promotional only:** `stop offers`, `no promotions`, `stop promotions`, `no marketing`, `offers mat bhejo`
* **AI only:** `talk to a human`, `no bot`, `stop bot`, `real person`, `agent please`. This hands the conversation to a person and stores the `ai` scope.
* **Catalog only:** `stop sending catalog`, `no catalog`, `don't send options`

**Partial or ambiguous matches** do not store anything. Examples: "stop, I'll call you later", or "not interested" on its own. The deterministic router hands these to a person with reason `possible_opt_out`, so a human decides. This avoids treating "Stop at Shirdi on the way" as an opt-out.

**Resubscribe:**
* The customer sends exactly `start` or `subscribe`, or
* a Sales Manager or Admin clears it with a note.

Both are recorded with who and when.

**Confirmation:** one fixed, non-AI reply, sent only if the 24-hour window is open:

> "You're unsubscribed from Accretion Aviation WhatsApp updates. Reply START anytime to resume."

The wording needs your approval (decision D2). No confirmation is sent for the `ai` and `catalog` scopes.

## 3. Data

New table `whatsapp_contact_opt_outs` (additive and reversible migration):
* `id` (uuid)
* `normalized_phone` (indexed)
* `whatsapp_contact_id` (nullable)
* `scope`
* `source` (`customer_message`, `staff`)
* `message_id` (the triggering message)
* `requested_at`
* `revoked_at`, `revoked_by`, `note`

There is one active row per (phone, scope). History is kept, never deleted.

A model `WhatsAppContactOptOut` and a service `App\Services\WhatsApp\WhatsAppOptOutService` expose:
* `scopesFor(phone)`
* `blocks(phone, purpose)`, where purpose is one of `ai`, `catalog`, `promotional`, `staff_template`, `transactional`
* `record(...)`
* `revoke(...)`

## 4. Enforcement points

Each check runs both when a message is scheduled and again immediately before it is sent.

| Path | File | Check |
|---|---|---|
| Detect and record | `app/Services/WhatsAppDeterministicRouterService.php`, `app/Services/WhatCrmMessageIngestionService.php` | Explicit phrase → record scope + hand off (`customer_opt_out`, or `possible_opt_out` when ambiguous) |
| AI scheduling | `app/Services/WhatsAppAiEligibilityService.php` (`canAiOwn`) | `ai` / `all` → not eligible; no batch is created |
| AI send gate | `app/Services/WhatsAppAiReplyService.php` (`claimSend`) | Re-check under the conversation lock; blocked if opted out after scheduling |
| AI follow-ups | `app/Services/WhatsApp/WhatsAppAiInactivityService.php` | Skip scheduling and re-check before send |
| Catalog cards | `app/Services/WhatsApp/MetaCloud/CatalogSelectionService.php`, `MetaCatalogMessageSender.php` | `catalog` / `ai` / `all` → no cards; the text reply still goes out |
| MSG91 campaigns | `app/Http/Controllers/Msg91CampaignController.php` (recipient build), `app/Jobs/DispatchMsg91CampaignRecipient.php` (before send) | `promotional` / `all` → recipient skipped with status `opted_out` |
| Staff templates (Sales inbox) | `app/Http/Controllers/WhatsAppInboxController.php` (`send`) | `all` → template blocked with a clear message. Free text inside the window stays allowed |
| Assignment intro message | `app/Services/WhatCrmAssignmentCustomerMessageService.php` | `all` → skipped (decision D3) |
| Review requests | `app/Services/Review/ReviewWhatsAppService.php` | Treated as `promotional` (decision D4) |
| Inbox UI | `resources/views/admin/pages/whatsapp/inbox.blade.php` | Opt-out badge and scopes on the conversation, plus a revoke action for Sales Manager and Admin |

**Not touched:**
* Operations WhatsApp: `OperationsWhatCrm*`, `config/operations_whatcrm.php`, `admin/operations-whatsapp`, and the operations templates in `WhatsAppTemplateService`
* Financial code
* Lead assignment rules

## 5. Tests

* Phrase matching: positive, negative and ambiguous cases in English, Hindi and Hinglish.
* Each scope against each enforcement point.
* An opt-out arriving while a batch waits at the send gate (PostgreSQL, multi-process, same pattern as `MetaCatalogDeliveryPostgresTest`).
* A campaign skips opted-out recipients.
* Resubscribe flow, with an audit row.
* Operations conversations are unaffected.

## 6. Decisions needed

* **D1:** Do any scopes block transactional messages (vouchers, reminders, payment updates)? Recommended: no, because these are part of a booking the customer made.
* **D2:** Approve the confirmation wording. Should a confirmation be sent at all?
* **D3:** Should the "your sales agent is…" assignment message be blocked by `all`? Recommended: yes.
* **D4:** Are review/feedback requests promotional? Recommended: yes.
* **D5:** Who may revoke an opt-out without a customer START? Recommended: Sales Manager, Admin, Owner, with a mandatory note.
