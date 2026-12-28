<?php

/*
 * Direct Meta WhatsApp Cloud API: native catalog messages for the Sales
 * channel only. Normal text, media and template messages stay on WhatCRM, and
 * Operations WhatsApp never uses this.
 *
 * Every capability is off by default. Messaging credentials are separate from
 * the read-only catalog sync token (config/meta_catalog.php) and from the
 * internal sales-update sender (services.meta_whatsapp).
 */
return [

    'waba_id' => env('META_WHATSAPP_WABA_ID'),
    'sales_phone_number_id' => env('META_WHATSAPP_SALES_PHONE_NUMBER_ID'),
    'access_token' => env('META_WHATSAPP_ACCESS_TOKEN'),

    // Webhook (status callbacks). Disabled until approved; enabling it here
    // never changes a live Meta subscription.
    'app_secret' => env('META_WHATSAPP_APP_SECRET'),
    'webhook_verify_token' => env('META_WHATSAPP_WEBHOOK_VERIFY_TOKEN'),
    'webhook_enabled' => env('META_WHATSAPP_WEBHOOK_ENABLED', false),
    // Inbound customer messages keep arriving through WhatCRM. Ingesting them
    // from Meta as well is off until wamid parity with WhatCRM is verified.
    'webhook_inbound_enabled' => env('META_WHATSAPP_WEBHOOK_INBOUND_ENABLED', false),

    'graph_api_version' => env('META_WHATSAPP_GRAPH_API_VERSION', env('META_GRAPH_API_VERSION', 'v27.0')),
    'graph_base_url' => env('META_GRAPH_BASE_URL', 'https://graph.facebook.com'),
    'timeout_seconds' => (int) env('META_WHATSAPP_TIMEOUT', 10),

    'catalog' => [
        // Recommendations per message (Meta allows up to 30 items).
        'max_items' => (int) env('META_CATALOG_SEND_MAX_ITEMS', 5),
        // Candidates offered to the AI per reply (bounded token use).
        'max_candidates' => (int) env('META_CATALOG_SEND_MAX_CANDIDATES', 8),
        // The same set is not sent again within this window unless asked.
        'resend_cooldown_hours' => (int) env('META_CATALOG_SEND_COOLDOWN_HOURS', 24),
        // An explicit customer request ("send again") may bypass the cooldown,
        // but never within this gap for the same set, and only N times a day.
        'explicit_resend_min_minutes' => (int) env('META_CATALOG_EXPLICIT_RESEND_MIN_MINUTES', 1),
        'explicit_resend_max_per_day' => (int) env('META_CATALOG_EXPLICIT_RESEND_MAX_PER_DAY', 3),
        'list_header' => env('META_CATALOG_SEND_LIST_HEADER', 'Recommended options'),
        'section_title' => env('META_CATALOG_SEND_SECTION_TITLE', 'Recommended'),
    ],
];
