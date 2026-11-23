<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    // Airpoints integration configuration. The URL may be provided via
    'airpoints' => [
        'base_url' => env('AIRPOINTS_API_URL', 'https://airpoints.airaccretion.com/'),
    ],
    'lead_api' => [
        'key' => env('LEAD_API_KEY'),
    ],

    'website_lead_webhook' => [
        'token' =>
            env(
                'WEBSITE_LEAD_WEBHOOK_TOKEN'
            ),
    ],

    'meta_whatsapp' => [
        'token' => env('META_WHATSAPP_TOKEN'),
        'phone_number_id' => env('META_WHATSAPP_PHONE_NUMBER_ID'),
    ],

  'google_drive_review' => [

    'enabled' =>
        env(
            'GOOGLE_DRIVE_REVIEW_ENABLED',
            false
        ),

    'client_id' =>
        env(
            'GOOGLE_DRIVE_CLIENT_ID'
        ),

    'client_secret' =>
        env(
            'GOOGLE_DRIVE_CLIENT_SECRET'
        ),

    'refresh_token' =>
        env(
            'GOOGLE_DRIVE_REFRESH_TOKEN'
        ),

    /*
     * Optional.
     *
     * This does NOT authorize private Drive access.
     * OAuth credentials above do that.
     */
    'api_key' =>
        env(
            'GOOGLE_DRIVE_API_KEY'
        ),

    'folder_id' =>
        env(
            'GOOGLE_DRIVE_REVIEW_FOLDER_ID'
        ),
],

    'msg91' => [
        'auth_key'            => env('MSG91_AUTH_KEY'),
        'whatsapp_integrated' => env('MSG91_WHATSAPP_INTEGRATED_NUMBER'),
        'booking_email_template' => env('MSG91_BOOKING_EMAIL_TEMPLATE', 'extra_service_template'),
        'email_domain'        => env('MSG91_EMAIL_DOMAIN', 'accretion.in'),
        'email_from_address'  => env('MSG91_EMAIL_FROM_ADDRESS', 'confirm@accretionaviation.com'),
        'email_from_name'     => env('MSG91_EMAIL_FROM_NAME', 'Accretion Aviation'),
    ],
    // Dedicated, disabled-by-default campaign module. Existing MSG91 email,
    // WhatsCRM, booking and Operations integrations remain independent.
    'msg91_campaigns' => [
        'enabled' => env('MSG91_CAMPAIGNS_ENABLED', false),
        'dry_run' => env('MSG91_CAMPAIGNS_DRY_RUN', true),
        'template_sync_enabled' => env('MSG91_CAMPAIGNS_TEMPLATE_SYNC_ENABLED', false),
        'template_auto_sync_enabled' => env('MSG91_CAMPAIGNS_TEMPLATE_AUTO_SYNC_ENABLED', true),
        'template_create_enabled' => env('MSG91_CAMPAIGNS_TEMPLATE_CREATE_ENABLED', false),
        'auth_key' => env('MSG91_CAMPAIGNS_AUTH_KEY'),
        'control_url' => env('MSG91_CAMPAIGNS_CONTROL_URL', 'https://control.msg91.com'),
        'template_create_url' => env(
            'MSG91_CAMPAIGNS_TEMPLATE_CREATE_URL',
            'https://api.msg91.com'
        ),
        'webhook_secret' => env('MSG91_CAMPAIGNS_WEBHOOK_SECRET'),
        'template_stale_minutes' => (int) env('MSG91_CAMPAIGNS_TEMPLATE_STALE_MINUTES', 20),
        'sender_per_minute' => (int) env('MSG91_CAMPAIGNS_SENDER_PER_MINUTE', 15),
        'account_per_minute' => (int) env('MSG91_CAMPAIGNS_ACCOUNT_PER_MINUTE', 50),
        'max_attempts' => (int) env('MSG91_CAMPAIGNS_MAX_ATTEMPTS', 3),
        'connect_timeout' => (int) env('MSG91_CAMPAIGNS_CONNECT_TIMEOUT', 10),
        'timeout' => (int) env('MSG91_CAMPAIGNS_TIMEOUT', 30),
        // Read-only provider number listing; use the exact URL from MSG91 docs.
        'numbers_url' => env('MSG91_CAMPAIGNS_NUMBERS_URL', ''),
        'numbers_list_path' => env('MSG91_CAMPAIGNS_NUMBERS_LIST_PATH', 'data'),
        'numbers_number_field' => env('MSG91_CAMPAIGNS_NUMBERS_NUMBER_FIELD', 'integrated_number'),
        'numbers_status_field' => env('MSG91_CAMPAIGNS_NUMBERS_STATUS_FIELD', 'status'),
        'connected_states' => ['activated', 'connected'], // extend ONLY after verifying actual MSG91 response semantics
        'sender_verification_ttl_minutes' => 15,
    ],
    'whatscrm' => [
        'api_url'                   => env('WHATSCRM_API_URL'),
        'api_token'                 => env('WHATSCRM_API_TOKEN'),
        'booking_whatsapp_template' => env('WHATSCRM_BOOKING_WHATSAPP_TEMPLATE', 'extra_service_template'),
        'vendor_refund_template'    => env('WHATSCRM_VENDOR_REFUND_TEMPLATE', 'refund_vendor_notify_v2'),
        'vendor_refund_image_template' => env('WHATSCRM_VENDOR_REFUND_IMAGE_TEMPLATE', 'refund_vendor_notify_v2_img'),
    ],

    'operations_ride_alert' => [
        'enabled' => env('OPERATIONS_RIDE_ALERT_ENABLED', true),
        'template' => env('OPERATIONS_RIDE_ALERT_TEMPLATE', 'ride_alert_noti'),
        'api_url' => env(
            'OPERATIONS_WHATSAPP_API_URL',
            'https://web.airaccretion.com/api/v1/send_templet'
        ),
        'api_key' => env('OPERATIONS_WHATSAPP_API_KEY'),
        'token' => env('OPERATIONS_WHATSAPP_TOKEN'),
        'days_before' => 3,
        'crm_url' => env('CRM_PUBLIC_URL', env('APP_URL')),
        'queue' => env('OPERATIONS_RIDE_ALERT_QUEUE', 'default'),
        'max_age_hours' => (int) env('OPERATIONS_RIDE_ALERT_MAX_AGE_HOURS', 24),
        'connect_timeout' => (int) env('OPERATIONS_WHATSAPP_CONNECT_TIMEOUT', 10),
    ],

    'skyrack' => [
        'leads_api_url' => env('SKYRACK_LEADS_API_URL', 'https://call.skyrack.ai/api/v1/leads'),
        'leads_api_token' => env('SKYRACK_LEADS_API_TOKEN'),
        'enabled' => env('SKYRACK_LEADS_API_ENABLED', false),
        'timeout' => env('SKYRACK_LEADS_API_TIMEOUT', 10),
        'backfill_limit' => env('SKYRACK_LEADS_BACKFILL_LIMIT', 1000),
        'token' => env('SKYRACK_LEADS_API_TOKEN'),
    ],

    // ═══════════════════════════════════════════════════════════════════════
    // VOUCHER WHATSCRM ACCOUNT (SEPARATE)
    // Different business account with different credentials
    // ═══════════════════════════════════════════════════════════════════════
    'whatscrm_vouchers' => [
        'api_url'           => env('WHATSCRM_VOUCHERS_API_URL'),
        'api_token'         => env('WHATSCRM_VOUCHERS_API_TOKEN'),
        'business_id'       => env('WHATSCRM_VOUCHERS_BUSINESS_ID'),
        'whatsapp_phone_id' => env('WHATSCRM_VOUCHERS_WHATSAPP_PHONE_ID'),
        'app_id'            => env('WHATSCRM_VOUCHERS_APP_ID'),
    ],

     'vi_cpaas' => [
        'auth_url' => env('VI_CPAAS_AUTH_URL'),
        'report_url' => env('VI_CPAAS_REPORT_URL'),
        'username' => env('VI_CPAAS_USERNAME'),
        'password' => env('VI_CPAAS_PASSWORD'),
        'dni' => env('VI_CPAAS_DNI'),
        'campaign_id' => env('VI_CPAAS_CAMPAIGN_ID'),
        'timeout' => env('VI_CPAAS_TIMEOUT', 60),
    ],

    'email_leads' => [
    'host' => env('EMAIL_LEADS_IMAP_HOST'),
    'port' => env('EMAIL_LEADS_IMAP_PORT', 993),

    'encryption' => env(
        'EMAIL_LEADS_IMAP_ENCRYPTION',
        'ssl'
    ),

    'validate_cert' => env(
        'EMAIL_LEADS_IMAP_VALIDATE_CERT',
        true
    ),

    'username' => env(
        'EMAIL_LEADS_IMAP_USERNAME'
    ),

    'password' => env(
        'EMAIL_LEADS_IMAP_PASSWORD'
    ),

    'mailbox' => env(
        'EMAIL_LEADS_IMAP_MAILBOX',
        'INBOX'
    ),

    'allowed_sender' => env(
        'EMAIL_LEADS_ALLOWED_SENDER',
        ''
    ),

    'recipient' => env(
        'EMAIL_LEADS_RECIPIENT',
        'leads@accretionaviation.com'
    ),

    ],

    'website_catalog' => [

        'webhook_secret' =>
            env(
                'WEBSITE_CATALOG_WEBHOOK_SECRET'
            ),

        'notes_url' =>
            env(
                'WEBSITE_CATALOG_NOTES_URL'
            ),

        'catalog_url' =>
            env(
                'WEBSITE_CATALOG_DATA_URL'
            ),

        'notes_secret' =>
            env(
                'WEBSITE_CATALOG_NOTES_SECRET'
            ),

    ],

    'booking_bank' => [
    'account_name' => env('BOOKING_BANK_ACCOUNT_NAME'),
    'bank_name' => env('BOOKING_BANK_NAME'),
    'account_number' => env('BOOKING_BANK_ACCOUNT_NUMBER'),
    'ifsc' => env('BOOKING_BANK_IFSC'),
    'branch' => env('BOOKING_BANK_BRANCH'),
],

    'booking_payment' => [
        'link' => env('BOOKING_PAYMENT_LINK', 'https://www.accretionaviation.com/pay'),
    ],

    'booking_whatsapp' => [
        'enabled' => env('BOOKING_CONFIRMATION_WHATSAPP_ENABLED', true),
        'company_number' => env('BOOKING_CONFIRMATION_WHATSAPP_COMPANY_NUMBER', '+91 95753 40786'),
    ],

