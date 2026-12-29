<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\LeadFollowup;
use App\Models\PaymentAuditTrail;
use App\Models\User;
use App\Models\UserType;
use Illuminate\Validation\ValidationException;

/**
 * Central rules for deriving a lead's status from follow-up history.
 * Statuses 10 and 11 are workflow actions only: they must not replace the
 * payment/commercial status displayed in lead lists.
 */
class LeadStatusTransitionService
{
    public function filterLatestActivity(\Illuminate\Database\Eloquent\Builder $query, string $status): void
    {
        if (in_array(strtolower($status), ['na', 'n/a'], true)) {
            $query->whereDoesntHave('leadFollowups');
            return;
        }
        $latestSql = '(SELECT lf.status FROM lead_followups lf WHERE lf.lead_id = leads.id ORDER BY lf.created_at DESC, lf.id DESC LIMIT 1) = ?';
        // T-064: leads with a reversed/deleted installment filter on their effective
        // payment status; for every other lead this is the unchanged SQL filter.
        $adjust = app(\App\Services\Payments\EffectivePaymentStatusResolver::class)
            ->activityFilterAdjustments([(int) $status]);
        if ($adjust['exclude'] === [] && $adjust['include'] === []) {
            $query->whereRaw($latestSql, [(int) $status]);
            return;
        }
        $query->where(function ($filter) use ($latestSql, $status, $adjust) {
            $filter->where(function ($stored) use ($latestSql, $status, $adjust) {
                $stored->whereRaw($latestSql, [(int) $status]);
                if ($adjust['exclude'] !== []) {
                    $stored->whereNotIn('leads.id', $adjust['exclude']);
                }
            });
            if ($adjust['include'] !== []) {
                $filter->orWhereIn('leads.id', $adjust['include']);
            }
        });
    }

    /**
     * Label of displayedBusinessStatus(). T-064: for a lead with a reversed or
     * deleted installment, a payment status shows the effective payment status
     * (Full / Partial / Payment Voided). Unaffected leads are unchanged.
     */
    public function displayedBusinessStatusLabel(Lead $lead, string $fallback = 'N/A'): string
    {
        return app(\App\Services\Payments\EffectivePaymentStatusResolver::class)
            ->label((string) $lead->id, $this->displayedBusinessStatus($lead), $fallback);
    }

    public function latestActivityStatus(Lead $lead): ?int
    {
        $status = $lead->leadFollowups()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->value('status');

        return $status === null ? null : (int) $status;
    }

    /**
     * The cancelled follow-up of a booking whose displayed business status is
     * Cancelled, or null. Later Sales/Close follow-ups are activity only and do
     * not un-cancel a booking; a later real status does.
     */
    public function currentCancelledFollowup(Lead $lead): ?LeadFollowup
    {
        $followup = $lead->leadFollowups()
            ->whereNotIn('status', LeadFollowup::FOLLOWUP_ONLY_STATUSES)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        return $followup && (int) $followup->status === LeadFollowup::STATUS_CANCELLED ? $followup : null;
    }

    public function displayedBusinessStatus(Lead $lead): ?int
    {
        $status = $lead->leadFollowups()
            ->whereNotIn('status', LeadFollowup::FOLLOWUP_ONLY_STATUSES)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->value('status');

        return $status === null ? null : (int) $status;
    }

    /**
     * HISTORICAL: an approval was ever recorded, voided installments included.
     * Protects against automatic status changes (assignment, DNP auto-cancel,
     * call summaries) after a void. Do not use for Sales editing permissions.
     */
    public function hasApprovedPayment(Lead $lead): bool
    {
        return PaymentAuditTrail::withReversed()
            ->where('payment_status', PaymentAuditTrail::STATUS_APPROVED)
            ->whereHas('leadFollowup', function ($query) use ($lead) {
                $query->where('lead_id', $lead->id);
            })
            ->exists();
    }

