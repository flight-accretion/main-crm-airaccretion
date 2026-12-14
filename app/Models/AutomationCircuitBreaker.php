<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AutomationCircuitBreaker extends Model
{
    public const STATE_CLOSED = 'closed';
    public const STATE_OPEN = 'open';
    public const STATE_HALF_OPEN = 'half_open';

    protected $fillable = [
        'scope_key',
        'provider',
        'operation',
        'scope_label',
        'state',
        'failure_category',
        'consecutive_failures',
        'opened_at',
        'open_until',
        'last_failure_at',
        'last_success_at',
        'probe_token',
        'probe_started_at',
        'config_fingerprint',
        'last_error',
        'metadata',
    ];

    protected $casts = [
        'consecutive_failures' => 'integer',
        'opened_at' => 'datetime',
        'open_until' => 'datetime',
        'last_failure_at' => 'datetime',
        'last_success_at' => 'datetime',
        'probe_started_at' => 'datetime',
        'metadata' => 'array',
    ];
}
