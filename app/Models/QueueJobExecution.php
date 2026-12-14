<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class QueueJobExecution extends Model
{
    public const STATUS_PROCESSING = 'processing';

    /** The attempt threw and Laravel will release the job for another automatic attempt. */
    public const STATUS_RETRYING = 'retrying';
    public const STATUS_COMPLETED = 'completed';

    /** Terminal: the job was marked failed (retries exhausted or non-retryable). */
    public const STATUS_FAILED = 'failed';

    /** The job released itself (manual release; consumes an attempt). */
    public const STATUS_RELEASED = 'released';
    public const STATUS_SKIPPED = 'skipped';

    /** The worker stopped/timed out mid-attempt; outcome of this attempt is unknown. */
    public const STATUS_ABANDONED = 'abandoned';
    public const STATUS_UNKNOWN = 'unknown';

    public const BUSINESS_SUCCEEDED = 'succeeded';
    public const BUSINESS_FAILED = 'failed';

    protected $fillable = [
        'execution_uuid',
        'dedupe_key',
        'job_uuid',
        'job_id',
        'correlation_id',
        'job_class',
        'component_key',
        'connection',
        'queue',
        'attempt',
        'max_attempts',
        'retry_cycle',
        'is_manual_retry',
        'timeout_seconds',
        'status',
        'business_status',
        'business_error_type',
        'queued_at',
        'started_at',
        'finished_at',
        'next_retry_at',
        'superseded_at',
        'duration_ms',
        'error_type',
        'error_message',
        'hostname',
        'worker_key',
        'metadata',
    ];

    protected $casts = [
        'attempt' => 'integer',
        'max_attempts' => 'integer',
        'retry_cycle' => 'integer',
        'is_manual_retry' => 'boolean',
        'timeout_seconds' => 'integer',
        'queued_at' => 'datetime',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'next_retry_at' => 'datetime',
        'superseded_at' => 'datetime',
        'duration_ms' => 'integer',
        'metadata' => 'array',
    ];

    public function scopeFailed($query)
    {
        return $query->where('status', self::STATUS_FAILED);
    }

    /** Attempts that are waiting for a further automatic attempt right now. */
    public function scopeRetrying($query)
    {
        return $query->whereIn('status', [self::STATUS_RETRYING, self::STATUS_RELEASED])
            ->whereNull('superseded_at');
    }

    public function scopeCompleted($query)
    {
        return $query->where('status', self::STATUS_COMPLETED);
    }
}