'google' => [

    'client_id' =>
        env(
            'GOOGLE_LOGIN_CLIENT_ID'
        ),

    'client_secret' =>
        env(
            'GOOGLE_LOGIN_CLIENT_SECRET'
        ),

    'redirect' =>
        env(
            'GOOGLE_LOGIN_REDIRECT_URI'
        ),
],

'google_chat' => [
    'space_labels' => json_decode((string) env('GOOGLE_CHAT_SPACE_LABELS', '{}'), true) ?: [],
    'queue_connection' => env('GOOGLE_CHAT_QUEUE_CONNECTION', 'google_chat'),
    'allowed_spaces' => array_values(array_filter(array_map('trim', explode(',', (string) env('GOOGLE_CHAT_ALLOWED_SPACES', ''))))),
    'integration_user' => env('GOOGLE_CHAT_INTEGRATION_USER'),
    'pubsub_audience' => env('GOOGLE_CHAT_PUBSUB_AUDIENCE'),
    'pubsub_service_account' => env('GOOGLE_CHAT_PUBSUB_SERVICE_ACCOUNT'),

    'enabled' =>
        env(
            'GOOGLE_CHAT_ENABLED',
            false
        ),

    'client_id' =>
        env(
            'GOOGLE_CHAT_CLIENT_ID'
        ),

    'client_secret' =>
        env(
            'GOOGLE_CHAT_CLIENT_SECRET'
        ),

    'refresh_token' =>
        env(
            'GOOGLE_CHAT_REFRESH_TOKEN'
        ),

    'redirect_uri' =>
        env(
            'GOOGLE_CHAT_REDIRECT_URI'
        ),

    'space_name' =>
        env(
            'GOOGLE_CHAT_SPACE_NAME'
        ),

    'pubsub_topic' =>
        env(
            'GOOGLE_CHAT_PUBSUB_TOPIC'
        ),

    'pubsub_webhook_secret' =>
        env(
            'GOOGLE_CHAT_PUBSUB_WEBHOOK_SECRET'
        ),

    'queue' =>
        env(
            'GOOGLE_CHAT_SYNC_QUEUE',
            'google-chat'
        ),
],

