<?php

namespace App\Models;

use App\Support\ArrayIdNormalizer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;

class LeadFollowup extends Model
{
    public $incrementing = false;
    protected $keyType = 'string';

    public const STATUS_INITIATED = 0;
    public const STATUS_ACTIVE = 1;
    public const STATUS_CANCELLED = 2;
    public const STATUS_FULL_PAYMENT_RECEIVED = 3;
    public const STATUS_PARTIAL_PAYMENT_RECEIVED = 4;
    public const STATUS_RIDE_COMPLETED = 5;
    public const RIDE_RESTORATION_NOTE_PREFIX = 'Historical Ride Completed restoration: ';
    /** @deprecated Use STATUS_RIDE_COMPLETED. Kept for existing Ride/Invoice code. */
    public const STATUS_CONFIRMED = self::STATUS_RIDE_COMPLETED;
    public const STATUS_PENDING = 6;
    public const STATUS_RESCHEDULED = 7;
    public const STATUS_APPROVED = 8;
    public const STATUS_REJECTED = 9;
    public const STATUS_SALES_FOLLOW_UP = 10;
    public const STATUS_CLOSE_FOLLOW_UP = 11;

    public const FINANCIAL_REPORT_STATUSES = [
        self::STATUS_CANCELLED,
        self::STATUS_FULL_PAYMENT_RECEIVED,
        self::STATUS_PARTIAL_PAYMENT_RECEIVED,
        self::STATUS_RIDE_COMPLETED,
        self::STATUS_PENDING,
        self::STATUS_RESCHEDULED,
        self::STATUS_APPROVED,
        self::STATUS_SALES_FOLLOW_UP,
        self::STATUS_CLOSE_FOLLOW_UP,
    ];

    public const FOLLOWUP_ONLY_STATUSES = [
        self::STATUS_SALES_FOLLOW_UP,
        self::STATUS_CLOSE_FOLLOW_UP,
    ];

    public const INBOUND_TERMINAL_STATUSES = [
        self::STATUS_CANCELLED,
        self::STATUS_RIDE_COMPLETED,
    ];

    public const SALES_AMOUNT_STATUSES = [
        self::STATUS_CANCELLED,
        self::STATUS_FULL_PAYMENT_RECEIVED,
        self::STATUS_PARTIAL_PAYMENT_RECEIVED,
        self::STATUS_SALES_FOLLOW_UP,
        self::STATUS_CONFIRMED,
        self::STATUS_RESCHEDULED,
        self::STATUS_APPROVED,
    ];

    /**
     * Follow-ups that can supply a Sales Report row on the screen and in Excel/CSV:
     * SALES_AMOUNT_STATUSES without the follow-up-only statuses, so Ride Status and
     * Booking Date come from the latest business status. Totals still use every
     * follow-up of the lead; incentive rules keep using SALES_AMOUNT_STATUSES.
     */
    public const SALES_REPORT_ROW_STATUSES = [
        self::STATUS_CANCELLED,
        self::STATUS_FULL_PAYMENT_RECEIVED,
        self::STATUS_PARTIAL_PAYMENT_RECEIVED,
        self::STATUS_RIDE_COMPLETED,
        self::STATUS_RESCHEDULED,
        self::STATUS_APPROVED,
    ];
    public const TODAY_FOLLOWUP_MISSED_OPEN_STATUSES = [
        self::STATUS_INITIATED,
        self::STATUS_ACTIVE,
        self::STATUS_PARTIAL_PAYMENT_RECEIVED,
    ];

    public const TODAY_FOLLOWUP_HIDDEN_STATUSES = [
        self::STATUS_CANCELLED,
        self::STATUS_CONFIRMED,
        self::STATUS_REJECTED,
        self::STATUS_CLOSE_FOLLOW_UP,
    ];

    public const MANUAL_REPEAT_LEAD_SOURCE_STATUSES = [
        self::STATUS_FULL_PAYMENT_RECEIVED,
        self::STATUS_PARTIAL_PAYMENT_RECEIVED,
        self::STATUS_APPROVED,
    ];

    public const CONTACT_OUTCOME_NO_ANSWER = 'no_answer';

    public static function hiddenFromTodayFollowups($status): bool
    {
        return in_array(
            (int) $status,
            self::TODAY_FOLLOWUP_HIDDEN_STATUSES,
            true
        );
    }

    public static function allowsManualRepeatLeadCreation($status): bool
    {
        return in_array(
            (int) $status,
            self::MANUAL_REPEAT_LEAD_SOURCE_STATUSES,
            true
        );
    }

