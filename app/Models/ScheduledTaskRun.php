<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ScheduledTaskRun extends Model
{
    public const STATUS_RUNNING = 'running';
    public const STATUS_SUCCESS = 'success';
    public const STATUS_FAILED = 'failed';
    public const STATUS_MISSED = 'missed';
    public const STATUS_SKIPPED = 'skipped';
    public const STATUS_UNKNOWN = 'unknown';

    /** Still running past its expected window; evidence of execution remains (mutex held). */
    public const STATUS_POTENTIALLY_STUCK = 'potentially_stuck';

    public const SKIP_FILTER = 'filter';
    public const SKIP_OVERLAP = 'overlap';

    public const CORRELATION_FOREGROUND = 'foreground';
    public const CORRELATION_ENVIRONMENT = 'environment';
    public const CORRELATION_INFERRED = 'inferred_single_run';

    public const TERMINAL_STATUSES = [
        self::STATUS_SUCCESS,
        self::STATUS_FAILED,
        self::STATUS_MISSED,
        self::STATUS_SKIPPED,
        self::STATUS_UNKNOWN,
    ];

    protected $fillable = [
        'run_uuid',
        'task_key',
        'command',
        'task_summary',
        'scheduled_at',
        'started_at',
        'finished_at',
        'status',
        'exit_code',
        'duration_ms',
        'error_type',
        'error_message',
        'hostname',
        'process_id',
        'correlation',
        'metadata',
    ];

    protected $casts = [
        'scheduled_at' => 'datetime',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'exit_code' => 'integer',
        'duration_ms' => 'integer',
        'process_id' => 'integer',
        'metadata' => 'array',
    ];

    public function scopeFailed($query)
    {
        return $query->where('status', self::STATUS_FAILED);
    }

    public function scopeRunning($query)
    {
        return $query->whereIn('status', [self::STATUS_RUNNING, self::STATUS_POTENTIALLY_STUCK]);
    }

    public function scopeSuccessful($query)
    {
        return $query->where('status', self::STATUS_SUCCESS);
    }
}