    /**
     * EFFECTIVE (T-064): at least one positive approved installment survives
     * (not voided). Uses PaymentAuditTrail's effective-payment global scope.
     */
    public function hasEffectiveApprovedPayment(Lead $lead): bool
    {
        return PaymentAuditTrail::query()
            ->where('payment_status', PaymentAuditTrail::STATUS_APPROVED)
            ->where('paid_amount', '>', 0)
            ->whereHas('leadFollowup', function ($query) use ($lead) {
                $query->where('lead_id', $lead->id);
            })
            ->exists();
    }

    /**
     * T-064 (approved 2026-12-10): paid-lead Sales restrictions (status options,
     * Product/Service and Travel locks) apply while an effective approved
     * installment survives. When every installment was voided they still apply
     * if a voucher exists or a ride was completed; otherwise the lead returns
     * to normal unpaid Sales permissions. Leads without any void are unchanged.
     */
    public function salesPaymentRestrictionApplies(Lead $lead): bool
    {
        if (!$this->hasApprovedPayment($lead)) {
            return false;
        }

        if ($this->approvedPaymentStillApplies($lead)) {
            return true;
        }

        if (\Illuminate\Support\Facades\Schema::hasTable('vouchers') && $lead->vouchers()->exists()) {
            return true;
        }

        return $lead->leadFollowups()
            ->where('status', LeadFollowup::STATUS_RIDE_COMPLETED)
            ->exists();
    }

    /**
     * An approval was recorded and the booking is not fully voided: either an
     * effective approved installment survives, or no installment of this lead
     * was ever voided (legacy approvals, e.g. zero-amount, behave as before).
     */
    public function approvedPaymentStillApplies(Lead $lead): bool
    {
        if (!$this->hasApprovedPayment($lead)) {
            return false;
        }

        if ($this->hasEffectiveApprovedPayment($lead)) {
            return true;
        }

        return !(app(EffectiveCustomerPayments::class)->available()
            && \App\Models\CustomerPaymentReversal::where('lead_id', $lead->id)->exists());
    }


public function canManageTravelSegmentsAfterPayment(
    \App\Models\Lead $lead,
    \App\Models\User $user
): bool {
    $user->loadMissing('userType');

    $role = \App\Models\UserType::authorizationRole(
        $user->userType?->user_type
    );

    $allowedRoles = array_merge(
        \App\Models\UserType::OPERATIONS_ROLES,
        [\App\Models\UserType::SUPER_ADMIN]
    );

    if (!in_array($role, $allowedRoles, true)) {
        return false;
    }

    // T-064: a fully voided booking keeps this right only with a voucher.
    return $this->approvedPaymentStillApplies($lead)
        || $lead->vouchers()->exists();
}

