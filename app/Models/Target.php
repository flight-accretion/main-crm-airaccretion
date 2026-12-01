<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Services\SalesAmountCalculator;
use App\Services\Sales\SalesBookingCohortService;
use Carbon\Carbon;

class Target extends Model
{
    use HasFactory;

    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'id',
        'sales_executive_id',
        'assigned_by',
        'year',
        'month',
        'target_amount',
        'achieved_amount',
        'description',
        'status',
        'incentive_enabled',
        'incentive_multiplier',
        'incentive_team_multiplier',
        'incentive_basis',
        'incentive_product_ids',
        'incentive_eligibility_slab_amount',
    ];

    protected $casts = [
        'incentive_eligibility_slab_amount' => 'decimal:2',
        'target_amount' => 'decimal:2',
        'achieved_amount' => 'decimal:2',
        'year' => 'integer',
        'month' => 'integer',
        'incentive_enabled' => 'boolean',
        'incentive_multiplier' => 'decimal:8',
        'incentive_team_multiplier' => 'decimal:8',
        'incentive_product_ids' => 'array',
    ];

    /**
     * Get the sales executive that owns the target
     */
    public function salesExecutive()
    {
        return $this->belongsTo(User::class, 'sales_executive_id');
    }

    /**
     * Get the user who assigned this target
     */
    public function assignedBy()
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    /**
     * Get the month name
     */
    public function getMonthNameAttribute()
    {
        $months = [
            1 => 'January',
            2 => 'February',
            3 => 'March',
            4 => 'April',
            5 => 'May',
            6 => 'June',
            7 => 'July',
            8 => 'August',
            9 => 'September',
            10 => 'October',
            11 => 'November',
            12 => 'December'
        ];
        return $months[$this->month] ?? '';
    }

    /**
     * Scope to filter targets by year and month
     */
    public function scopeByPeriod($query, $year, $month = null)
    {
        $query->where('year', $year);
        if ($month) {
            $query->where('month', $month);
        }
        return $query;
    }

    /**
     * Scope to filter active targets
     */
    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }

    /**
     * True when an incentive-enabled target has no usable eligibility slab
     * (historical target created before the slab existed, or zero target).
     * Such a target stays locked at zero until it is reviewed.
     */
    public function needsIncentiveSlabReview(): bool
    {
        return (bool) $this->incentive_enabled
            && ((float) $this->incentive_eligibility_slab_amount <= 0
                || (float) $this->target_amount <= 0
                || round((float) $this->incentive_eligibility_slab_amount, 2) > round((float) $this->target_amount, 2));
    }

    /**
     * Calculate and update achieved amount from approved payments
     */
  public function updateAchievedAmount()
{
    // Authoritative sales-target achievement (first approved payment
    // cohort, final amount after customer discounts, no internal fees,
    // cancellation settlements applied). See SalesAchievementService.
    $achievedAmount = app(\App\Services\Sales\SalesAchievementService::class)
        ->amountForUsers(
            [(string) $this->sales_executive_id],
            (int) $this->year,
            (int) $this->month
        );

    $this->update([
        'achieved_amount' => round((float) $achievedAmount, 2),
    ]);

    return round((float) $achievedAmount, 2);
}
}
