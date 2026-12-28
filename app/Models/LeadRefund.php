<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class LeadRefund extends Model
{
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'lead_followup_id',
        'original_amount',
        'refund_amount',
        'refund_type',
        'refund_date',
        'refund_reason',
        'refund_proof',
        'status',
        'refund_invoice_id',
        'remarks',
        'approval_status',
        'approval_decided_by',
        'approval_decided_at',
        'approval_note',
    ];

    protected static function booted(): void
    {
        static::creating(fn (self $refund) => \App\Support\RefundApproval::markPendingOnCreate($refund));
    }

    /**
     * Customer refunds that reduce the shared Sales Amount: approved or
     * effectively paid (same criterion as Owner rule E):
     * - status 2 (refunded / completed), or
     * - status 0/1 with an approved decision, where approval is tracked.
     * Pending, rejected and unapproved refunds do not reduce it; status 1
     * alone only records that refund details were saved. Refunds linked to a
     * cancellation settlement are never added on top of its charge (the
     * settlement charge replaces the booking basis).
     */
    public function scopeDeductibleFromSalesAmount(Builder $query): Builder
    {
        $hasApproval = \App\Support\RefundApproval::available($query->getModel()->getTable());

        return $query->where(function (Builder $refunds) use ($hasApproval) {
            $refunds->where('status', 2);

            if ($hasApproval) {
                $refunds->orWhere(function (Builder $approved) {
                    $approved->whereIn('status', [0, 1])
                        ->where('approval_status', \App\Support\RefundApproval::APPROVED);
                });
            }
        });
    }

    protected $casts = [
        'id' => 'string',
        'lead_followup_id' => 'string',
        'original_amount' => 'decimal:2',
        'refund_amount' => 'decimal:2',
        'refund_date' => 'datetime',
        'refund_invoice_id' => 'string',
        'remarks' => 'string',
        'approval_decided_at' => 'datetime',
    ];
    /**
     * Get the lead follow-up associated with the refund.
     */
    public function leadFollowup(): BelongsTo
    {
        return $this->belongsTo(LeadFollowup::class, 'lead_followup_id');
    }

    /**
     * Get the original voucher through leadFollowup
     */
    public function voucher()
    {
        return $this->hasOneThrough(
            Voucher::class,
            LeadFollowup::class,
            'id',
            'lead_id',
            'lead_followup_id',
            'lead_id'
        );
    }

    /**
     * Get the original invoice through voucher
     */
    public function originalInvoice()
    {
        return $this->hasOneThrough(
            Invoice::class,
            LeadFollowup::class,
            'id',
            'voucher_id',
            'lead_followup_id',
            'lead_id'
        )->whereHas('voucher', function($query) {
            $query->whereColumn('vouchers.lead_id', 'lead_followups.lead_id');
        });
    }
}