    protected $fillable = [
        'id',
        'parent_followup_id',
        'operation_case_id',
        'followup_recording_id',
        'lead_id',
        'next_followup_date',
        'followup_note',
        'status',
        'followed_by',
        'file',
        'service_ids',
        'extra_service_ids',
        'total_amount',
        'discount_amount',
        'service_amount',
        'service_details',
        'received_amount',
        'payment_method',
        'paid_date',
        'contact_outcome',
        'customer_not_picked_up',
        'source',
        'followup_type',
        'ride_date',
        'due_at',
        'completed_by',
        'completed_at',
        'pricing_revision',
    ];

    protected $casts = [
        'next_followup_date' => 'datetime',
        'followup_recording_id' => 'integer',
        'service_ids' => 'array',
        'extra_service_ids' => 'array',
        'service_details' => 'array',
        'paid_date' => 'date',
        'customer_not_picked_up' => 'boolean',
        'ride_date' => 'date',
        'due_at' => 'datetime',
        'completed_at' => 'datetime',
        'pricing_revision' => 'boolean',
    ];

    public function isCustomerNoAnswer(): bool
    {
        return (bool) $this->customer_not_picked_up;
    }

// 0-initiated
// 1=active
// 2=canceled
// 3=Full payment received
// 4=Partial payment received
// 5=ride completed
// 6=pending
// 7=reschedule
// 8=approve
// 9=reject

    public static function salesAmountStatuses(): array
    {
        return self::SALES_AMOUNT_STATUSES;
    }

    public static function statusLabels(): array
    {
        return [
            self::STATUS_INITIATED => 'Initiated',
            self::STATUS_ACTIVE => 'Active',
            self::STATUS_CANCELLED => 'Cancelled',
            self::STATUS_FULL_PAYMENT_RECEIVED => 'Full Payment Received',
            self::STATUS_PARTIAL_PAYMENT_RECEIVED => 'Partial Payment Received',
            self::STATUS_RIDE_COMPLETED => 'Ride Completed',
            self::STATUS_PENDING => 'Pending',
            self::STATUS_RESCHEDULED => 'Rescheduled',
            self::STATUS_APPROVED => 'Approved',
            self::STATUS_REJECTED => 'Rejected',
            self::STATUS_SALES_FOLLOW_UP => 'Sales Follow-up',
            self::STATUS_CLOSE_FOLLOW_UP => 'Close Follow-up',
        ];
    }

    public function statusLabel(string $fallback = 'N/A'): string
    {
        return self::statusLabels()[(int) $this->status] ?? $fallback;
    }

    public function followedBy()
    {
        return $this->belongsTo(User::class, 'followed_by');
    }

    public function parentFollowup()
    {
        return $this->belongsTo(LeadFollowup::class, 'parent_followup_id');
    }

    public function childFollowups()
    {
        return $this->hasMany(LeadFollowup::class, 'parent_followup_id');
    }

    public function operationCase()
    {
        return $this->belongsTo(OperationCase::class, 'operation_case_id');
    }

    public function enquiry()
    {
        return $this->belongsTo(Lead::class, 'lead_id');
    }

    public function services()
    {
        return $this->belongsToMany(Service::class, 'lead_followup_id', 'service_ids');
    }

    public function extraServices()
    {
        return $this->belongsToMany(ExtraService::class, 'lead_followup_extra_services', 'lead_followup_id', 'extra_service_id');
    }

    public function paymentAuditTrail()
    {
        return $this->hasMany(PaymentAuditTrail::class, 'lead_followup_id');
    }

    /**
     * Display-only payment history that includes reversed (original) audits.
     * Never use for totals, balances or paid eligibility - use paymentAuditTrail.
     */
    public function paymentAuditHistory()
    {
        return $this->hasMany(PaymentAuditTrail::class, 'lead_followup_id')->withReversed();
    }

    public function refunds()
    {
        return $this->hasMany(\App\Models\LeadRefund::class, 'lead_followup_id');
    }

    public function delete()
    {
        if (!$this->exists) return null;
        return \Illuminate\Support\Facades\DB::transaction(function () {
            \Illuminate\Support\Facades\DB::table('leads')->where('id', $this->lead_id)->lockForUpdate()->first();
            return parent::delete();
        });
    }