'google_drive_backup' => [

    /*
     * Backup-specific credentials are optional.
     *
     * If they are blank, reuse the existing
     * Google Drive OAuth credentials.
     */

    'client_id' =>
        env('GOOGLE_DRIVE_BACKUP_CLIENT_ID')
        ?: env('GOOGLE_DRIVE_CLIENT_ID'),

    'client_secret' =>
        env('GOOGLE_DRIVE_BACKUP_CLIENT_SECRET')
        ?: env('GOOGLE_DRIVE_CLIENT_SECRET'),

    'refresh_token' =>
        env('GOOGLE_DRIVE_BACKUP_REFRESH_TOKEN')
        ?: env('GOOGLE_DRIVE_REFRESH_TOKEN'),

    'api_key' =>
        env('GOOGLE_DRIVE_BACKUP_API_KEY')
        ?: env('GOOGLE_DRIVE_API_KEY'),

    /*
     * Separate Google Drive folders.
     */

    'db_folder_id' =>
        env(
            'GOOGLE_DRIVE_BACKUP_DB_FOLDER_ID'
        ),

    'code_folder_id' =>
        env(
            'GOOGLE_DRIVE_BACKUP_CODE_FOLDER_ID'
        ),

    // Business documents archive; falls back to the database folder when blank.
    'storage_folder_id' =>
        env(
            'GOOGLE_DRIVE_BACKUP_STORAGE_FOLDER_ID'
        ),

],

'n8n_attendance' => [
    'token' => env('N8N_ATTENDANCE_API_TOKEN'),
    'actor_user_id' => env('N8N_ATTENDANCE_ACTOR_USER_ID'),
],


];
