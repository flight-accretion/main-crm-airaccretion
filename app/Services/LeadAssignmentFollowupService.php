<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\LeadFollowup;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Str;

class LeadAssignmentFollowupService
{
   
public function syncForAssignment(
    Lead $lead,
    User $salesperson,
    ?Carbon $assignedAt = null
): LeadFollowup {
    $assignedAt = $assignedAt ?: now();

    $resolver = app(LeadStatusTransitionService::class);

    $businessStatus = $resolver->displayedBusinessStatus($lead);

    $latest = $lead->leadFollowups()
        ->orderByDesc('created_at')
        ->orderByDesc('id')
        ->first();

    // A protected business status must never become Active
    // merely because ownership changed.
    $eligibleForActivation = !$resolver->hasApprovedPayment($lead)
        && (
            $businessStatus === null
            || $businessStatus === LeadFollowup::STATUS_INITIATED
            || $businessStatus === LeadFollowup::STATUS_ACTIVE
        );

    if (!$eligibleForActivation) {
        if (!$latest) {
            throw new \LogicException(
                'Protected lead has no follow-up history.'
            );
        }

        return $latest;
    }

    // An already Active lead must not get duplicate
    // activation rows during reassignment.
    if (
        $businessStatus === LeadFollowup::STATUS_ACTIVE
        && $latest
    ) {
        if (
            (int) $latest->status
            === LeadFollowup::STATUS_ACTIVE
        ) {
            if ($this->shouldUseAssignmentTime($latest, $assignedAt)) {
                $latest->next_followup_date = $assignedAt;
            }
            if (empty($latest->followed_by)) {
                $latest->followed_by = $salesperson->id;
            }
            if ($latest->isDirty()) {
                $latest->save();
            }
        }

        return $latest;
    }

    // Preserve the original Initiated source note.
    // Add a separate Active activity for assignment.
    return LeadFollowup::create([
        'id' => (string) Str::uuid(),
        'lead_id' => $lead->id,
        'next_followup_date' => $assignedAt,
        'followup_note' =>
            'Lead assigned to ' . $salesperson->name . '.',
        'followed_by' => $salesperson->id,
        'status' => LeadFollowup::STATUS_ACTIVE,
    ]);
}

    private function shouldUseAssignmentTime(
        LeadFollowup $followup,
        Carbon $assignedAt
    ): bool {
        if (!$followup->next_followup_date) {
            return true;
        }

        if (empty($followup->followed_by)) {
            return true;
        }

        if (
            $followup->created_at
            && $followup->created_at->greaterThanOrEqualTo(
                $assignedAt->copy()->subSecond()
            )
        ) {
            return true;
        }

        return $followup->next_followup_date->lessThanOrEqualTo(
            $assignedAt
        );
    }
}