    protected static function boot()
    {
        parent::boot();

        /*
|--------------------------------------------------------------------------
| Do not allow closed/hidden lead statuses to retain a follow-up date
|--------------------------------------------------------------------------
|
| Cancelled, Ride Completed and Rejected leads must never return to
| Today's Follow-up because of a stale next_followup_date.
|
*/
static::saving(function (LeadFollowup $followup) {

    if (
        self::hiddenFromTodayFollowups(
            $followup->status
        )
    ) {
        $followup->next_followup_date = null;
    }
});

        static::deleting(function ($followup) {
            app(\App\Services\FinancialDeletionProtection::class)->assertLeadMayBeDeleted((string) $followup->lead_id);
            try {
                // Delete child followups first to avoid orphan children
                try {
                    $children = $followup->childFollowups()->get();
                    if ($children && $children->count() > 0) {
                        foreach ($children as $child) {
                            try { $child->delete(); } catch (\Throwable $_) { Log::error('Failed to delete child followup', ['child_id' => $child->id, 'parent_id' => $followup->id]); }
                        }
                    }
                } catch (\Throwable $_) { Log::info('LeadFollowup deleting: failed to fetch childFollowups', ['followup_id' => $followup->id]); }

                // Log current audit count for debugging
                try {
                    $cnt = $followup->paymentAuditTrail()->count();
                    Log::info('LeadFollowup deleting: paymentAuditTrail count', ['followup_id' => $followup->id, 'count' => $cnt]);
                } catch (\Throwable $_) { Log::info('LeadFollowup deleting: failed to count paymentAuditTrail', ['followup_id' => $followup->id]); }

                // Attempt Eloquent delete first
                try {
                    $followup->paymentAuditTrail()->delete();
                } catch (\Throwable $e) {
                    Log::error('LeadFollowup deleting: eloquent delete paymentAuditTrail failed', ['followup_id' => $followup->id, 'error' => $e->getMessage()]);
                }

                // DB fallback deletion
                try {
                    DB::table('payment_audit_trail')->where('lead_followup_id', $followup->id)->delete();
                } catch (\Throwable $e) {
                    Log::error('LeadFollowup deleting: DB fallback delete failed', ['followup_id' => $followup->id, 'error' => $e->getMessage()]);
                }

            } catch (\Throwable $e) {
                Log::error('LeadFollowup deleting: unexpected error', ['followup_id' => $followup->id, 'error' => $e->getMessage()]);
            }

            try {
                $followup->refunds()->delete();
            } catch (\Throwable $e) {
                Log::error('LeadFollowup deleting: refunds delete failed', ['followup_id' => $followup->id, 'error' => $e->getMessage()]);
            }
        });
    }

    // Helper methods to get services and extra services from JSON
    public function getServicesAttribute()
    {
        $serviceIds = $this->service_ids_array;
        if (!empty($serviceIds)) {
            return Service::whereIn('id', $serviceIds)->get();
        }
        return collect();
    }

    public function getExtraServicesAttribute()
    {
        $extraServiceIds = $this->extra_service_ids_array;
        if (!empty($extraServiceIds)) {
            return ExtraService::whereIn('id', $extraServiceIds)->get();
        }
        return collect();
    }

public function getServiceIdsArrayAttribute()
{
    return ArrayIdNormalizer::normalize($this->service_ids);
}

public function getExtraServiceIdsArrayAttribute()
{
    return ArrayIdNormalizer::normalize($this->extra_service_ids);
}

    public function scopeWhereSalesReportStatus(\Illuminate\Database\Eloquent\Builder $query, int $status): void
    {
        $query->where('lead_followups.status', $status);
        if (in_array($status, [self::STATUS_CANCELLED, self::STATUS_RIDE_COMPLETED], true)) {
            $latestBusinessStatus = self::query()->from('lead_followups as business')
                ->select('business.status')->whereColumn('business.lead_id', 'lead_followups.lead_id')
                ->whereNotIn('business.status', self::FOLLOWUP_ONLY_STATUSES)
                ->orderByDesc('business.created_at')->orderByDesc('business.id')->limit(1);
            $query->where($latestBusinessStatus, '=', $status);
        }
    }

    public function isHistoricalRideRestoration(): bool
    {
        return (int) $this->status === self::STATUS_RIDE_COMPLETED
            && str_starts_with((string) $this->followup_note, self::RIDE_RESTORATION_NOTE_PREFIX);
    }

    public static function nextRideCompletionTimestamp(?self $latest): \Carbon\CarbonInterface
    {
        // Follow-up timestamps are saved to the second. Keep the new status later than a tied UUID row.
        $now = now()->startOfSecond();
        return $latest?->created_at && $latest->created_at->gte($now)
            ? $latest->created_at->copy()->addSecond()
            : $now;
    }

