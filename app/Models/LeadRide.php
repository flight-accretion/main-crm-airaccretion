<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Facades\DB;

class LeadRide extends Model
{
    use HasFactory;

    public $incrementing = false;
    protected $keyType = 'string';
      protected $fillable = [
        'id',
        'lead_id',
        'from_date',
        'to_date',
        'from_place',
        'to_place',
        'service_address_id',
        'is_tba',
        'total_time',
        'booking_resource_key',
        'cancelled_at',
        'cancelled_by',
        'cancellation_reason',
    ];

    protected $casts = [
        'from_date' => 'datetime',
        'to_date' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function save(array $options = [])
    {
        if (!config('operations.booking_conflict_checks', false) || !$this->getAttribute('booking_resource_key') || (!$this->isDirty(['from_date', 'to_date', 'is_tba', 'booking_resource_key']) && $this->exists)) {
            return parent::save($options);
        }
        return app(\App\Services\Operations\BookingConflictService::class)
            ->protectSave($this, fn() => parent::save($options));
    }


    /**
     * Segments in the current active itinerary.
     * Historical cancelled rows remain in the database.
     */
    public function scopeActive($query)
    {
        return $query->whereNull(
            $query->getModel()->qualifyColumn('cancelled_at')
        );
    }

    public function scopeCancelled($query)
    {
        return $query->whereNotNull(
            $query->getModel()->qualifyColumn('cancelled_at')
        );
    }

    /**
     * Rides whose lead is not cancelled (latest follow-up status is not Cancelled).
     * Used by Upcoming Rides (list + calendar) and the ride / booking reminders.
     */
    public function scopeWhereLeadNotCancelled($query)
    {
        return $query->whereHas('enquiry', function ($lead) {
            $status = self::latestBusinessStatusSql($lead->getModel()->getTable());
            $lead->whereRaw("coalesce({$status}, -1) <> ?", [LeadFollowup::STATUS_CANCELLED]);
        });
    }

    public function scopeWhereLeadNotCompleted($query)
    {
        return $query->whereHas('enquiry', function ($lead) {
            $status = self::latestBusinessStatusSql($lead->getModel()->getTable());
            $lead->whereRaw("coalesce({$status}, -1) <> ?", [LeadFollowup::STATUS_RIDE_COMPLETED]);
        });
    }

    public function scopeWhereLeadBusinessStatusIn($query, array $statuses)
    {
        return $query->whereHas('enquiry', function ($lead) use ($statuses) {
            $status = self::latestBusinessStatusSql($lead->getModel()->getTable());
            $lead->whereIn(DB::raw($status), $statuses);
        });
    }

    private static function latestBusinessStatusSql(string $leads): string
    {
        $activityStatuses = implode(',', array_map('intval', LeadFollowup::FOLLOWUP_ONLY_STATUSES));

        return "(select lf.status from lead_followups lf where lf.lead_id = {$leads}.id
            and lf.status not in ({$activityStatuses}) order by lf.created_at desc, lf.id desc limit 1)";
    }

     public function enquiry()
    {
        return $this->belongsTo(Lead::class, 'lead_id');
    }
    public function serviceAddress()
    {
        return $this->belongsTo(ServiceAddress::class, 'service_address_id');
    }
    public function lead()
{
    return $this->belongsTo(Lead::class, 'lead_id');
}
}
