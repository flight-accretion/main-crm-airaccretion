<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Registry of the scheduled commands actually registered in app/Console/Kernel.php. */
class AutomationScheduledTask extends Model
{
    protected $fillable = [
        'task_key',
        'command',
        'summary',
        'expression',
        'timezone',
        'run_in_background',
        'without_overlapping',
        'mutex_expires_minutes',
        'has_filters',
        'first_seen_at',
        'last_seen_at',
        'next_due_at',
        'checked_until',
        'metadata',
    ];

    protected $casts = [
        'run_in_background' => 'boolean',
        'without_overlapping' => 'boolean',
        'mutex_expires_minutes' => 'integer',
        'has_filters' => 'boolean',
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'next_due_at' => 'datetime',
        'checked_until' => 'datetime',
        'metadata' => 'array',
    ];
}
