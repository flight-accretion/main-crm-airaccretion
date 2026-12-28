# Sales WhatsApp AI: local acceptance, 2026-12-26

Local only. Every sandbox run was rolled back, used synthetic numbers (`+91 90000 1xxxx`) and the synthetic catalog fixture, and sent nothing to WhatCRM, Meta or a customer. Nothing has been committed, pushed or deployed.

## 1. Flags

| Flag | Production default | Local acceptance |
|---|---|---|
| `WHATSAPP_AI_GUARD_CORRECTION_ENABLED` | `false` (config, `.env.example`) | On: the sandbox sets it, and so do the tests that cover it |
| `WHATSAPP_AI_HANDOFF_ACK_ENABLED` | `false` | On, as above |

With both off, behaviour is exactly as before this round:
- A reply rejected for an availability claim hands off.
- No acknowledgement is sent after urgent, router or failure handoffs.
- The closing reply is sent only for a CRM-qualified booking or payment (`ready_to_book` / `ready_to_pay`).

Your local `.env` defines both variables, so `php artisan serve` uses whatever values you set there. The WhatsApp test base pins them to the production default so test results never depend on a developer `.env`.

Not behind a flag, because they are fixes:
- canonical handoff reasons (`ready_to_book` becomes `booking_intent`)
- the catalog choice resolver
- price tokens
- the resend gap and uncertainty block
- the budget and selection fixes in section 4

## 2. Wording for review

Source: `app/Services/WhatsApp/WhatsAppSafeReplies.php`.
- **Language** is taken from the customer's latest message: Devanagari script means Hindi, common Hinglish words mean Hinglish, otherwise English.
- **Category** comes from the handoff reason: urgent, ambulance or medical → urgent; discount → discount; cancel, refund or complaint → cancellation; booking, payment or catalog order → booking; human or agent → human; anything else → general.

### Handoff acknowledgements

**Urgent** (sent *after* the person has been assigned)
- EN: We have alerted our air ambulance team and a specialist will contact you as quickly as possible. In a medical emergency, please also contact local emergency services.
- HI: हमने अपनी एयर एम्बुलेंस टीम को सूचित कर दिया है, हमारे विशेषज्ञ जल्द से जल्द आपसे संपर्क करेंगे। मेडिकल इमरजेंसी में कृपया स्थानीय आपातकालीन सेवाओं से भी संपर्क करें।
- Hinglish: Humne apni air ambulance team ko alert kar diya hai, hamare specialist jald se jald aapse contact karenge. Medical emergency mein please local emergency services se bhi contact karein.

