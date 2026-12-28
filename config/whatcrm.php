<?php

return [

    'token' => env('WHATCRM_WEBHOOK_TOKEN'),

    'legacy_lead_api_enabled' =>
        env('WHATCRM_LEGACY_LEAD_API_ENABLED', true),

    'send_message_url' => env(
        'WHATCRM_SEND_MESSAGE_URL',
        'https://web.airaccretion.com/api/v1/send-message'
    ),

    'send_message_token' =>
        env('WHATCRM_SEND_MESSAGE_TOKEN'),

    'template_message_url' => env(
        'WHATCRM_TEMPLATE_MESSAGE_URL',
        env('WHATSCRM_API_URL')
    ),

    'template_message_token' => env(
        'WHATCRM_TEMPLATE_MESSAGE_TOKEN',
        env('WHATSCRM_API_TOKEN')
    ),

    'assignment_customer_message_enabled' =>
        env(
            'WHATCRM_ASSIGNMENT_CUSTOMER_MESSAGE_ENABLED',
            env('APP_ENV') !== 'testing'
        ),

    'assignment_customer_template' =>
        env(
            'WHATCRM_ASSIGNMENT_CUSTOMER_TEMPLATE',
            'lead_qualified'
        ),

    'default_country_code' =>
        env('WHATCRM_DEFAULT_COUNTRY_CODE', '91'),

    'assignment_webhook' =>
        env('WHATCRM_N8N_ASSIGNMENT_WEBHOOK'),

    'ai_queue_connection' =>
        env('WHATCRM_AI_QUEUE_CONNECTION', 'database'),

    'ai_queue' =>
        env('WHATCRM_AI_QUEUE', 'whatsapp-ai'),

    // The scheduler (whatsapp:process-ai-replies) sends AI replies. Enable only
    // when a dedicated whatsapp-ai queue worker runs, or jobs pile up unused.
    'ai_auto_dispatch' =>
        env('WHATCRM_AI_AUTO_DISPATCH', false),

    'ai_processing_stale_minutes' =>
        (int) env('WHATCRM_AI_PROCESSING_STALE_MINUTES', 30),

    'ai_process_limit' =>
        (int) env('WHATCRM_AI_PROCESS_LIMIT', 5),

    'ai_scheduler_watch_seconds' =>
        (float) env('WHATCRM_AI_SCHEDULER_WATCH_SECONDS', 0),

    'ai_scheduler_sleep_seconds' =>
        (float) env('WHATCRM_AI_SCHEDULER_SLEEP_SECONDS', 2),

    'ai_reply_max_age_minutes' =>
        (int) env('WHATCRM_AI_REPLY_MAX_AGE_MINUTES', 30),

    // Inactivity rule for AI-owned pre-lead conversations. The clock runs from
    // the latest meaningful customer message; AI output never resets it.
    'ai_inactivity_handoff_minutes' =>
        (int) env('WHATCRM_AI_INACTIVITY_HANDOFF_MINUTES', 10),

    // Technical default (no business value was supplied): one contextual AI
    // follow-up after 5 minutes of customer silence, before the handoff.
    'ai_inactivity_followup_minutes' =>
        (int) env('WHATCRM_AI_INACTIVITY_FOLLOWUP_MINUTES', 5),

    'ai_inactivity_followup_enabled' =>
        env('WHATCRM_AI_INACTIVITY_FOLLOWUP_ENABLED', true),

    // Legacy AI-owned conversations that still carry an old human_handoff_at
    // (from before re-entry cleared it) are included in the inactivity
    // handoff only when the customer wrote after that old handoff AND within
    // this window, so dormant historical conversations are never mass handed off.
    'ai_inactivity_legacy_window_hours' =>
        (int) env('WHATCRM_AI_INACTIVITY_LEGACY_WINDOW_HOURS', 24),

    // Deterministic reply guard limits (WhatsAppAiReplyGuardService).
    'ai_reply_max_chars' =>
        (int) env('WHATCRM_AI_REPLY_MAX_CHARS', 1500),

    // Website knowledge synchronization (ai:sync-website-knowledge). The
    // scheduler runs hourly and processes only products that are due, so every
    // product is refreshed about once a day, failures retry within the hour and
    // catalogues larger than one batch are never starved.
    'ai_knowledge_sync_enabled' =>
        env('WHATCRM_AI_KNOWLEDGE_SYNC_ENABLED', true),

    'ai_knowledge_refresh_hours' =>
        (int) env('WHATCRM_AI_KNOWLEDGE_REFRESH_HOURS', 23),

    // Runtime control independent of synchronization: false = published
    // knowledge is not used by replies (live Website API notes are used).
    'ai_knowledge_consumption_enabled' =>
        env('WHATCRM_AI_KNOWLEDGE_CONSUMPTION_ENABLED', true),

    // Weekly sales-technique learning (ai:learn-sales-techniques). Disabled by
    // default until owner release approval (outcome rules: verified CRM
    // business outcomes, see WhatsAppAiSalesLearningService::learningOutcome).
    'ai_sales_learning_enabled' =>
        env('WHATCRM_AI_SALES_LEARNING_ENABLED', false),

    // Customer opt-out for the Sales WhatsApp AI (WhatsAppOptOutService).
    // Disabled by default. The D1-D5 values below are the RECOMMENDED policy
    // awaiting owner confirmation; change them only on the owner's decision.
    'ai_opt_out_enabled' =>
        env('WHATSAPP_AI_OPT_OUT_ENABLED', false),

    'opt_out_policy' => [
        // D1: booking, payment, voucher, refund and service updates stay allowed.
        'transactional_allowed' => env('WHATSAPP_OPT_OUT_D1_TRANSACTIONAL_ALLOWED', true),
        // D2: one opt-out confirmation message.
        'send_confirmation' => env('WHATSAPP_OPT_OUT_D2_SEND_CONFIRMATION', true),
        // D3: no customer-facing assignment message (internal assignment unchanged).
        'suppress_assignment_notice' => env('WHATSAPP_OPT_OUT_D3_SUPPRESS_ASSIGNMENT_NOTICE', true),
        // D4: no review requests (exposed as a check; Review AI not modified).
        'suppress_review_requests' => env('WHATSAPP_OPT_OUT_D4_SUPPRESS_REVIEW_REQUESTS', true),
        // D5: restoration only by authorised staff with a recorded consent note.
        'restore_requires_staff_consent' => env('WHATSAPP_OPT_OUT_D5_STAFF_CONSENT', true),
    ],

    'ai_sales_learning_max_conversations' =>
        (int) env('WHATCRM_AI_SALES_LEARNING_MAX_CONVERSATIONS', 20),

    'ai_sales_learning_max_active' =>
        (int) env('WHATCRM_AI_SALES_LEARNING_MAX_ACTIVE', 40),

    // Successful outcomes for learning are derived from the CRM effective
    // business status and effective APPROVED payments (see
    // WhatsAppAiSalesLearningService::learningOutcome); no status-ID list here.

    // Published website knowledge older than this is not presented as current.
    'ai_knowledge_max_age_hours' =>
        (int) env('WHATCRM_AI_KNOWLEDGE_MAX_AGE_HOURS', 72),

    // WhatsApp-only AI request limits (token optimisation). Output caps are
    // sent as max_output_tokens to providers that support it; a truncated
    // (incomplete) response is never sent and the chat goes to a human.
    'ai_max_output_tokens' => [
        'reply' => (int) env('WHATCRM_AI_MAX_OUTPUT_TOKENS_REPLY', 2000),
        'followup' => (int) env('WHATCRM_AI_MAX_OUTPUT_TOKENS_FOLLOWUP', 800),
        'learning' => (int) env('WHATCRM_AI_MAX_OUTPUT_TOKENS_LEARNING', 1200),
    ],

    'ai_context_max_messages' =>
        (int) env('WHATCRM_AI_CONTEXT_MAX_MESSAGES', 30),

    'ai_context_max_chars' =>
        (int) env('WHATCRM_AI_CONTEXT_MAX_CHARS', 8000),

    // Business prompt: the Agent Prompt saved in Admin > AI Agents (keep this
    // empty). A full versioned prompt (sales-assistant-2026.12-v1 / -v2)
    // replaces it only as an emergency rollback.
    'ai_sales_prompt_version' =>
        env('WHATSAPP_AI_SALES_PROMPT_VERSION'),

    // Code-owned CRM safeguards appended once to the Admin business prompt
    // (App\Services\WhatsApp\WhatsAppAiSalesPrompt). 'legacy' = rollback to
    // the earlier rules only; 'sales-safeguards-2026.12-v2' = without the
    // budget / availability / specific-ending lines (findings E, F, G).
    'ai_sales_safeguards_version' =>
        env('WHATSAPP_AI_SALES_SAFEGUARDS_VERSION', 'sales-safeguards-2026.12-v3'),

    // Off by default; approved for local acceptance only (2026-12-26).
    // A reply rejected only for implying date/time availability gets one
    // bounded rewrite; if that also fails, a fixed safe reply is sent instead
    // of silently handing off. Other guard rejections keep the handoff.
    'ai_guard_correction_enabled' =>
        env('WHATSAPP_AI_GUARD_CORRECTION_ENABLED', false),

    // Off by default; approved for local acceptance only (2026-12-26).
    // One closing acknowledgement to the customer when a conversation is
    // handed to a person (urgent cases: handoff first, then a fixed text).
    // Never after an uncertain delivery, never after a human replied.
    'ai_handoff_ack_enabled' =>
        env('WHATSAPP_AI_HANDOFF_ACK_ENABLED', false),

    'openai_responses_url' =>
        env(
            'WHATCRM_OPENAI_RESPONSES_URL',
            'https://api.openai.com/v1/responses'
        ),

    'pricing_sheet_csv_url' =>
        env('WHATCRM_PRICING_SHEET_CSV_URL'),

    'pricing_sheet_id' =>
        env(
            'WHATCRM_PRICING_SHEET_ID',
            '1Hx1yLloKA-duKC0AKi2V1hzNsr1BHDpB3RNdr3LOVns'
        ),

    'pricing_sheet_gid' =>
        env('WHATCRM_PRICING_SHEET_GID', '0'),

    'pricing_sheet_cache_ttl' =>
        (int) env('WHATCRM_PRICING_SHEET_CACHE_TTL', 86400),

    'pricing_sheet_max_rows' =>
        (int) env('WHATCRM_PRICING_SHEET_MAX_ROWS', 100),

    'availability_data' =>
        env('WHATCRM_AVAILABILITY_DATA'),

    'approved_selling_facts' =>
        array_filter(
            array_map(
                'trim',
                explode('|', env('WHATCRM_APPROVED_SELLING_FACTS', ''))
            )
        ),

    'product_links' =>
        json_decode(
            env('WHATCRM_PRODUCT_LINKS_JSON', '[]'),
            true
        ) ?: [],

    'timeout' => 10,

    // Sales WhatsApp AI request timeout in seconds (5-60). Lead Scoring and
    // Review AI keep 'timeout' above. 10 s timed out on 2 of 72 local calls.
    'ai_sales_timeout' => (int) env('WHATSAPP_AI_SALES_TIMEOUT', 20),

    // Converts Markdown in Sales AI replies (**bold**, headings, links) to
    // WhatsApp formatting. Approved 2026-12-26; set false to roll back.
    'ai_reply_formatting_enabled' => (bool) env('WHATSAPP_AI_REPLY_FORMATTING_ENABLED', true),

    // Finding G: removes a generic closing sentence ("Let me know if you need
    // anything else") from Sales AI replies. Never adds text. False = rollback.
    'ai_generic_ending_filter_enabled' => (bool) env('WHATSAPP_AI_GENERIC_ENDING_FILTER_ENABLED', true),

    'booking_confirmation_template' =>
    env(
        'WHATCRM_BOOKING_CONFIRMATION_TEMPLATE',
        'booking_confirmation'
    ),

'booking_confirmation_language' =>
    env(
        'WHATCRM_BOOKING_CONFIRMATION_LANGUAGE',
        'en'
    ),

];
