---
last_mapped_commit: 383b8e6166e4420536057e24720e3cc4c4ab7918
last_mapped_at: 2026-11-28
---
# External Integrations

**Analysis Date:** 2026-11-28

## APIs & External Services

**AI / LLM providers:**
- OpenAI Responses API - lead scoring, WhatsApp AI replies, AI model profiles
  - Endpoint: `https://api.openai.com/v1/responses` (`app/Services/Ai/OpenAiProviderClient.php`, `config/whatcrm.php`)
  - Clients: `app/Services/LeadAiOpenAiClient.php`, `app/Services/WhatsAppOpenAiClient.php`, `app/Services/Ai/OpenAiProviderClient.php`
  - Auth: OpenAI key stored per provider profile (see `app/Models/AiModelProfile.php`, `app/Models/WhatsAppAiAgentSetting.php`) and/or env (`WHATCRM_*` keys)
- Google Gemini (Generative Language API) - alternative AI provider
  - Endpoint base: `https://generativelanguage.googleapis.com/` (`app/Services/Ai/GeminiProviderClient.php`)
  - Provider selection: `app/Services/Ai/AiProviderManager.php` (`openai` and `gemini` cases)
- Provider selection and per-lead scoring: `app/Services/LeadAiScoringService.php`, `app/Services/WhatsAppAiReplyService.php`

**WhatsApp / messaging:**
- Meta WhatsApp Cloud API (Graph API)
  - Send messages: `https://graph.facebook.com/v25.0/{phone_number_id}/messages` (`app/Http/Controllers/SendMessageController.php`)
  - Media download: `https://graph.facebook.com/v18.0/{media_id}` (`app/Services/Review/MetaWhatsAppMediaService.php`)
  - Auth: `META_WHATSAPP_TOKEN`; phone number ID `META_WHATSAPP_PHONE_NUMBER_ID`
  - Config: `config/services.php` (`meta_whatsapp`)
- Interakt WhatsApp API (`https://api.interakt.ai/v1/public/message/`) - primary WhatsApp sender with fallback
  - Used in `app/Http/Controllers/SendMessageController.php` and `app/Http/Controllers/RideController.php` (ride reminders; falls back to WhatsCRM on failure)
  - Phone formatting: `app/Support/WhatsAppPhoneNumber.php`
- WhatsCRM (internal/partner WhatsApp gateway) - `config/services.php` (`whatscrm`, `whatscrm_vouchers`)
  - API: `WHATSCRM_API_URL`, `WHATSCRM_API_TOKEN`
  - Vouchers API: `WHATSCRM_VOUCHERS_API_URL`, `WHATSCRM_VOUCHERS_API_TOKEN`, `WHATSCRM_VOUCHERS_APP_ID`, `WHATSCRM_VOUCHERS_BUSINESS_ID`, `WHATSCRM_VOUCHERS_WHATSAPP_PHONE_ID`
  - Inbound webhook token: `WHATCRM_WEBHOOK_TOKEN`; outbound send token: `WHATCRM_SEND_MESSAGE_TOKEN`
- MSG91 (SMS / WhatsApp / email / campaigns)
  - Campaigns control and numbers API: `https://control.msg91.com` (`MSG91_CAMPAIGNS_*` keys, `config/services.php`)
  - Transactional API: `https://api.msg91.com` (`MSG91_AUTH_KEY`, `MSG91_BOOKING_EMAIL_TEMPLATE`, `MSG91_EMAIL_*`)
  - Inbound webhook: `routes/msg91-webhooks.php`, secret `MSG91_CAMPAIGNS_WEBHOOK_SECRET`
  - WhatsApp integrated number: `MSG91_WHATSAPP_INTEGRATED_NUMBER`
  - Auth: `MSG91_AUTH_KEY`, `MSG91_CAMPAIGNS_AUTH_KEY`
- Operations WhatsApp gateway - `config/operations.php` (`operations_ride_alert`), `OPERATIONS_WHATSAPP_API_KEY`, `OPERATIONS_WHATSAPP_TOKEN`, `OPERATIONS_WHATSAPP_WEBHOOK_TOKEN`

**Google services:**
- Google OAuth / Socialite - staff login (`app/Http/Controllers/Auth/GoogleLoginController.php`); `accounts.google.com`
  - Auth: `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GOOGLE_REDIRECT_URI` (`config/services.php` `google`)
