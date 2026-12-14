<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AutomationDailyAggregate extends Model
{
    protected $fillable = [
        'metric_date',
        'component_type',
        'component_key',
        'component_name',
        'attempts',
        'unique_completed',
        'retry_attempts',
        'terminal_failures',
        'business_failures',
        'succeeded',
        'failed',
        'missed',
        'skipped',
        'aggregated_at',
    ];

    protected $casts = [
        'metric_date' => 'date',
        'attempts' => 'integer',
        'unique_completed' => 'integer',
        'retry_attempts' => 'integer',
        'terminal_failures' => 'integer',
        'business_failures' => 'integer',
        'succeeded' => 'integer',
        'failed' => 'integer',
        'missed' => 'integer',
        'skipped' => 'integer',
        'aggregated_at' => 'datetime',
    ];
}
