<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomerPaymentReversal extends Model
{
    public $incrementing = false;
    protected $keyType = 'string';
    public $timestamps = false;
    protected $guarded = [];
    protected $casts = ['amount' => 'decimal:2', 'created_at' => 'datetime', 'context' => 'array'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Payment reversals are immutable.'));
        static::deleting(fn () => throw new \LogicException('Payment reversals must be retained.'));
    }
}
