# 06 · Sales WhatsApp credential and security findings

No token value was printed or copied during this audit. The working Sales sending flow and provider contract were **not** changed.

## 1. Credentials at rest

| Where | What | Evidence | Who can read it |
|---|---|---|---|
| `whatsapp_messages.raw_payload` (JSON) | Every **template** send stores `whatcrm_request` including `token` (the WhatCRM template API token). This is baseline behaviour. Local copy: 6 of 6 outbound rows are templates with a `token` key. | [WhatCrmOutboundMessageService.php](../../../app/Services/WhatCrmOutboundMessageService.php) `sendTemplate()` payload (`'token' => $apiToken`), stored as `raw_payload.whatcrm_request` | Anyone with database access: the DB role, server root, anyone holding a database dump. **Daily `crm:backup-daily` dumps on Google Drive are unencrypted.** No CRM screen, API or export returns `raw_payload`: the inbox maps fields explicitly, and webhook and API responses return IDs only. `WhatsAppMessage` has no `$hidden`, so any future `toArray()` or `toJson()` would expose it. |
| Text sends | The token is sent in the **URL query** (`send-message?token=…`), not stored in the payload. | `urlWithToken()` | — |
| Application logs | **The token appears in logs.** Guzzle/cURL errors include the full URL. The local `storage/logs/laravel.log` contains **308 lines with `send-message?token=<value>`** (207 in August and 73 in September 2026 from "WhatCRM assignment customer message failed"; 28 from "Booking confirmation WhatsApp failed"). Those log statements came from older code. | log grep (values redacted) | Server root, anyone with log access or log backups. |
| Current code paths that can still log the URL | `ReviewWhatsAppService` (lines 54, 260, 304) and `WhatsAppAiReplyService` (83, 92) log `$e->getMessage()`. A connection error on a text send would log the token-bearing URL. The inbox and API controllers already log only the exception type. | grep | — |
| Integration error columns | `WhatCrmAssignmentCustomerMessageService::storeError()` stores `getMessage()`. Template URLs carry no query token, so the risk there is low. | lines 207-221 | Database readers |

## 2. Recommendations (not implemented; need approval)

1. **Rotate both WhatCRM Sales tokens** (text and template). They have been written to logs and to every database dump since template logging began. Rotation is an operational change, coordinated with the provider.
2. **Redact before persistence** (backward compatible): store `whatcrm_request` with `token` replaced by `"[redacted]"` and keep every other field (sendTo, templetName, exampleArr, mediaUri, response). Audit value is preserved and only the secret is removed.
3. **Mask URLs in logs:** pass outbound exception messages through `SafeLogContext` (it already masks `token` keys) or strip query strings before logging.
4. **Historical cleanup** of existing `raw_payload` rows and old log files is a **separate, approved data change.** Take a backup first, update only the `token` key, and record the row count. Rotation makes the old values useless, so cleanup can wait until after rotation.
5. Add `raw_payload` to `WhatsAppMessage::$hidden`.
6. Encrypt database backups ([04](04-backup-restore-rehearsal-plan.md)) and set `CRM_BACKUP_INCLUDE_ENV=false`.

## 3. Reliability findings (documented; Sales 24-hour guard unchanged)

| Finding | Evidence | Risk | Proposed (later) |
|---|---|---|---|
| Inbound webhook 422s are not logged | `WhatCrmMessageController::store()` returns 422 on validation failure or invalid phone without logging | A lost customer message is invisible. The 24-hour guard may then block a legitimate reply. | Log a masked payload summary and reason on 422. |
| Possible false "incoming" classification | `WhatCrmMessageNormalizer`: any event without `direction: outgoing` is treated as incoming; phone may come from `messageObject.to` (a recipient field) | A status or agent-sent event could open the 24-hour window falsely. The guard then allows a send that Meta later rejects. | Confirm the WhatCRM webhook event types with the provider; inspect production `raw_payload` shapes read-only. |
| Window-closed API responses not logged | `WhatCrmSendMessageController` returns 422 `CUSTOMER_WINDOW_CLOSED` and logs only on exceptions | External callers fail silently on the CRM side. | Log at info level with masked phone and caller. |
| Review link silent failure | `ReviewWhatsAppService::sendText()` returns false on a closed window with no log | The review request is not sent and nobody knows. | Log, and fall back to the approved review template. |
| No delivery-status callbacks | Provider status is stored only at send time; duplicate provider IDs return early without update | Meta's asynchronous failures (for example 131047, outside the 24-hour window) are never recorded. | Confirm whether WhatCRM sends status webhooks; if so, add an update path. |
| Unknown external callers of `/api/whatcrm/send-message` | Route protected by the same `whatcrm.auth` token as the inbound webhook; no caller in the repository | Unknown systems now receive 422 when the window is closed. A shared token means one leak exposes both directions. | Identify callers from production nginx access logs (operator command in [08](08-production-information-required.md)); consider separate tokens. |
| Provider contract | Sales send responses contain `metaResponse.messages[0].message_status`, which indicates the Meta WhatsApp Cloud API underneath | Meta's public rule: free-form messages only within 24 hours of the customer's last message. Not confirmed for this specific account. | Written confirmation from WhatCRM for the Sales account. |
