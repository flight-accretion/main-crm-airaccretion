<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\LeadRide;

final class VoucherItineraryVersion
{
    public static function forLead(Lead $lead): string
    {
        $lead->loadMissing('activeVoucherRideSegments.serviceAddress');

        // Use the same order as the PDF and first-segment message fields.
        $segments = $lead->activeVoucherRideSegments->map(function (LeadRide $ride): array {
            $address = $ride->serviceAddress;

            return [
                'id' => (string) $ride->getKey(),
                'from_date' => $ride->from_date?->format('Y-m-d H:i:s.uP'),
                'to_date' => $ride->to_date?->format('Y-m-d H:i:s.uP'),
                'from_place' => $ride->from_place,
                'to_place' => $ride->to_place,
                'is_tba' => (bool) $ride->is_tba,
                'total_time' => $ride->total_time === null ? null : (float) $ride->total_time,
                'address_id' => $ride->service_address_id,
                'address' => $address?->address,
                'contact_person_name' => $address?->contact_person_name,
                'contact_number' => $address?->contact_number,
                'map_link' => $address?->map_link,
            ];
        })->values()->all();

        return hash('sha256', json_encode(['version' => 1, 'segments' => $segments], JSON_THROW_ON_ERROR));
    }
}