    public function latestPaymentAttemptStatus(Lead $lead): ?int
    {
        $status = PaymentAuditTrail::query()
            ->whereHas('leadFollowup', function ($query) use ($lead) {
                $query->where('lead_id', $lead->id);
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->value('payment_status');

        return $status === null ? null : (int) $status;
    }

    public function latestPaymentAttemptIsRejected(Lead $lead): bool
    {
        return $this->latestPaymentAttemptStatus($lead) === PaymentAuditTrail::STATUS_REJECTED;
    }

    /**
     * Ride Completed is permanent once recorded. Cancelled is terminal only
     * while it is the current business status: a lead legitimately reopened
     * after a cancellation keeps receiving its customer's inbound activity.
     */
    public function isTerminalForInbound(Lead $lead): bool
{
    if ($lead->leadFollowups()->where('status', LeadFollowup::STATUS_RIDE_COMPLETED)->exists()) {
        return true;
    }

    $status = $this->displayedBusinessStatus($lead);

    return $status !== null
        && in_array($status, LeadFollowup::INBOUND_TERMINAL_STATUSES, true);
}

public function statusForIncomingActivity(Lead $lead): int
{
    if ($this->isTerminalForInbound($lead)) {
        throw new \LogicException(
            'Cancelled or completed lead cannot receive inbound activity.'
        );
    }

    $businessStatus = $this->displayedBusinessStatus($lead);

    // An inbound customer enquiry (Instagram, email, IVR, WhatsApp/WhatCRM,
    // source repair) is qualifying customer activity: a new or Initiated lead
    // becomes Active whether it is assigned or still queued (baseline rule).
    // Lead creation without customer activity (manual creation, assignment
    // and transfer notes) keeps Initiated; see statusForAssignmentNote().
    if (
        $businessStatus === null
        || in_array($businessStatus, [
            LeadFollowup::STATUS_INITIATED,
            LeadFollowup::STATUS_ACTIVE,
        ], true)
    ) {
        return LeadFollowup::STATUS_ACTIVE;
    }

    // Preserve payment and other business statuses.
    return LeadFollowup::STATUS_SALES_FOLLOW_UP;
}

    public function allowedSalesStatuses(Lead $lead): array
    {
        if ($this->salesPaymentRestrictionApplies($lead)) {
            return [
                LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED,
                LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED,
                LeadFollowup::STATUS_SALES_FOLLOW_UP,
                LeadFollowup::STATUS_CLOSE_FOLLOW_UP,
            ];
        }

        // T-088: Sales Follow-up and Close Follow-up are offered to Sales
        // only on leads with an approved payment.
        return [
            LeadFollowup::STATUS_ACTIVE,
            LeadFollowup::STATUS_CANCELLED,
            LeadFollowup::STATUS_FULL_PAYMENT_RECEIVED,
            LeadFollowup::STATUS_PARTIAL_PAYMENT_RECEIVED,
        ];
    }

    public function assertManualTransition(Lead $lead, User $user, int $toStatus, ?string $note, $nextFollowupDate): void
    {
        $role = optional($user->userType)->user_type;

        $isSales = in_array(
            $role,
            UserType::SALES_ROLES,
            true
        );

     if ($toStatus === LeadFollowup::STATUS_RIDE_COMPLETED) {
            if ($user->authorizationRole() !== UserType::SUPER_ADMIN) {
                throw ValidationException::withMessages([
                    'status' => 'Only Super Admin or Owner can complete or restore a ride through Add Follow-up.',
                ]);
            }

            if (trim((string) $note) === '') {
                throw ValidationException::withMessages([
                    'notes' => 'Completion or correction reason is required.',
                ]);
            }

            if (
                $this->displayedBusinessStatus($lead)
                === LeadFollowup::STATUS_RIDE_COMPLETED
            ) {
                throw ValidationException::withMessages([
                    'status' => 'This ride is already completed.',
                ]);
            }

            return;
        }

       $hasCompletedRide = $lead->leadFollowups()
    ->where('status', LeadFollowup::STATUS_RIDE_COMPLETED)
    ->exists();

// Only an actual Super Admin may change a completed ride's business status.
// authorizationRole() also maps Owner to Super Admin; Owner stays unchanged.
$isActualSuperAdmin = $user->userType?->user_type === UserType::SUPER_ADMIN;

if (
    $hasCompletedRide
    && !$isActualSuperAdmin
    && !in_array(
        $toStatus,
        LeadFollowup::FOLLOWUP_ONLY_STATUSES,
        true
    )
) {
    throw ValidationException::withMessages([
        'status' => 'A completed ride cannot change business status through a follow-up.',
    ]);
}

// Require a reason for Super Admin business-status
// corrections after a completed ride.
if (
    $hasCompletedRide
    && $isActualSuperAdmin
    && !in_array(
        $toStatus,
        LeadFollowup::FOLLOWUP_ONLY_STATUSES,
        true
    )
    && trim((string) $note) === ''
) {
    throw ValidationException::withMessages([
        'notes' => 'A reason is required to change the status of a completed ride.',
    ]);
}


        if ($isSales && !in_array($toStatus, $this->allowedSalesStatuses($lead), true)) {
            throw ValidationException::withMessages([
                'status' => $this->salesPaymentRestrictionApplies($lead)
                    ? 'After an approved payment, Sales can only record a payment, Sales Follow-up, or Close Follow-up.'
                    : 'Sales Follow-up and Close Follow-up are available only on leads with an approved payment.',
            ]);
        }

        if (!in_array($toStatus, $this->allowedManualStatuses($lead, $user), true)) {
            throw ValidationException::withMessages(['status' => 'This status action is not permitted for this role or booking.']);
        }

        if ($toStatus === LeadFollowup::STATUS_SALES_FOLLOW_UP && empty($nextFollowupDate)) {
            throw ValidationException::withMessages([
                'next_followup_date' => 'Next follow-up date and time are required for Sales Follow-up.',
            ]);
        }

        if ($toStatus === LeadFollowup::STATUS_CLOSE_FOLLOW_UP && trim((string) $note) === '') {
            throw ValidationException::withMessages([
                'notes' => 'A closing remark is required for Close Follow-up.',
            ]);
        }
    }

        public function allowedManualStatuses(Lead $lead, User $user): array
        {
            $role = $user->authorizationRole();

        // Super Admin and Owner can complete or restore rides.
        // Currently completed rides remain terminal.
      
        if ($role === UserType::SUPER_ADMIN) {
            // Super Admin retains all manual status options,
            // including after historical Ride Completed.
            if ($user->userType?->user_type === UserType::SUPER_ADMIN) {
                return array_keys(LeadFollowup::statusLabels());
            }

            // Owner (authorised as Super Admin): unchanged from before.
            $hasCompletedRide = $lead->leadFollowups()
                ->where('status', LeadFollowup::STATUS_RIDE_COMPLETED)
                ->exists();

            $currentBusinessStatus = $this->displayedBusinessStatus($lead);

            if ($currentBusinessStatus === LeadFollowup::STATUS_RIDE_COMPLETED) {
                return LeadFollowup::FOLLOWUP_ONLY_STATUSES;
            }

            if ($hasCompletedRide) {
                return array_values(array_unique(array_merge(
                    LeadFollowup::FOLLOWUP_ONLY_STATUSES,
                    [LeadFollowup::STATUS_RIDE_COMPLETED]
                )));
            }

            return array_keys(LeadFollowup::statusLabels());
        }


    // Existing Sales permissions unchanged.
    if (in_array($role, UserType::SALES_ROLES, true)) {
        $allowed = $this->allowedSalesStatuses($lead);

    } elseif (in_array(
        $role,
        array_merge(
            UserType::ADMIN_ROLES,
            UserType::OPERATIONS_ROLES
        ),
        true
    )) {
        $allowed = array_values(array_diff(
            array_keys(LeadFollowup::statusLabels()),
            [LeadFollowup::STATUS_RIDE_COMPLETED]
        ));

    } else {
        return [];
    }

    // Completed ride restriction unchanged
    // for everyone except Super Admin.
    if (
        $this->displayedBusinessStatus($lead)
        === LeadFollowup::STATUS_RIDE_COMPLETED
    ) {
        return array_values(array_intersect(
            $allowed,
            LeadFollowup::FOLLOWUP_ONLY_STATUSES
        ));
    }

    return $allowed;
}


public function statusForAssignmentNote(Lead $lead): int
{
    $businessStatus = $this->displayedBusinessStatus($lead);

    // Protected bookings retain their commercial status.
    // Assignment/transfer activity is workflow-only.
    if (
        $this->hasApprovedPayment($lead)
        || (
            $businessStatus !== null
            && !in_array($businessStatus, [
                LeadFollowup::STATUS_INITIATED,
                LeadFollowup::STATUS_ACTIVE,
            ], true)
        )
    ) {
        return LeadFollowup::STATUS_SALES_FOLLOW_UP;
    }

    // A lead that is still unassigned remains Initiated.
    if (empty($lead->representative_user_id)) {
        return LeadFollowup::STATUS_INITIATED;
    }

    return LeadFollowup::STATUS_ACTIVE;
}

}
