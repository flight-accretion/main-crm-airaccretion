<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\LeadFollowup;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RideCompletionService
{
    public function restoreHistoricalCompletion(
        Lead $lead,
        User $actor,
        string $reason
    ): LeadFollowup {
        return DB::transaction(function () use (
            $lead,
            $actor,
            $reason
        ) {
            $lockedLead = Lead::query()
                ->whereKey($lead->id)
                ->lockForUpdate()
                ->firstOrFail();

            $transition = app(
                LeadStatusTransitionService::class
            );

            $transition->assertManualTransition(
                $lockedLead,
                $actor,
                LeadFollowup::STATUS_RIDE_COMPLETED,
                $reason,
                null
            );

            $historicalCompletion = LeadFollowup::query()
                ->where('lead_id', $lockedLead->id)
                ->where(
                    'status',
                    LeadFollowup::STATUS_RIDE_COMPLETED
                )
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->first();

            if (!$historicalCompletion) {
                throw ValidationException::withMessages([
                    'status' => 'No historical ride completion exists.',
                ]);
            }

            $previousStatus = $transition
                ->displayedBusinessStatus($lockedLead);

            $pricing = LeadFollowup::latestPricingSnapshot(
                (string) $lockedLead->id
            );

            if (!$pricing) {
                throw ValidationException::withMessages([
                    'status' => 'Booking pricing history could not be verified.',
                ]);
            }

            $followup = new LeadFollowup();

            $followup->copyBookingPricingFrom($pricing);
            $followup->fill([
                'id' => (string) Str::uuid(),
                'lead_id' => $lockedLead->id,
                'status' => LeadFollowup::STATUS_RIDE_COMPLETED,
                'followup_note' =>
                    LeadFollowup::RIDE_RESTORATION_NOTE_PREFIX
                    . trim($reason),
                'followed_by' => $actor->id,
                'next_followup_date' => null,
                'received_amount' => 0,
            ]);

            $latestActivity = $lockedLead->leadFollowups()->orderByDesc('created_at')->orderByDesc('id')->first();
            $followup->created_at = LeadFollowup::nextRideCompletionTimestamp($latestActivity);
            $followup->save();

            app(ActivityAuditService::class)->record(
                'ride',
                'historical_completion_restored',
                $followup,
                [
                    'status' => $previousStatus,
                ],
                [
                    'status' =>
                        LeadFollowup::STATUS_RIDE_COMPLETED,
                    'reason' => trim($reason),
                ],
                [
                    'lead_id' => $lockedLead->id,
                    'client_id' => $lockedLead->client_id,
                    'historical_followup_id' =>
                        $historicalCompletion->id,
                ]
            );

            return $followup;
        });
    }
}