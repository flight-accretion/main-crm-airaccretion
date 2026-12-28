<?php

/*
 * WhatsApp AI website knowledge from the n8n collector (Google Drive staging).
 * Every capability has its own flag and all are disabled by default. With all
 * flags off the Sales WhatsApp AI input is exactly what it was before.
 * See docs/whatsapp-ai-knowledge-architecture.md.
 */
return [

    'drive' => [
        // Dedicated read-only OAuth credentials (drive.readonly). The Google
        // Drive backup credentials are never used for knowledge.
        'client_id' => env('GOOGLE_DRIVE_KNOWLEDGE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_DRIVE_KNOWLEDGE_CLIENT_SECRET'),
        'refresh_token' => env('GOOGLE_DRIVE_KNOWLEDGE_REFRESH_TOKEN'),
        'folder_id' => env('GOOGLE_DRIVE_KNOWLEDGE_FOLDER_ID'),

        // Background import of new/changed n8n documents (ai:sync-drive-knowledge).
        'sync_enabled' => env('AI_KNOWLEDGE_DRIVE_SYNC_ENABLED', false),
        // Imported Drive knowledge may reach the AI (together with retrieval.enabled).
        // Independent of sync: knowledge can be imported and reviewed first.
        'consumption_enabled' => env('AI_KNOWLEDGE_DRIVE_CONSUMPTION_ENABLED', false),
        'poll_minutes' => (int) env('AI_KNOWLEDGE_DRIVE_POLL_MINUTES', 15),

        'timeout_seconds' => (int) env('AI_KNOWLEDGE_DRIVE_TIMEOUT', 20),
        'max_file_bytes' => (int) env('AI_KNOWLEDGE_DRIVE_MAX_FILE_BYTES', 2 * 1024 * 1024),
        'max_files_per_run' => (int) env('AI_KNOWLEDGE_DRIVE_MAX_FILES_PER_RUN', 500),
        'retries' => (int) env('AI_KNOWLEDGE_DRIVE_RETRIES', 3),
    ],

    // Freshness of stable website knowledge, per source, from verified
    // collector evidence (document fetched_at with a matching source hash, or a
    // per-page run-report entry). Never from import time or Drive modifiedTime.
    // Pricing, availability and booking never rely on this allowance.
    'freshness' => [
        'target_days' => (int) env('AI_KNOWLEDGE_DRIVE_TARGET_DAYS', 15),
        'max_age_days' => (int) env('AI_KNOWLEDGE_DRIVE_MAX_AGE_DAYS', 21),
    ],

    // A complete replacement may retire at most this share of a source's
    // active items in one sync; above it the source is held for review.
    'retire_guard_percent' => (int) env('AI_KNOWLEDGE_RETIRE_GUARD_PERCENT', 50),

    // Runtime use of imported Drive knowledge by the Sales WhatsApp AI.
    'retrieval' => [
        'enabled' => env('AI_KNOWLEDGE_RETRIEVAL_ENABLED', false),
        'max_items' => (int) env('AI_KNOWLEDGE_RETRIEVAL_MAX_ITEMS', 8),
        'max_chars' => (int) env('AI_KNOWLEDGE_RETRIEVAL_MAX_CHARS', 3000),
        'candidate_limit' => (int) env('AI_KNOWLEDGE_RETRIEVAL_CANDIDATE_LIMIT', 200),
    ],

    // Website Catalog API index used for deterministic mapping during sync.
    'website_index' => [
        'limit_per_type' => (int) env('AI_KNOWLEDGE_WEBSITE_INDEX_LIMIT_PER_TYPE', 50),
    ],
];