    public function copyBookingPricingFrom(self $snapshot): void
    {
        $fields = array_flip([
            'service_ids', 'extra_service_ids', 'service_amount', 'discount_amount',
            'service_details', 'total_amount', 'pricing_revision',
        ]);
        $this->setRawAttributes(array_replace(
            $this->getAttributes(),
            array_intersect_key($snapshot->getAttributes(), $fields)
        ));
    }

public static function latestPricingSnapshot(
    string $leadId,
    ?self $before = null
): ?self {
    $query = static::query()
        ->where('lead_id', $leadId)
        ->whereNotNull('total_amount')
        ->where('total_amount', '>=', 0)
        ->where('status', '!=', self::STATUS_REJECTED)
        ->where(function ($query) {
            $query->whereNotNull('pricing_revision')
                ->orWhere('total_amount', '>', 0);
        });

    if ($before !== null) {
        $query->where(function ($query) use ($before) {
            $query->where(
                'created_at',
                '<',
                $before->created_at
            )->orWhere(function ($sameTime) use ($before) {
                $sameTime
                    ->where('created_at', '=', $before->created_at)
                    ->where('id', '<', $before->id);
            });
        });
    }

    return $query
        ->orderByDesc('created_at')
        ->orderByDesc('id')
        ->first();
}

/**
 * Overpayment (Exceptional / Accounts) authoritative booking price rule:
 * a positive total, or an explicit zero-price revision (pricing_revision =
 * true). A missing total or a legacy zero without the revision flag is a
 * note, not a price, and the earlier authoritative price stays in force.
 * Used by ExceptionalController::index (PHP) and AccountsHomeService (SQL)
 * so both surfaces select the same price for the same lead.
 */
public function hasAuthoritativeOverpaymentTotal(): bool
{
    // A rejected follow-up never carries the booking price (same as
    // latestPricingSnapshotsForLeads).
    if ($this->status !== null && (int) $this->status === self::STATUS_REJECTED) {
        return false;
    }

    return isset($this->total_amount)
        && ((float) $this->total_amount > 0
            || ((float) $this->total_amount === 0.0 && $this->pricing_revision === true));
}

/** SQL twin of hasAuthoritativeOverpaymentTotal() for alias $alias; bind true for the single ?. */
public static function authoritativeOverpaymentTotalSql(string $alias): string
{
    if (!preg_match('/^[a-z_]+$/', $alias)) {
        throw new \InvalidArgumentException('Invalid alias.');
    }
    $rejected = (int) self::STATUS_REJECTED;

    return "(({$alias}.status is null or {$alias}.status <> {$rejected}) and "
        . "({$alias}.total_amount > 0 or ({$alias}.total_amount = 0 and {$alias}.pricing_revision = ?)))";
}

public static function latestPricingSnapshotsForLeads($leadIds)
{
    $ids = collect($leadIds)->filter()->unique()->values();

    if ($ids->isEmpty()) {
        return collect();
    }

    return static::query()
        ->whereIn('lead_id', $ids)
        ->whereNotNull('total_amount')
        ->where('total_amount', '>=', 0)
        ->where('status', '!=', self::STATUS_REJECTED)
        ->where(function ($query) {
            $query->whereNotNull('pricing_revision')
                ->orWhere('total_amount', '>', 0);
        })
        ->orderByDesc('created_at')
        ->orderByDesc('id')
        ->get()
        ->unique('lead_id')
        ->keyBy('lead_id');
}

public function getServiceDetailsArrayAttribute()
{
    if (empty($this->service_details)) {
        return [];
    }

    if (is_array($this->service_details)) {
        return $this->service_details;
    }

    if (is_string($this->service_details)) {
        $decoded = json_decode($this->service_details, true);

        if (is_string($decoded)) {
            $decoded = json_decode(stripslashes($decoded), true);
        }

        if (is_array($decoded)) {
            return $decoded;
        }

        $decoded = json_decode(stripslashes($this->service_details), true);

        return is_array($decoded) ? $decoded : [];
    }

    return [];
}

    // Scope for filtering by service date
    public function scopeByServiceDate($query, $date)
    {
        return $query->whereHas('enquiry.rideSegments', function ($q) use ($date) {
            $q->whereDate('from_date', $date);
        });
    }

    // Scope for filtering by service name/ID
    public function scopeByService($query, $serviceName)
    {
        return $query->where(function ($q) use ($serviceName) {
            // Handle both array and JSON string formats
            $q->where('service_ids', 'like', '%' . $serviceName . '%')
              ->orWhere('service_ids', 'like', '%"' . $serviceName . '"%');
        });
    }

    // Scope for filtering by payment status
    public function scopeByPaymentStatus($query, $status)
    {
        return $query->where('status', $status);
    }

    // Get service names as comma-separated string
    public function getServiceNamesAttribute()
    {
        $serviceIds = $this->service_ids_array;
        if (empty($serviceIds)) {
            return 'N/A';
        }

        $services = Service::whereIn('id', $serviceIds)->pluck('service')->toArray();
        return implode(', ', $services);
    }

    // Get extra service names as comma-separated string
    public function getExtraServiceNamesAttribute()
    {
        $extraServiceIds = $this->extra_service_ids_array;
        if (empty($extraServiceIds)) {
            return 'N/A';
        }

        $extraServices = ExtraService::whereIn('id', $extraServiceIds)->pluck('extra_service')->toArray();
        return implode(', ', $extraServices);
    }
}
