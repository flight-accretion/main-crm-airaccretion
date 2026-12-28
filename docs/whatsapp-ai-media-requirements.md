# Voice notes and images in Sales WhatsApp AI: what is needed

Status: **not implemented.** A person handles voice notes and images, as today. This document lists exactly what is missing. No provider contract is assumed.

## What the CRM has today

* `app/Services/WhatCrmMessageNormalizer.php` keeps only the text body and `message_type` from WhatCRM webhooks. For media it stores the raw payload but extracts no media ID, URL, MIME type or caption.
* `app/Services/Review/MetaWhatsAppMediaService.php` (review flow only) downloads media by a **Meta media ID** found in `raw_payload` at `media.id`, `image.id`, `audio.id`, `video.id` or `document.id`. It downloads through the Meta Graph API: `GET /v18.0/{media-id}` → `url`, then `GET url`. It uses the token `services.meta_whatsapp.token`.
* The local CRM database has **no inbound WhatsApp message at all** (only 6 outgoing templates), so no real payload sample exists locally. The test fixtures contain no WhatCRM media sample either.

## Required inputs (one each, from production or WhatCRM)

1. **Inbound WhatCRM webhook samples**, with personal data replaced, for:
   * a voice note (`audio` with `voice: true`)
   * a forwarded audio file
   * an image with a caption
   * an image without a caption

   Two questions must be answerable from the samples:
   * Does WhatCRM pass the Meta media ID (`messageObject.audio.id` / `image.id`), a WhatCRM-hosted URL, or both?
   * What are the field names for `mime_type`, `sha256` and `caption`?
2. **If WhatCRM passes only the Meta media ID:** a token that may read media for the **Sales** phone number. That means a system-user token with `whatsapp_business_messaging` on the Sales WABA. The existing `services.meta_whatsapp.token` belongs to the internal `sales_update` sender. Whether it can read Sales media is unknown, and it must not be assumed.
3. **If WhatCRM passes its own URL:** WhatCRM's documentation of that URL. We need to know:
   * the authentication (header or signed URL)
   * how long it stays valid
   * the host name, which goes on a fixed allowlist with no redirects to other hosts (to prevent request forgery)
   * maximum file sizes
4. **An approved provider and terms for:**
   * speech-to-text for Hindi, English, Hinglish, Gujarati and Marathi;
   * image understanding.

   The existing OpenAI account could serve both, but only after you approve sending customer voice and images to it. The data-retention terms must also be accepted. No provider is chosen here.
5. **Business rules:**
   * the maximum voice-note length to transcribe (suggested 2 minutes);
   * whether transcripts are stored on the message, and for how long (suggested: same retention as messages);
   * which images may be interpreted. Suggested: destination photos and screenshots of our own website or WhatsApp catalog. Medical documents for air ambulance always go to a person and are never interpreted by the AI.

## How it would work once inputs exist (for planning only)

1. Ingestion stores the media reference. The download runs in a queued job, never in the webhook request, with a byte cap and MIME allowlist (`audio/ogg`, `audio/mpeg`, `audio/mp4`, `image/jpeg`, `image/png`, `image/webp`).
2. The transcript or image description is stored as untrusted customer text on the message. It is passed to the AI like a typed message and marked "(transcribed voice note)".
3. If anything fails (download, size, provider, confidence), the existing placeholder and human handoff stay.
4. Operations WhatsApp is unchanged.

## Addendum 2026-12-26: samples, providers, costs, retention (for approval)

### Webhook samples: what to send us

The local CRM has **no inbound message of any kind** (only 6 outgoing templates). Real samples can only come from the production WhatCRM webhook log or from WhatCRM. Please provide one raw webhook body for each case:
- a voice note
- a forwarded audio file
- an image with a caption
- an image without a caption

**Redaction before sharing:**
- Replace the phone number with `+910000000000`.
- Replace the name with `REDACTED`.
- Replace any `url` token or signature query parameter with `REDACTED`.
- Keep everything else unchanged: field names, `type`, `mime_type`, `sha256`, the media `id`, `voice`, `caption` and the WhatCRM wrapper fields. Those are exactly what we need.

