<?php

namespace App\Services;

use App\Models\Lead;
use App\Services\LeadStatusTransitionService;

class ActiveLeadService
{
    public function __construct(private LeadStatusTransitionService $statusResolver)
    {
    }

    /**
     * Normalize any phone representation to digits only.
     *
     * Examples:
     * +91-9876543210 -> 9876543210
     * 91 9876543210 -> 9876543210
     * 9876543210     -> 9876543210
     */
    public function normalizePhone(?string $phone): ?string
    {
        if (empty($phone)) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone);

        if (empty($digits)) {
            return null;
        }

        if (strlen($digits) > 10) {
            $digits = substr($digits, -10);
        }

        return $digits;
    }

    /**
     * Find the latest duplicate-blocking lead for this phone.
     *
     * CRM rule:
     * Latest follow-up status 2 (Cancelled) or 5 (Ride Completed) means
     * a fresh lead can be created. Any other latest status is still treated
     * as the same lead journey, so new activity should become a follow-up.
     *
     * A freshly-created unassigned lead without a follow-up is also
     * considered active so automation cannot create duplicates while
     * it is waiting in the allocation queue.
     */
    public function findByPhone(?string $phone, array $excludedLeadIds = []): ?Lead
    {
        $phone = $this->normalizePhone($phone);

        if (!$phone) {
            return null;
        }

        $excludedLeadIds = array_values(
            array_filter(
                array_map('strval', $excludedLeadIds)
            )
        );

        $phoneExpression = $this->digitsSqlExpression(
            'clients.contact_number'
        );

        $leads = Lead::query()
            ->join(
                'clients',
                'clients.id',
                '=',
                'leads.client_id'
            )
            ->whereRaw(
                "{$phoneExpression} LIKE ?",
                ['%' . $phone]
            )
            ->select('leads.*')
            ->orderByDesc('leads.created_at')
            ->get();

        foreach ($leads as $lead) {
    if (in_array((string) $lead->id, $excludedLeadIds, true)) {
        continue;
    }

    // Only the newest eligible lead represents the current
    // booking journey. Do not fall back to an older booking.
    if ($this->statusResolver->isTerminalForInbound($lead)) {
        return null;
    }

    // A newly created lead is active even if its first
    // follow-up has not been inserted yet.
    return $lead;
}

        return null;
    }

    private function digitsSqlExpression(string $column): string
    {
        if (config('database.default') === 'pgsql') {
            return "regexp_replace({$column}, '[^0-9]', '', 'g')";
        }

        return
            "REPLACE(" .
            "REPLACE(" .
            "REPLACE(" .
            "REPLACE(" .
            "REPLACE({$column}, '+', '')," .
            " '-', '')," .
            " ' ', '')," .
            " '(', '')," .
            " ')', '')";
    }
}
