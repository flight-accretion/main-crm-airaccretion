<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Automation & Queue Health Monitoring
    |--------------------------------------------------------------------------
    |
    | Monitoring is observational. It never retries, kills, deletes or replays
    | CRM work. Every write is wrapped so that a monitoring failure (including
    | missing tables during a deployment) cannot interrupt CRM processing.
    |
    */

    'enabled' => filter_var(env('AUTOMATION_MONITORING_ENABLED', true), FILTER_VALIDATE_BOOLEAN),

    'timezone' => 'Asia/Kolkata',

    /*
     * Queues that must have a live worker. Keys are queue connection names
     * from config/queue.php. Connections that share the same physical storage
     * (database driver, same DB connection and table) are deduplicated by
     * storage, so a worker started as `queue:work --queue=google-chat` on the
     * `database` connection covers `google_chat/google-chat` as well.
     */
    'queues' => [
        env('AUTOMATION_DEFAULT_CONNECTION', 'database') => ['default'],
        'google_chat' => ['google-chat'],
    ],

    'required_worker_queues' => [
        env('AUTOMATION_DEFAULT_CONNECTION', 'database') => ['default'],
        'google_chat' => ['google-chat'],
    ],

    'worker_heartbeat_interval_seconds' => 30,

    // Idle workers write a heartbeat every Looping iteration (throttled). A
    // worker with no heartbeat for this long, while idle, is unresponsive.
    'worker_stale_after_seconds' => (int) env('AUTOMATION_WORKER_STALE_SECONDS', 180),

    // Extra grace beyond a running job's timeout before a busy worker is
    // treated as unresponsive (a healthy long job never heartbeats mid-job).
    'worker_job_grace_seconds' => 120,

    // Production workers exit on purpose (--max-jobs / --max-time /
    // queue:restart / memory limit) and are restarted by the process
    // manager. For this long after such a planned exit, a queue without a
    // live worker is not reported as unavailable (and is not "recovered").
    'worker_restart_grace_seconds' => (int) env('AUTOMATION_WORKER_RESTART_GRACE_SECONDS', 120),

    // Used only when neither the job nor the worker exposes a timeout.
    'default_job_timeout_seconds' => 60,

    'snapshot_interval_minutes' => 5,

    // Snapshot older than this is reported as stale on the dashboard.
    'snapshot_stale_after_minutes' => 15,

    // Scheduled runs still "running" after this are checked for evidence.
    'scheduler_execution_stale_minutes' => 180,

    // A due scheduled occurrence without any record after this grace is missed.
    'scheduler_missed_grace_minutes' => 10,

    // Missed detection never looks further back than this.
    'scheduler_missed_lookback_hours' => 24,

    // Scheduler tick (crm:scheduler-heartbeat) older than this = scheduler down.
    'scheduler_heartbeat_stale_minutes' => 10,

    /*
    |--------------------------------------------------------------------------
    | Provider circuit breaker
    |--------------------------------------------------------------------------
    |
    | Persistent (database) protection for external AI providers. Scope is a
    | single provider + model profile + model, so one broken profile never
    | blocks another provider or another profile.
    |
    | DISABLED BY DEFAULT (approved scope, 2026-12-10): with enforcement off,
    | every provider call is sent exactly as before this feature existed.
    | Provider failures and recoveries are still recorded as monitoring
    | incidents. Enforcement turns on only when the environment explicitly
    | sets AUTOMATION_CIRCUIT_BREAKER_ENABLED=true (true/1/on/yes); any other
    | value, or no value, keeps it off. Requires separate business approval.
    |
    */
    'circuit_breaker' => [
        'enabled' => filter_var(env('AUTOMATION_CIRCUIT_BREAKER_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

        // Consecutive failures before the circuit opens, per category group.
        'permanent_failure_threshold' => 2,
        'transient_failure_threshold' => 5,

        // How long a circuit stays open before a single probe is allowed.
        'open_seconds' => [
            'authentication_failed' => 21600,
            'billing_required' => 3600,
            'permission_denied' => 3600,
            'resource_not_found' => 21600,
            'rate_limit' => 60,
            'provider_unavailable' => 120,
            'connection_failure' => 120,
            'execution_timeout' => 120,
        ],

        // A probe that does not report back within this window is abandoned.
        'probe_timeout_seconds' => 180,
    ],

    /*
    |--------------------------------------------------------------------------
    | Retention (proposed defaults — NOT yet approved)
    |--------------------------------------------------------------------------
    |
    | Destructive cleanup is disabled until retention is approved. The prune
    | command always aggregates days first and supports --dry-run. Open
    | incidents, running executions and live workers are never deleted.
    |
    */
    'retention' => [
        'cleanup_enabled' => filter_var(env('AUTOMATION_RETENTION_CLEANUP_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'execution_days' => 90,
        'snapshot_days' => 365,
        'incident_days' => 365,
        'stopped_worker_days' => 30,
        'batch_size' => 1000,
    ],

    'dashboard' => [
        'per_page' => 25,
        'max_range_days' => 400,
    ],

];