- Google Chat API and Workspace Events (Pub/Sub subscription)
  - Client: `app/Services/GoogleChat/GoogleChatClient.php`, subscription management `app/Services/GoogleChat/GoogleChatSubscriptionService.php`
  - Endpoints: `https://chat.googleapis.com`, `https://workspaceevents.googleapis.com`
  - Inbound: Pub/Sub push verified with `GOOGLE_CHAT_PUBSUB_AUDIENCE` and `GOOGLE_CHAT_PUBSUB_SERVICE_ACCOUNT`; shared secret read from config key `pubsub_webhook_secret` (see `config/services.php`)
  - Config keys: `GOOGLE_CHAT_INTEGRATION_USER`, `GOOGLE_CHAT_ALLOWED_SPACES`, `GOOGLE_CHAT_SPACE_LABELS`, `GOOGLE_CHAT_QUEUE_CONNECTION` (dedicated `google-chat` queue)
- Google Drive - database and code backups (`config/services.php` `google_drive_backup`, `config/crm_backup.php`) and review assets (`google_drive_review`)
  - Keys: `GOOGLE_DRIVE_CLIENT_ID`, `GOOGLE_DRIVE_CLIENT_SECRET`, `GOOGLE_DRIVE_REFRESH_TOKEN`, `GOOGLE_DRIVE_API_KEY`, `GOOGLE_DRIVE_BACKUP_*`
- Google Sheets (CSV export) - pricing sheet import: `WHATCRM_PRICING_SHEET_CSV_URL`, `WHATCRM_PRICING_SHEET_GID` (`config/whatcrm.php`); sheet link references in `https://docs.google.com`

**Telephony / voice:**
- Skyrack (call/lead platform) - `https://call.skyrack.ai`
  - Leads API: `SKYRACK_LEADS_API_URL`, `SKYRACK_LEADS_API_TOKEN`, `SKYRACK_LEADS_API_ENABLED`, `SKYRACK_LEADS_API_TIMEOUT`, `SKYRACK_LEADS_BACKFILL_LIMIT`
  - Code: `app/Services/Skyrack/`, `app/Services/SkyrackLeadSyncService.php`, `app/Services/SkyrackLeadPayloadBuilder.php`
- VI CPaaS (IVR / DTMF campaign and report API) - `config/services.php` (`vi_cpaas`)
  - Keys: `VI_CPAAS_AUTH_URL`, `VI_CPAAS_REPORT_URL`, `VI_CPAAS_USERNAME`, `VI_CPAAS_PASSWORD`, `VI_CPAAS_DNI`, `VI_CPAAS_CAMPAIGN_ID`, `VI_CPAAS_TIMEOUT`
  - Code: `app/Services/ViCpaasService.php`, `app/Services/DtmfAllocationService.php`, `app/Services/IvrImportService.php`
- Call summary service - `config/call_summary.php`, `app/Services/CallSummaryIntegrationService.php`

**Travel / partners:**
- Airpoints loyalty integration - `https://airpoints.airaccretion.com` (`config/services.php` `airpoints`, `AIRPOINTS_API_URL`); code `app/Services/AirpointsIntegrationService.php`
- Website catalog and lead intake - `config/services.php` (`website_catalog`, `website_lead_webhook`); code `app/Services/WebsiteCatalogProductSyncService.php`, `app/Services/WebsiteCatalogDataService.php`; public site domains `airaccretion.com` / `accretionaviation.com`
- Lead API (external lead ingestion) - `LEAD_API_KEY`, `LEADS_API_TOKEN`, `LEADS_API_URL`, `WHATCRM_LEGACY_LEAD_API_ENABLED`, route set in `routes/api.php`
- n8n automation - `WHATCRM_N8N_ASSIGNMENT_WEBHOOK` (assignment webhook), `N8N_ATTENDANCE_API_TOKEN`, `N8N_ATTENDANCE_ACTOR_USER_ID` (attendance sync)
- Interakt, Meta, and n8n are contacted from the server; no client-side SDK is used for them

