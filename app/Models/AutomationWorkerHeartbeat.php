<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AutomationWorkerHeartbeat extends Model
{
    public const STATUS_RUNNING = 'running';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_STOPPED = 'stopped';

    /** No heartbeat within the allowed window; the process may have been killed. */
    public const STATUS_UNRESPONSIVE = 'unresponsive';

    public const LIVE_STATUSES = [self::STATUS_RUNNING, self::STATUS_PROCESSING];

    protected $fillable = [
        'worker_key',
        'connection',
        'queue',
        'hostname',
        'process_id',
        'timeout_seconds',
        'max_tries',
        'status',
        'started_at',
        'last_seen_at',
        'stopped_at',
        'stale_detected_at',
        'current_job_uuid',
        'current_job_class',
        'current_job_started_at',
        'metadata',
    ];

    protected $casts = [
        'process_id' => 'integer',
        'timeout_seconds' => 'integer',
        'max_tries' => 'integer',
        'started_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'stopped_at' => 'datetime',
        'stale_detected_at' => 'datetime',
        'current_job_started_at' => 'datetime',
        'metadata' => 'array',
    ];

    public function queueNames(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $this->queue))));
    }
}
