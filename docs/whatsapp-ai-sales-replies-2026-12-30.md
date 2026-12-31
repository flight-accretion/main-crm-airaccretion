# WhatsApp Sales AI: prices, language, photos and media (2026-12-30)

No migration, dependency, credential or configuration switch was added. Operations WhatsApp is unchanged.

## Prices

* The AI writes references; the CRM fills in amounts. `{{price:<number>}}` is a website product, `{{catalog_price:K1}}` a Meta catalog option of this reply.
* `{{price:<CRM product ID>}}` is accepted only if that product belongs to an option offered for this reply with exactly one verified price. Any other ID is refused.
* An amount the AI copied from an earlier message is accepted only if it stands with an offered option's name and equals its verified price.
* A broken reference no longer hands the chat over. The CRM lists the verified prices or, without any, asks for the details a quotation needs. When those are complete, a person prepares the quotation.
* A forged price, budget gap or price basis is still refused and handed to a person.
* "Whole boat, not per person" is sent only if the catalog description says so. A wrong "cheapest" is replaced by the lowest verified price of everything that fits.
* Last check: `WhatsAppAiReplyService::claimAndDeliver` refuses any text, caption or acknowledgement with an internal placeholder. Log key: `whatsapp.ai.unresolved_placeholder_blocked`.

## Language

`CustomerLanguage` decides from the customer's own messages: explicit wish, then the latest message that shows a language, then the recorded one, then English. Phone numbers, emails, dates, emojis, links, attachments, file names and unfilled variables do not change it. A valid draft in the wrong language gets one checked rewrite. Fixed texts exist in English, Hindi and Hinglish; for other languages the AI follows the customer and fixed texts are in English.

## Product photos

* "Can I see the pictures?" is answered with one photo of the option being discussed, as an ordinary WhatCRM image.
* Catalog images are WebP, which WhatsApp does not accept. The CRM asks Meta (one GET, 8 seconds at most) for its JPEG copy of the same product image. This needs the Meta Catalog token that the sync already uses.
* Without a verified photo the reply says so. Availability is never claimed. Booking, payment, complaint and human requests come first.

## WhatCRM answers

| Answer | Sales result |
|---|---|
| `success: true`, or a message ID | accepted (not proof of delivery) |
| `success: false` | not accepted, never resent automatically |
| HTTP 200 with neither | `PROVIDER_ACCEPTANCE_UNCONFIRMED`: stored as `unconfirmed`, never resent automatically |
| Timeout | uncertain, never resent automatically |

**For callers of the CRM send-message API:** an unconfirmed answer now returns `success: false` with this code, where it used to return `success: true`. Do not resend automatically on this code.

## Incoming media

* `img:<link>|<caption>` is stored as an image; `undefined` is not a caption. Older rows are shown correctly without being changed.
* `{{{senderMessage}}}` is a WhatCRM automation variable that was not filled in. The text never reached the CRM and must be fixed in WhatCRM. The inbox says so and the AI asks the customer to send it again.
* The Sales inbox loads media through the CRM for users who may see that chat: only from the configured WhatCRM host and `/meta-media/`, HTTPS, no redirects, known types, 16 MB, 10 seconds.
* The AI cannot read images, PDFs or voice notes. It says so and asks for the details in text.
* **Not verified:** the payloads WhatCRM really sends for documents, voice notes and video. One redacted webhook example of each is needed.

## Known local test condition

`KnowledgeScheduleTest` and `MetaCatalogSyncTest` assert that the new features are off by default. They fail if `AI_KNOWLEDGE_*` or `META_CATALOG_*` flags are switched on in the environment the tests run in. Run them with those flags unset.