**Booking / payment** (used only when the AI's own closing reply is empty)
- EN: Thank you! I am connecting you with our booking team. They will confirm availability, the final price and payment details with you here shortly.
- HI: धन्यवाद! मैं आपको हमारी बुकिंग टीम से जोड़ रहा हूँ। वे उपलब्धता, अंतिम कीमत और भुगतान की जानकारी जल्द ही यहीं आपसे कन्फर्म करेंगे।
- Hinglish: Thank you! Main aapko hamari booking team se connect kar raha hoon. Woh availability, final price aur payment details jaldi hi yahin aapse confirm karenge.

**Human request**
- EN: Sure, I am connecting you with a member of our team. They will reply to you here shortly.
- HI: ज़रूर, मैं आपको हमारी टीम के एक सदस्य से जोड़ रहा हूँ। वे जल्द ही यहीं आपको जवाब देंगे।
- Hinglish: Zaroor, main aapko hamari team ke ek member se connect kar raha hoon. Woh jaldi hi yahin aapko reply karenge.

**Discount**
- EN: Thank you for asking. Offers and discounts are decided by our sales team, so I am connecting you with them. They will reply here shortly.
- HI: पूछने के लिए धन्यवाद। ऑफ़र और डिस्काउंट हमारी सेल्स टीम तय करती है, इसलिए मैं आपको उनसे जोड़ रहा हूँ। वे जल्द ही यहीं जवाब देंगे।
- Hinglish: Poochne ke liye thank you. Offers aur discounts hamari sales team decide karti hai, isliye main aapko unse connect kar raha hoon. Woh jaldi hi yahin reply karenge.

**Cancellation / refund / complaint**
- EN: I have passed your request to our team. They will contact you here shortly.
- HI: मैंने आपका अनुरोध हमारी टीम तक पहुँचा दिया है। वे जल्द ही यहीं आपसे संपर्क करेंगे।
- Hinglish: Maine aapki request hamari team tak pahuncha di hai. Woh jaldi hi yahin aapse contact karenge.

**General** (AI failure, rejected reply, other reasons)
- EN: Thank you. A member of our team will continue this conversation with you here shortly.
- HI: धन्यवाद। हमारी टीम के एक सदस्य जल्द ही यहीं आपसे बातचीत जारी रखेंगे।
- Hinglish: Thank you. Hamari team ka ek member jaldi hi yahin aapse baat aage badhayega.

### Availability safe replies

Sent only when the one permitted rewrite also implies availability.

**Without options**
- EN: Thank you! Availability for your preferred date and time is confirmed by our team at the time of booking, so I cannot confirm a slot here. I am happy to help you choose a suitable option meanwhile.
- HI: धन्यवाद! आपकी पसंद की तारीख और समय की उपलब्धता बुकिंग के समय हमारी टीम कन्फर्म करती है, इसलिए मैं यहाँ स्लॉट कन्फर्म नहीं कर सकता। तब तक मैं आपके लिए सही विकल्प चुनने में मदद कर सकता हूँ।
- Hinglish: Thank you! Aapki date aur time ki availability booking ke time hamari team confirm karti hai, isliye main yahan slot confirm nahi kar sakta. Tab tak main aapke liye sahi option chunne mein help kar sakta hoon.

**With catalog cards**
- EN: Here are suitable options for you. Availability for your date and time is confirmed by our team at the time of booking.
- HI: आपके लिए उपयुक्त विकल्प ये हैं। आपकी तारीख और समय की उपलब्धता बुकिंग के समय हमारी टीम कन्फर्म करती है।
- Hinglish: Aapke liye suitable options ye hain. Aapki date aur time ki availability booking ke time hamari team confirm karti hai.

Points to decide:
- The Hindi texts use masculine forms (जोड़ रहा हूँ, कर सकता); the AI sometimes writes feminine forms. Choose one.
- Should the urgent text keep the "local emergency services" sentence?

## 3. Acceptance runs (real OpenAI, `gpt-4o-mini-2024-07-18`)

There are 19 scenarios in `tests/Fixtures/ai-sandbox/acceptance-scenarios.json`. Last time I said 18; the correct count is 19. Reports and transcripts are in `storage/app/ai-sandbox/<run>/report.json` and `transcript.md`.

| Run | Prompt | Runs | Checks passed | Provider calls | Avg tokens/reply | Latency p50 / p95 | Errors |
|---|---|---|---|---|---|---|---|
| `acceptance-v2` | v2 | 19 × 3 | 350 / 366 | 72 | 4,060 (in 272,299 / out 20,025) | 6.8 s / 9.5 s | 2 provider timeouts |
| `acceptance-v1` | v1 | 19 × 1 | 119 / 122 | 25 | 3,935 (in 91,958 / out 6,413) | 6.2 s / 7.5 s | 0 |
| `acceptance-v2-recheck` | v2 | 3 × 3, after fixes 1–2 | 51 / 54 | | | | 0 |
| `acceptance-v2-budget2` | v2 | 2 × 3, after fixes 3–4 | 43 / 45 | | | | 0 |

Router handoffs (urgent English, human request) cost 0 tokens and 0 ms of AI time. At the published gpt-4o-mini list price ($0.15 / $0.60 per million input/output tokens, to be confirmed on the live price page), an average reply costs about $0.0007, roughly ₹0.06.

**Always-on checks:** over every run there were **0 silent turns**, **0 duplicate replies** and **0 sent texts claiming availability**. One reply was corrected by the availability rewrite (v2, Hindi availability, run 3).

**Handoff reasons observed (v2, 3 runs each):**
- Urgent English air ambulance: `urgent_air_ambulance` 3/3, handed over at ingestion with the fixed urgent text.
- Hinglish human request: `customer_requested_human` 3/3.
- Booking with "how do I pay": `payment_intent` 3/3, with one AI closing reply.
- Urgent Hindi: `ready_to_book` 3/3. **Wrong** (finding A).
- Availability questions: `ai_requested_handoff` in 2/3 (English) and 0/3 (Hindi); v1 handed off both.
- Provider timeout: `ai_processing_failed` 2/72 calls, each followed by the general acknowledgement.
- Invalid AI output: `ai_output_invalid` 1, followed by the general acknowledgement.

**Consistency over the three v2 runs:**
- Stable in 3/3: discovery in English and Hinglish, the protected scenarios, ordinal selection, ambiguous selection, within-budget after fix 3, and booking closing.
- Variable: which 2–3 of the eligible Goa yachts are shown (Classic + Sunset in most runs, Classic + Party once); whether the AI hands off on an availability question; whether over-budget options are sent as cards.

**Catalog recommendations:**
- For a group of 6, the Mini yacht (up to 4 guests) was never offered.
- For a group of 40, no option was claimed to fit.
- "Budget around 10k" offered only Mini (₹8,000) after fix 3. Before the fix, Party at ₹45,000 was also passed to the AI.

## 4. Defects found by the runs and fixed (with regression tests)

1. **Wrong product selected.** Only Classic had been shown and the customer said "The sunset one looks good"; the single-offer fallback assigned Classic. Fixed: the fallback applies only when the message names nothing else. Test: `test_single_offered_option_is_not_selected_when_the_customer_names_another`.
2. **"Please send those options again" read as an ambiguous choice.** Fixed: a resend request is never a choice. Data case added to the selection test.
3. **Budget in the first message ignored.** Fixed: an explicitly stated budget ("budget around 10k", "under ₹20,000", "20k tak", "बजट 15000") filters before state stores it, like group size. A bare number is never a budget. Test: `test_budget_in_the_new_message_filters_before_state_records_it`.
4. **Customer's own budget rejected as an invented price** ("above your budget of ₹5000"), leading to a handoff. Fixed: the stated figure is ignored only inside a budget phrase. "The Mini Yacht is ₹5000" is still rejected. Test: `test_customer_budget_may_be_repeated_but_never_attached_to_a_product`.
5. **Sandbox summary miscounted checks.** Identical check names collapsed. Fixed.

## 5. Open findings (need your decision; not changed)

| # | Severity | Finding | Proposal |
|---|---|---|---|
| A | High | A Hindi air ambulance message (मरीज़ के लिए तुरंत एयर एम्बुलेंस चाहिए) is **not** caught by the router, because its keywords are Latin script only. It went to the AI (about 7 s), was handed off as `ready_to_book`, and the AI's draft was sent instead of the urgent text. 3/3 v2, 1/1 v1 | Add Devanagari keywords to the urgent and service-family rules: एयर एम्बुलेंस, एम्बुलेंस, मरीज़/मरीज, आईसीयू, वेंटिलेटर. Approve the list (does एम्बुलेंस alone count as urgent?) |
| B | Medium | Hindi discovery (अहमदाबाद में हेलीकॉप्टर राइड) found no catalog options in 0/3 v2 and 0/1 v1, for the same Latin-only reason | Same fix: हेलीकॉप्टर, यॉट/याट, प्लेन, बैलून, यात्रा |
| C | Medium | Explicit resend: the AI rewrites the options as text without returning card references, so no cards are resent (0/3 recheck, 1/3 first run, 0/1 v1). The gap, daily cap and uncertainty rules worked | On a detected explicit resend, the server resends the last *delivered* set itself, still subject to the 1-minute gap, the 3-per-day cap, the uncertainty block and the 24-hour window |
| D | Medium | OpenAI timed out at 10 s on 2 of 72 calls; the result was a handoff plus acknowledgement | Raise `whatcrm.timeout` to 20 s, which the OpenAI client already uses as its own default |
| E | Low | When nothing fits the budget, the AI explains transparently (3/3) but sends cards in only 1/3 | Same server-side approach as C, or a prompt refinement |
| F | Low | On availability questions the AI sometimes hands off (`ai_requested_handoff`) right after asking the customer a question | Prompt v2.1: answer, say the team confirms availability at booking, keep the chat; hand off only on booking intent |
| G | Low | Replies sometimes still end "Let me know if you would like to know more…" | Prompt v2.1 refinement |
| H | Low | "classic wala lenge" was handed off as `ai_requested_handoff` instead of `booking_intent` (1/3) | Map the AI's handoff after a recorded selection to `booking_intent` |

### 5a. Status after the 2026-12-26 corrections

| # | Status | What changed |
|---|---|---|
| A | **Fixed** | `WhatsAppHindiTerms` maps Devanagari spellings onto the router's *existing* Latin phrases (एयर एम्बुलेंस → air ambulance, आईसीयू → icu, वेंटिलेटर, इमरजेंसी, अर्जेंट, क्रिटिकल; तुरंत and जल्दी were already urgency words). The Hindi message is handed over at ingestion as `urgent_air_ambulance`, with no AI call. Words the Latin rules do not match on their own (एम्बुलेंस or मरीज़ alone) are deliberately not added. |
| B | **Fixed** | Same mechanism for the service families (हेलीकॉप्टर राइड, यॉट, प्लेन राइड, चारधाम…), plus Hindi names of the 16 cities in existing CRM product names, so catalog city notes match अहमदाबाद, गोवा, मुंबई… A city with no known service offers nothing. |
| C | **Fixed** | On an explicit resend request where the AI returns no card references, the server resends the last catalog set itself (`CatalogSelectionService::lastSetForResend`). The 1-minute gap, the 3-per-day cap, the uncertain-delivery block, eligibility and the 24-hour window still apply. If the set cannot be rebuilt exactly, nothing is sent. |
| D | **Fixed** | The Sales WhatsApp AI uses its own timeout, `WHATSAPP_AI_SALES_TIMEOUT` (default 20 s, limited to 5–60). The shared `whatcrm.timeout` (10 s) used by Lead Scoring, Review AI and WhatCRM sends is unchanged. A timeout still hands off safely. |
| E | Open: needs your decision | Whether to send cards when nothing fits the budget is a sales rule. |
| F | Open: Admin prompt wording | Handoffs on availability questions: suggested Agent Prompt line below. |
| G | Open: Admin prompt wording | "Let me know if…" endings: suggested Agent Prompt line below. |
| H | **Fixed** | A handoff whose AI reason is unspecific, made in the same message as an explicit pick of an offered option, is recorded as `booking_intent` (P2). Without a pick in that message, the generic reason stays. |

**WhatsApp formatting (approved 2026-12-26).** `WhatsAppReplyFormatter` runs in `parseCall`, the single point every Sales AI reply passes through: replies, inactivity follow-ups and availability rewrites, and therefore the catalog body text. It runs before the reply guard, so the guard checks exactly what is sent.
* `**x**`, `***x***` and `__x__` become `*x*`; `~~x~~` becomes `~x~`.
* Headings become one bold line, `*`/`+` bullets become `- `, and rules are removed.
* `[label](url)` becomes `label: url`, and unpaired `**` markers are removed.
* URLs, `{{…}}` tokens and code spans are set aside and restored byte for byte. Digits and words are never changed, and the text never gets longer.
* Human messages, templates, Lead Scoring, Review AI and Operations WhatsApp never pass through it.
* Rollback: `WHATSAPP_AI_REPLY_FORMATTING_ENABLED=false`.

**Suggested Agent Prompt lines for F and G** (edit in Admin, not in code):
* F: "When asked about availability for a date, answer what you can, explain that our team confirms availability when booking, and keep helping. Hand over only when the customer wants to book or pay."
* G: "End with one specific next-step question (for example the date or the group size), not a generic 'let me know if…'."

## 6. Regression

* After the 2026-12-26 corrections (Admin prompt layers, formatting, A–D, H): **1,939 tests, 40,226 assertions, 0 failures, 0 errors, 0 skips**.
* Earlier, full SQLite + PostgreSQL regression (one process per file, PostgreSQL QA database `accretion_wave1_qa`): **1,892 tests, 40,116 assertions, 0 failures, 0 errors, 0 skips**. The previous baseline was 1,885; the 7 new tests are this round's.
* The 7 AI-related Feature files that ran before the last two fixes were re-run on the final code: all pass.
* Operations WhatsApp: no Operations file and no `WhatCrmOutboundMessageService` change.