**Shared/unknown SaaS endpoints seen in code:**
- `https://api.interakt.ai` - WhatsApp (above)
- `https://web.airaccretion.com` - internal web host referenced in config
- `https://webaccertionaviation.pleximus.co.in` - default `APP_URL` in `config/app.php`

## Data Storage

**Databases:**
- PostgreSQL (default connection `pgsql` in `config/database.php`)
  - Connection: `DB_CONNECTION`, `DB_HOST`, `DB_PORT` (5432), `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, or `DATABASE_URL`
  - Client: Eloquent ORM and query builder (Laravel 8); `doctrine/dbal` for schema changes
  - Migrations: `database/migrations/` (~194 files)
- MySQL - supported via `mysql` connection; `MYSQL_ATTR_SSL_CA` for TLS
- SQLite - `sqlite` connection defined (used for local tests; `DB_FOREIGN_KEYS`)
- SQL Server - `sqlsrv` connection defined, not required by default

**File Storage:**
- Local filesystem (`storage/`, default disk `local`)
- Production: shared Docker volume `app_storage` mounted at `storage` (`.github/workflows/deploy.yml`)
- S3 disk configured in `config/filesystems.php` (`AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_DEFAULT_REGION`); not the default
- Google Drive backup target (see Google services)
- Backup encryption: `CRM_BACKUP_ENCRYPTION_PASSWORD`, `CRM_BACKUP_REQUIRE_ENCRYPTION`, `CRM_BACKUP_STORAGE_ROOT`, `CRM_BACKUP_TEMP_DIR` (`config/crm_backup.php`)

**Caching:**
- Default cache driver `file` (`CACHE_DRIVER`)
- Redis supported: `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD`, `REDIS_CACHE_DB`, `REDIS_PREFIX`; `REDIS_CLIENT` selects phpredis or predis
- Application-level cache TTL: `CRM_MASTER_CACHE_TTL`, `WHATCRM_PRICING_SHEET_CACHE_TTL` (`app/Services/MasterDataCacheService.php`)

**Queues:**
- Default `sync` (`QUEUE_CONNECTION`); production typically uses `database` or `redis`
- Additional: `sqs` (`SQS_PREFIX`, `SQS_QUEUE`; default region `us-east-1`), dedicated `google-chat` queue
- Failed jobs: `QUEUE_FAILED_DRIVER` (default `database-uuids`)
- 11 queued job classes under `app/Jobs/`

## Authentication & Identity

**Staff web login:**
- Laravel session auth via Laravel UI scaffolding, with Google OAuth through Socialite (`app/Http/Controllers/Auth/GoogleLoginController.php`)
- Session driver `SESSION_DRIVER` (default `file`); session config in `config/session.php`

**API auth:**
- Laravel Sanctum personal access tokens (`config/sanctum.php`, `routes/api.php` `auth:sanctum`)
- Shared-secret / bearer tokens for webhooks and machine clients:
  - `WHATCRM_WEBHOOK_TOKEN`, `WHATCRM_SEND_MESSAGE_TOKEN`, `WHATCRM_AI_*`
  - `OPERATIONS_WHATSAPP_WEBHOOK_TOKEN`
  - `MSG91_CAMPAIGNS_WEBHOOK_SECRET`
  - `GOOGLE_CHAT_PUBSUB_*`
  - `N8N_ATTENDANCE_API_TOKEN`
  - `LEAD_API_KEY`
- Role / permission checks live in the app layer (`app/Services/TargetAccessService.php`, `app/Services/Auth/`); no external IdP

**Auth provider:**
- Custom, with Google as the only external identity provider

## Monitoring & Observability

**Error Tracking:**
- Not detected (no Sentry or Bugsnag package in `composer.json`); Ignition is dev-only

**Logs:**
- Laravel logging; default channel from `LOG_CHANNEL` (`config/logging.php`)
- Optional Slack webhook: `LOG_SLACK_WEBHOOK_URL`
- Optional Papertrail: `PAPERTRAIL_URL`, `PAPERTRAIL_PORT`
- Custom log retention knobs: `CRM_CUSTOM_LOG_RETENTION_DAYS`, `CRM_EMAIL_LEAD_LOG_RETENTION_DAYS`, `CRM_REMINDER_LOG_RETENTION_DAYS`
- Scheduler health: `CRM_SCHEDULER_HEARTBEAT_MAX_AGE_MINUTES`; disk and queue warnings `CRM_DISK_WARNING_PERCENT`, `CRM_QUEUE_WARNING_JOBS`, `CRM_FAILED_JOBS_WARNING`

## CI/CD & Deployment

**Hosting:**
- Self-managed VPS reached over SSH; Docker containers run PHP-FPM and nginx
- Remote path: `/root/main-crm` on the host

**CI Pipeline:**
- GitHub Actions (`.github/workflows/deploy.yml`), triggered on push to `main`
  - Job 1: build image and push to Docker Hub (`main-crm:latest` and `main-crm:<sha>`)
  - Job 2: SCP nginx config, then SSH deploy: pull image, extract `public/`, run `docker compose -f docker-compose.prod.yml`
- Secrets used by the workflow (names only): `DOCKER_USERNAME`, `DOCKERHUB_PASSWORD`, `SSH_HOST`, `SSH_USERNAME`, `SSH_PRIVATE_KEY`

**Container registry:**
- Docker Hub (`${DOCKER_USERNAME}/main-crm`)

## Environment Configuration

**Required env vars (names only):**
- `APP_KEY`, `APP_ENV`, `APP_URL`
- `DB_CONNECTION`, `DB_HOST`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`
- `MAIL_MAILER` and matching mailer credentials
- `WHATSCRM_API_URL`, `WHATSCRM_API_TOKEN`, `META_WHATSAPP_TOKEN`, `META_WHATSAPP_PHONE_NUMBER_ID`
- `OPENAI_*` / `WHATCRM_*` AI settings for the active provider
- `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GOOGLE_REDIRECT_URI` (login)
- `GOOGLE_CHAT_*` (chat integration, if enabled)
- `SKYRACK_LEADS_API_*` and `VI_CPAAS_*` (telephony, if enabled)

