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

    /**
     * T-064: a Super Admin "Delete Payment" is stored in this same ledger with
     * context.action = deletion. Rows without the marker (every historical row)
     * are reversals. Both kinds exclude the installment from effective totals.
     */
    public const ACTION_DELETION = 'deletion';

    public function isDeletion(): bool
    {
        return ($this->context['action'] ?? null) === self::ACTION_DELETION;
    }

    public function actor()
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Payment reversals are immutable.'));
        static::deleting(fn () => throw new \LogicException('Payment reversals must be retained.'));
    }
}
