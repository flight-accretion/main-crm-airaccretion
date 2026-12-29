<?php

namespace App\Support;

use Carbon\Carbon;

/**
 * One service-date rule for the refund screens: the earliest dated ride
 * segment, or TBA when segments exist but none has a confirmed date (a date
 * still stored on an is_tba segment is not a confirmed service date).
 */
class ServiceDate
{
    /** @return array{date: ?Carbon, is_tba: bool, label: string} */
    public static function forLead($lead): array
    {
        $segments = collect($lead?->rideSegments ?? []);
        $date = $segments->filter(fn ($ride) => !$ride->is_tba && $ride->from_date)->min('from_date');
        $date = $date ? Carbon::parse($date) : null;
        $isTba = $date === null && $segments->contains(fn ($ride) => (bool) $ride->is_tba);

        return [
            'date' => $date,
            'is_tba' => $isTba,
            'label' => $date ? $date->format('d M Y') : ($isTba ? 'TBA' : '--'),
        ];
    }
}
