<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AutomationIncident extends Model
{
    public const STATUS_OPEN = 'open';
    public const STATUS_RECOVERED = 'recovered';
    public const STATUS_RESOLVED = 'resolved';

    public const SEVERITY_WARNING = 'warning';
    public const SEVERITY_CRITICAL = 'critical';

    public const TYPE_SCHEDULER = 'scheduler';
    public const TYPE_QUEUE = 'queue';
    public const TYPE_WORKER = 'worker';
    public const TYPE_PROVIDER = 'provider';
    public const TYPE_APPLICATION = 'application';
    public const TYPE_MONITORING = 'monitoring';

    public const COMPONENT_TYPES = [
        self::TYPE_SCHEDULER,
        self::TYPE_QUEUE,
        self::TYPE_WORKER,
        self::TYPE_PROVIDER,
        self::TYPE_APPLICATION,
        self::TYPE_MONITORING,
    ];

    protected $fillable = [
        'incident_uuid',
        'component_type',
        'component_key',
        'component_name',
        'error_type',
        'fingerprint',
        'active_fingerprint',
        'status',
        'severity',
        'first_failed_at',
        'last_failed_at',
        'failure_count',
        'last_error',
        'recovered_at',
        'recovery_type',
        'resolved_at',
        'resolved_by',
        'resolution_reason',
        'metadata',
    ];

    protected $casts = [
        'first_failed_at' => 'datetime',
        'last_failed_at' => 'datetime',
        'recovered_at' => 'datetime',
        'resolved_at' => 'datetime',
        'failure_count' => 'integer',
        'metadata' => 'array',
    ];

    public function scopeOpen($query)
    {
        return $query->where('status', self::STATUS_OPEN);
    }

    public function scopeRecovered($query)
    {
        return $query->where('status', self::STATUS_RECOVERED);
    }

    public function scopeCritical($query)
    {
        return $query->where('severity', self::SEVERITY_CRITICAL);
    }
}
