# 02 · WhatsApp credential redaction: implementation and tests

**Status: IMPLEMENTED LOCALLY. PRODUCTION VERIFICATION PENDING.** No live credential was rotated or read. Provider request formats are unchanged.

## Credential trace (Sales and Operations WhatCRM)

| Stage | Where | Before | After |
|---|---|---|---|
| Loaded | `config/whatcrm.php` (`token`, `send_message_token`, `template_message_token`), `config/operations_whatcrm.php` (`webhook_token`, `send_message_token`) | env only | unchanged |
| Sent to provider: text (Sales and Operations) | `WhatCrmOutboundMessageService::sendMessage()`: `send-message?token=…` query string | as-is | **unchanged** (test asserts the token is still in the URL) |
| Sent to provider: template (Sales) | `sendTemplate()`: JSON body `token` plus `Authorization: Bearer` | as-is | **unchanged** (test asserts both) |
| Written to the database | `whatsapp_messages.raw_payload`: `whatcrm_request` (template body including `token`), `whatcrm_response`, Operations `provider_response` | raw | **redacted copy**: secret keys become `[redacted]`; configured token values and `?token=` query values are masked; all other audit fields kept |
| Returned to the frontend or API | Sales inbox (`WhatsAppInboxController::send`) and `/api/whatcrm/send-message` return `whatcrm_response` | raw provider response | redacted |
| Written to logs or exceptions | `SafeLogContext::exception()`/`mask()` (500 chars of `getMessage()`); `ReviewWhatsAppService` (3), `WhatsAppAiReplyService` (2), `WhatCrmAssignmentCustomerMessageService` (log + `storeError` DB column) | raw `getMessage()`, so cURL errors carried `send-message?token=<value>` | passed through `SecretRedactor` |
| Operations reply attempts | `operations_whatsapp_reply_attempts.result` stores fixed messages only | already safe | unchanged (test asserts) |
| Exports | No export reads `whatsapp_messages.raw_payload` (searched `app/Exports`, controllers, views) | — | — |

Audit fields kept: message type, recipient (`sendTo` / `messageObject.to`), template name and body values, provider message ID, provider status, `crm_outbound` markers, conversation and agent attribution, request ID (Operations).

## Changes

| File | Baseline behaviour | Risk | Minimal change | Security impact | Compatibility |
|---|---|---|---|---|---|
| `app/Support/SecretRedactor.php` (new) | — | — | Masks secret keys (`token`, `access_token`, `authorization`, `api_key`, …), `?token=`/`&key=` query values, `Bearer …`, and the configured WhatCRM token values (≥ 8 chars) | Central redaction | Pure function; used only on stored, logged and returned copies |
| `app/Services/WhatCrmOutboundMessageService.php` | Stored the template request (with token) and raw responses; returned raw responses | Token in every template row, in dumps and backups, and in browser/API responses if echoed | Wrap `whatcrm_request`, `whatcrm_response` and `provider_response` in `SecretRedactor::array(…, [$apiToken])` | No new token persisted or returned | Request objects sent to the provider are untouched; stored JSON keeps the same keys |
| `app/Support/SafeLogContext.php` | `exception()` logged 500 chars of the raw message | Token-bearing URLs in logs | Run strings through `SecretRedactor::string()` | Logs no longer carry tokens | Same keys and truncation |
| `app/Services/Review/ReviewWhatsAppService.php`, `WhatsAppAiReplyService.php`, `WhatCrmAssignmentCustomerMessageService.php` | `'error' => $e->getMessage()` | Same | `SecretRedactor::message($e)` | Same | Message text otherwise identical |

## Regression test

`tests/Feature/WhatsApp/WhatsAppCredentialRedactionPostgresTest.php` (isolated QA PostgreSQL, fake providers that **echo the token back**). Before the fix: **5 of 5 failed** (token found in the Sales inbox response, `sendTemplate()` result, Operations `raw_payload`, the API response, and `SafeLogContext`). After the fix: **5 of 5 pass, 81 assertions**.

1. Sales inbox text send: token still in the provider URL; absent from the response and from `raw_payload`.
2. Sales template send: token still in body and Bearer header; stored `whatcrm_request.token = "[redacted]"`; `templetName` and `sendTo` kept.
3. Operations send: absent from the response, `raw_payload` and reply attempts.
4. `/api/whatcrm/send-message`: absent from the response and `raw_payload`.
5. Connection error with `send-message?token=…`: absent from `SafeLogContext`, `SecretRedactor::message()`, and the review failure log (`Log::spy`).

## Not done (requires approval): rotation and historical cleanup

**Procedure proposal (do not run without written Owner approval):**

1. **Rotate** both Sales WhatCRM tokens (text and template) and, if shared, the inbound webhook token, with the provider in a planned window. Update the production secret store. Confirm one test template and one text send to an internal number. Keep the old token disabled, not deleted, until confirmed.
2. **Deploy this redaction first,** so new rows and logs stay clean after rotation.
3. **Historical `raw_payload` cleanup** (separate approved data change): take a backup first, then `UPDATE whatsapp_messages SET raw_payload = jsonb_set(raw_payload::jsonb, '{whatcrm_request,token}', '"[redacted]"')::json WHERE raw_payload::jsonb #> '{whatcrm_request,token}' IS NOT NULL AND raw_payload::jsonb #>> '{whatcrm_request,token}' <> '[redacted]';` (verify the column type first; record the affected row count before and after). After rotation the old values are useless, so this is hygiene, not urgency.
4. **Historical logs:** the local `storage/logs/laravel.log` has 308 token-bearing lines. On production, rotate and archive the log files under the retention policy; do not edit them in place.
5. **Backups:** existing Google Drive dumps contain the token. Rotation neutralises it; delete old backups only under the approved retention policy.
