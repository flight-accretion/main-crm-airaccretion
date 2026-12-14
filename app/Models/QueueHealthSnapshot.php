<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class QueueHealthSnapshot extends Model
{
    protected $fillable = [
        'connection',
        'queue',
        'storage_key',
        'available',
        'pending_count',
        'processing_count',
        'expired_reservation_count',
        'delayed_count',
        'retrying_count',
        'failed_count',
        'oldest_pending_seconds',
        'captured_at',
        'metadata',
    ];

    protected $casts = [
        'available' => 'boolean',
        'pending_count' => 'integer',
        'processing_count' => 'integer',
        'expired_reservation_count' => 'integer',
        'delayed_count' => 'integer',
        'retrying_count' => 'integer',
        'failed_count' => 'integer',
        'oldest_pending_seconds' => 'integer',
        'captured_at' => 'datetime',
        'metadata' => 'array',
    ];

    public function scopeForQueue($query, string $connection, string $queue)
    {
        return $query->where('connection', $connection)->where('queue', $queue);
    }
}
