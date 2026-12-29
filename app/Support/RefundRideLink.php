<?php

namespace App\Support;

use App\Models\LeadRide;
use App\Models\Voucher;
use App\Services\Rides\NoRideRefundService;
use App\Services\Rides\RideStatusQuery;
/**
 * Link from a refund queue row to the matching refund panel in Ride Status.
 * A booking without a ride opens its own refund page instead. There is no link
 * (null) for a booking neither page can process.
 */
class RefundRideLink
{
    public const CUSTOMER = 'customer';
    public const VENDOR = 'vendor';

    public static function url(?string $leadId, string $panel, ?string $vendorPaymentId = null): ?string
    {
        if (!$leadId) {
            return null;
        }
        if (!LeadRide::where('lead_id', $leadId)->exists()) {
            return app(NoRideRefundService::class)->isOpen($leadId)
                ? route('admin.refunds.booking.page', $leadId).($vendorPaymentId ? '#vendor-'.$vendorPaymentId : '')
                : null;
        }
        if ((!Voucher::where('lead_id', $leadId)->exists()
                && !app(RideStatusQuery::class)->build(['lead_id' => $leadId])->exists())) {
            return null;
        }

        return route('admin.rides.ride-status', array_filter([
            'lead_id' => $leadId,
            'refund_panel' => $panel,
            'vendor_payment' => $vendorPaymentId,
        ]));
    }
}