**Expected shape (Meta Cloud API format; NOT a real sample):** if WhatCRM forwards Meta's message object, the core will look like this. The WhatCRM wrapper around it is unknown until we see a sample.

```json
{"type": "audio", "audio": {"id": "<META_MEDIA_ID>", "mime_type": "audio/ogg; codecs=opus", "sha256": "<base64>", "voice": true}}
{"type": "image", "image": {"id": "<META_MEDIA_ID>", "mime_type": "image/jpeg", "sha256": "<base64>", "caption": "<optional>"}}
```

Media IDs from Meta must be downloaded with a token that has `whatsapp_business_messaging` on the **Sales** WABA. If WhatCRM provides its own URL instead, we need its authentication method, how long it stays valid, its host and its size limits (see "Required inputs" above).

### Speech-to-text options

Prices are list prices found on 2026-12-26 from third-party trackers that cite the vendors. Confirm them on the vendors' live pricing pages before approving.

| Provider / model | Price | Hindi / Hinglish | Notes |
|---|---|---|---|
| OpenAI `gpt-transcribe` | about $0.0045 / min | Multilingual | Existing OpenAI account. Named the successor model; the `gpt-4o-*-transcribe` models are reported to shut down on 2027-02-26 |
| OpenAI `gpt-4o-mini-transcribe` | about $0.003 / min | Multilingual | Cheapest, but reported for shutdown in Feb 2027, so not for a new build |
| Sarvam `saaras` / `saarika` | about ₹30 / hour (₹0.50 / min); ₹45 / hour with speaker labels | Built for Indian languages and Hindi–English code-mixing | Indian provider: new account, contract and data terms |
| Google Cloud Speech-to-Text v2 (`chirp`) | about $0.016 / min standard; about $0.003 / min dynamic batch (not real-time) | hi-IN supported | Google Cloud project and billing |

At 300 voice notes a month averaging 1 minute, the cost is about $1.35 a month with `gpt-transcribe`, or ₹150 a month with Sarvam.

**Recommendation:** run a sandbox comparison of `gpt-transcribe` and Sarvam on 20 redacted real voice notes (Hindi, Hinglish, Marathi, Gujarati) before choosing. Accuracy on code-mixed speech matters more than cost at this volume.

### Image understanding options

- **The existing OpenAI vision-capable chat model.** Images are billed as input tokens; the cost per image depends on the model and image detail. It is measured in the sandbox before approval, not estimated here.
- **No image understanding.** The current placeholder plus a human handoff. This is the recommended default for anything other than destination photos and screenshots.

### Proposed retention rules (for approval)

1. **Audio and image files:** never stored permanently by the CRM. They are downloaded into temporary storage only for processing and deleted straight afterwards, at the latest within 24 hours, by a scheduled clean-up.
2. **Transcript or description:** stored on the WhatsApp message as untrusted customer text, with the same retention as the chat message itself. Each is labelled "(transcribed voice note)" or "(image description)".
3. **Never sent to a provider:**
   - images or audio in air-ambulance or medical conversations (handed to a person)
   - payment screenshots and ID documents (detected and handed to a person)
   - anything over the size or duration limit (suggested: 2 minutes, 10 MB)
4. **Provider terms:** API data must not be used for training. OpenAI's API terms state no training by default and up to 30 days of abuse-monitoring retention; confirm the current terms, and whether zero-retention is available for your account. A Sarvam or Google contract needs equivalent terms.
5. **Logs:** media IDs, URLs and tokens are never logged. Only a category and the duration or size are logged.

Sources (pricing):
- [OpenAI transcription pricing (costgoat.com)](https://costgoat.com/pricing/openai-transcription)
- [GPT Transcribe comparison (digitalapplied.com)](https://www.digitalapplied.com/blog/openai-gpt-transcribe-stt-model-comparison-2026)
- [gpt-4o-mini-transcribe (models.litellm.ai)](https://models.litellm.ai/models/gpt-4o-mini-transcribe)
- [Sarvam STT pricing (smallest.ai)](https://smallest.ai/blog/sarvam-ai-speech-to-text-pricing)
- [Sarvam pricing (usagepricing.com)](https://www.usagepricing.com/blueprint/sarvam-ai)
- [Google Speech-to-Text pricing](https://cloud.google.com/speech-to-text/pricing/)
