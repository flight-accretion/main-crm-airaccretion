<?php

namespace App\Services\Rides;

use App\Models\CustomerRefundSettlement;
use App\Models\Lead;
use App\Models\LeadFollowup;
use App\Models\LeadRefund;
use App\Models\LeadRide;
use App\Services\Operations\OperationsLeadEligibilityService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Refund access for bookings that have no ride record. Ride Status is keyed by
 * a ride, so these bookings use the same refund endpoints keyed by the lead.
 * Eligibility is the cancelled business status plus effective approved customer
 * cash. No ride is ever created here.
 */
class NoRideRefundService
{
    /** Cancelled bookings with effective approved customer cash and no ride. */
    public function eligible(): Builder
    {
        return Lead::query()
            ->whereDoesntHave('rideSegments')
            ->where(DB::raw(LeadRide::latestBusinessStatusSql('leads')), LeadFollowup::STATUS_CANCELLED)
            ->whereHas('leadFollowups', fn ($followup) => $followup
                ->whereRaw(OperationsLeadEligibilityService::approvedPaymentExistsSql('lead_followups')));
    }

    /** Eligible bookings whose customer refund has not been assessed yet. */
    public function notStarted(): Builder
    {
        return $this->eligible()->whereDoesntHave('leadFollowups', fn ($followup) => $followup
            ->whereIn('lead_followups.id', LeadRefund::query()->select('lead_followup_id')));
    }

    /**
     * An assessed booking stays open after its cash or status changes, so the
     * refund can be reassessed, paid or viewed under the normal guards.
     */
    public function isOpen(string $leadId): bool
    {
        return !LeadRide::where('lead_id', $leadId)->exists()
            && ($this->eligible()->whereKey($leadId)->exists() || $this->assessed($leadId));
    }

    /** The booking, or an HTTP error when it must not be refunded from here. */
    public function open(string $leadId): Lead
    {
        $lead = Lead::findOrFail($leadId);

        abort_if(LeadRide::where('lead_id', $leadId)->exists(), 409, 'This booking has a ride. Process its refund in Ride Status.');
        abort_unless($this->isOpen($leadId), 422, 'Only a cancelled booking with approved customer payments can be refunded.');

        return $lead;
    }

    private function assessed(string $leadId): bool
    {
        return (Schema::hasTable('customer_refund_settlements') && CustomerRefundSettlement::where('lead_id', $leadId)->exists())
            || (Schema::hasTable('vendor_refunds') && DB::table('vendor_refunds')->where('lead_id', $leadId)->exists());
    }
}