**Secrets location:**
- Server: `.env` file at the deployment root (`/root/main-crm/.env`), created manually before deploy (deploy fails if missing)
- Local development: `.env` at project root (not committed; `.env.example` is the template)
- Some keys are stored in the database per record (AI provider profiles in `app/Models/AiModelProfile.php`, WhatsApp agent settings in `app/Models/WhatsAppAiAgentSetting.php`)
- Google Drive backup uses a refresh token; the OAuth client is set via env

## Webhooks & Callbacks

**Incoming:**
- Meta WhatsApp / WhatsCRM inbound messages and delivery status: routes in `routes/web.php` and `routes/api.php` (WhatsCRM webhook token-protected)
- MSG91 campaign and delivery callbacks: `routes/msg91-webhooks.php`
- Google Chat events via Pub/Sub push: handled through `app/Services/GoogleChat/` (audience and service account verified)
- WhatsApp Cloud API inbound and review media: `app/Services/Review/` (media fetch via `MetaWhatsAppMediaService`)
- Operations WhatsApp webhook: `OPERATIONS_WHATSAPP_WEBHOOK_TOKEN`
- Lead intake API: `routes/api.php` (`LEAD_API_KEY`)
- Website lead webhook: `config/services.php` `website_lead_webhook`
- n8n attendance endpoints: `N8N_ATTENDANCE_*`
- Email lead ingestion: IMAP polling of the mailbox configured with `EMAIL_LEADS_IMAP_HOST` and `EMAIL_LEADS_IMAP_PORT` (`app/Services/EmailMailboxService.php`)

**Outgoing:**
- OpenAI Responses API, Google Gemini API (AI scoring and replies)
- Meta Graph API (WhatsApp Cloud sends and media fetch)
- Interakt WhatsApp API (ride reminders and booking messages)
- WhatsCRM send and voucher APIs
- MSG91 control, numbers, and transactional APIs
- Skyrack leads API and VI CPaaS report and auth APIs
- Google Chat API and Workspace Events subscriptions
- Airpoints loyalty API
- n8n assignment webhook (`WHATCRM_N8N_ASSIGNMENT_WEBHOOK`)
- Slack webhook for logs (optional)
- Outbound mail: SMTP (`MAIL_*`), Mailgun (`MAILGUN_*`), Postmark (`POSTMARK_TOKEN`), or SES (`config/services.php` `ses`)

---

*Integration audit: 2026-11-28*
