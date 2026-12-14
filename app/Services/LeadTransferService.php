<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\LeadAuditTrail;
use App\Models\LeadFollowup;
use App\Models\LeadTransfer;
use App\Models\User;
use App\Models\UserType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use App\Models\LeadAllocationQueue;
use App\Models\LeadAllocationLog;

class LeadTransferService
{
    /**
     * Request ownership of another salesperson's lead.
     *
     * from_user_id = current lead owner
     * to_user_id = requester
     * requested_by = requester
     */
    public function requestForSelf(
        Lead $lead,
        User $requester,
        ?string $reason = null
    ): LeadTransfer {
        return DB::transaction(function () use (
            $lead,
            $requester,
            $reason
        ) {
            $lead = Lead::where('id', $lead->id)
                ->lockForUpdate()
                ->firstOrFail();

            /*
             * Transfer system should not handle unassigned leads.
             * Existing allocation system handles those.
             */
            if (empty($lead->representative_user_id)) {
                throw ValidationException::withMessages([
                    'transfer' =>
                        'This lead is currently unassigned and cannot be requested through lead transfer.',
                ]);
            }

            /*
             * User cannot request their own lead.
             */
            if (
                (string) $lead->representative_user_id
                ===
                (string) $requester->id
            ) {
                throw ValidationException::withMessages([
                    'transfer' =>
                        'This lead is already assigned to you.',
                ]);
            }

            /*
             * Only active sales users can request a lead for themselves.
             */
            if (!$this->isSalesUser($requester)) {
                throw ValidationException::withMessages([
                    'transfer' =>
                        'Only Sales Executives or Sales Managers can request lead ownership.',
                ]);
            }

            if ((int) $requester->status !== 1) {
                throw ValidationException::withMessages([
                    'transfer' =>
                        'Your CRM user account is inactive.',
                ]);
            }

            /*
             * Only one pending transfer per lead.
             */
            $pendingExists = LeadTransfer::where(
                'lead_id',
                $lead->id
            )
                ->where('status', 'pending')
                ->exists();

            if ($pendingExists) {
                throw ValidationException::withMessages([
                    'transfer' =>
                        'A transfer request is already pending for this lead.',
                ]);
            }

            return LeadTransfer::create([
                'lead_id' =>
                    $lead->id,

                'from_user_id' =>
                    $lead->representative_user_id,

                'to_user_id' =>
                    $requester->id,

                'requested_by' =>
                    $requester->id,

                'status' =>
                    'pending',

                'reason' =>
                    $reason,
            ]);
        });
    }

    /**
     * Current owner offers one of their own leads to another sales user.
     *
     * from_user_id = current lead owner
     * to_user_id = requested recipient
     * requested_by = current lead owner
     */
    public function requestFromOwner(
        Lead $lead,
        User $toUser,
        User $requester,
        ?string $reason = null
    ): LeadTransfer {
        return DB::transaction(function () use (
            $lead,
            $toUser,
            $requester,
            $reason
        ) {
            $lead = Lead::where('id', $lead->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (empty($lead->representative_user_id)) {
                throw ValidationException::withMessages([
                    'transfer' =>
                        'This lead is currently unassigned and cannot be transferred through lead transfer.',
                ]);
            }

            if (
                (string) $lead->representative_user_id
                !==
                (string) $requester->id
            ) {
                throw ValidationException::withMessages([
                    'transfer' =>
                        'Only the current lead owner can transfer this lead.',
                ]);
            }

            if (
                !$this->isSalesUser($requester)
                ||
                (int) $requester->status !== 1
            ) {
                throw ValidationException::withMessages([
                    'transfer' =>
                        'Only active Sales Executives or Sales Managers can transfer their leads.',
                ]);
            }

            if (
                !$this->isSalesUser($toUser)
                ||
                (int) $toUser->status !== 1
            ) {
                throw ValidationException::withMessages([
                    'transfer' =>
                        'The selected recipient must be an active Sales Manager or Sales Executive.',
                ]);
            }

            if ((string) $toUser->id === (string) $requester->id) {
                throw ValidationException::withMessages([
                    'transfer' =>
                        'Please select another sales user for this transfer.',
                ]);
            }

            $pendingExists = LeadTransfer::where(
                'lead_id',
                $lead->id
            )
                ->where('status', 'pending')
                ->exists();

            if ($pendingExists) {
                throw ValidationException::withMessages([
                    'transfer' =>
                        'A transfer request is already pending for this lead.',
                ]);
            }

            return LeadTransfer::create([
                'lead_id' =>
                    $lead->id,

                'from_user_id' =>
                    $lead->representative_user_id,

                'to_user_id' =>
                    $toUser->id,

                'requested_by' =>
                    $requester->id,

                'status' =>
                    'pending',

                'reason' =>
                    $reason,
            ]);
        });
    }

    public function pendingActionCountFor(User $user): int
    {
        if ($this->isSuperAdmin($user)) {
            return LeadTransfer::query()
                ->where('status', 'pending')
                ->count();
        }

        if (!$this->isSalesUser($user)) {
            return 0;
        }

        return LeadTransfer::query()
            ->where('status', 'pending')
            ->where(function ($query) use ($user) {
                $query
                    ->where(function ($pullRequest) use ($user) {
                        $pullRequest
                            ->whereColumn('requested_by', 'to_user_id')
                            ->where('from_user_id', $user->id);
                    })
                    ->orWhere(function ($ownerOffer) use ($user) {
                        $ownerOffer
                            ->whereColumn('requested_by', 'from_user_id')
                            ->where('to_user_id', $user->id);
                    });
            })
            ->count();
    }

    /**
     * Current owner, requested recipient, or Super Admin can approve,
     * depending on which side created the request.
     */
    public function accept(
        LeadTransfer $transfer,
        User $user
    ): void {
        $staleOwnershipMessage = null;

        DB::transaction(function () use (
            $transfer,
            $user,
            &$staleOwnershipMessage
        ) {
            $transfer = LeadTransfer::where(
                'id',
                $transfer->id
            )
                ->lockForUpdate()
                ->firstOrFail();

            if ($transfer->status !== 'pending') {
                throw ValidationException::withMessages([
                    'transfer' =>
                        'This transfer request has already been processed.',
                ]);
            }

            if (!$this->canRespondToTransfer($transfer, $user)) {
                throw ValidationException::withMessages([
                    'transfer' =>
                        $this->approvalDeniedMessage($transfer),
                ]);
            }

            $lead = Lead::where(
                'id',
                $transfer->lead_id
            )
                ->lockForUpdate()
                ->firstOrFail();

            /*
             * Protect against stale requests.
             */
            if (
                (string) $lead->representative_user_id
                !==
                (string) $transfer->from_user_id
            ) {
                $responseNote =
                    'Transfer automatically cancelled because lead ownership changed before approval.';

                $this->createTransferNote(
                    $lead,
                    $transfer,
                    $user,
                    'Cancelled',
                    $responseNote
                );

                $transfer->delete();

                $staleOwnershipMessage =
                    'Lead ownership has already changed. This request is no longer valid.';

                return;
            }

            $oldRepresentative =
                $lead->representative_user_id;

            /*
             * Assign to the requested recipient.
             */
            $lead->representative_user_id =
                $transfer->to_user_id;

            $lead->save();

            LeadAuditTrail::create([
                'id' =>
                    (string) Str::uuid(),

                'lead_id' =>
                    $lead->id,

                'field_name' =>
                    'representative_user_id',

                'old_value' =>
                    $oldRepresentative,

                'new_value' =>
                    $transfer->to_user_id,

                'changed_by' =>
                    $user->id,

                'created_at' =>
                    now(),
            ]);

            $this->createTransferNote(
                $lead,
                $transfer,
                $user,
                'Accepted',
                null,
                $transfer->to_user_id
            );

            $transfer->delete();
        });

        if ($staleOwnershipMessage) {
            throw ValidationException::withMessages([
                'transfer' =>
                    $staleOwnershipMessage,
            ]);
        }
    }

    /**
     * Current owner, requested recipient, or Super Admin can reject,
     * depending on which side created the request.
     */
    public function reject(
        LeadTransfer $transfer,
        User $user,
        ?string $note = null
    ): void {
        $staleOwnershipMessage = null;

        DB::transaction(function () use (
            $transfer,
            $user,
            $note,
            &$staleOwnershipMessage
        ) {
            $transfer = LeadTransfer::where(
                'id',
                $transfer->id
            )
                ->lockForUpdate()
                ->firstOrFail();

            if ($transfer->status !== 'pending') {
                throw ValidationException::withMessages([
                    'transfer' =>
                        'This transfer request has already been processed.',
                ]);
            }

            if (!$this->canRespondToTransfer($transfer, $user)) {
                throw ValidationException::withMessages([
                    'transfer' =>
                        $this->rejectionDeniedMessage($transfer),
                ]);
            }

            /*
             * Also protect rejection against stale ownership.
             */
            $lead = Lead::where(
                'id',
                $transfer->lead_id
            )
                ->lockForUpdate()
                ->firstOrFail();

            if (
                (string) $lead->representative_user_id
                !==
                (string) $transfer->from_user_id
            ) {
                $responseNote =
                    'Transfer automatically cancelled because lead ownership changed before rejection.';

                $this->createTransferNote(
                    $lead,
                    $transfer,
                    $user,
                    'Cancelled',
                    $responseNote
                );

                $transfer->delete();

                $staleOwnershipMessage =
                    'Lead ownership has already changed. This request is no longer valid.';

                return;
            }

            $this->createTransferNote(
                $lead,
                $transfer,
                $user,
                'Rejected',
                $note
            );

            $transfer->delete();
        });

        if ($staleOwnershipMessage) {
            throw ValidationException::withMessages([
                'transfer' =>
                    $staleOwnershipMessage,
            ]);
        }
    }

    /**
 * Directly assign/reassign a lead by Super Admin.
 *
 * This is different from the normal request/approval
 * transfer workflow.
 *
 * Returns information needed by the caller to complete
 * queued lead source handoff.
 */
public function claimUnassigned(Lead $lead, User $actor): array
{
    if (!$this->isSalesUser($actor) || (int) $actor->status !== 1) {
        throw ValidationException::withMessages(['transfer' => 'Only active Sales users can assign an unassigned lead to themselves.']);
    }

    return DB::transaction(function () use ($lead, $actor) {
        $result = $this->applyDirectAssignment($lead, $actor, $actor, true);
        $hasCompletedRide = $lead->leadFollowups()->where('status', LeadFollowup::STATUS_RIDE_COMPLETED)->exists();
        LeadFollowup::create([
            'id' => (string) Str::uuid(), 'lead_id' => $lead->id,
            'next_followup_date' => now(), 'followed_by' => $actor->id,
            'status' => $hasCompletedRide ? LeadFollowup::STATUS_SALES_FOLLOW_UP : LeadFollowup::STATUS_ACTIVE,
            'followup_note' => 'Unassigned lead assigned to self by ' . $actor->name . '.',
        ]);
        return $result;
    });
}

public function directAssign(
    Lead $lead,
    User $toUser,
    User $actor
): array {

    /*
     * Direct reassignment is restricted to Admin and Operations roles.
     */
    if (!$this->canDirectAssignLead($actor)) {

        throw ValidationException::withMessages([
            'transfer' =>
                'Only Admin or Operations can directly assign or transfer leads.',
        ]);
    }

    /*
     * Destination must be an active Sales user.
     */
    if (
        !$this->isSalesUser($toUser)
        ||
        (int) $toUser->status !== 1
    ) {

        throw ValidationException::withMessages([
            'transfer' =>
                'The selected representative must be an active Sales Manager or Sales Executive.',
        ]);
    }

    return $this->applyDirectAssignment($lead, $toUser, $actor);
}

private function applyDirectAssignment(Lead $lead, User $toUser, User $actor, bool $onlyUnassigned = false): array
{
    return DB::transaction(
        function () use (
            $lead,
            $toUser,
            $actor,
            $onlyUnassigned
        ) {

            /*
             * Lock ownership while changing it.
             */
            $lockedLead = Lead::where(
                    'id',
                    $lead->id
                )
                ->lockForUpdate()
                ->firstOrFail();

            if ($onlyUnassigned) {
                if (!empty($lockedLead->representative_user_id)) {
                    throw ValidationException::withMessages(['transfer' => 'This lead has already been assigned. Search again to see its current owner.']);
                }
                if (LeadTransfer::where('lead_id', $lockedLead->id)->where('status', 'pending')->lockForUpdate()->first()) {
                    throw ValidationException::withMessages(['transfer' => 'This lead has a pending transfer and cannot be assigned to yourself.']);
                }
            }

            /*
             * Nothing to change.
             */
            if (
                (string)
                    $lockedLead->representative_user_id
                ===
                (string) $toUser->id
            ) {

                return [
                    'changed' => false,
                    'was_queued' => false,
                    'queue_reason' => null,
                    'old_representative_id' =>
                        $lockedLead->representative_user_id,
                ];
            }

            $oldRepresentative =
                $lockedLead->representative_user_id;

            /*
             * Capture queue source before closing the queue.
             *
             * We preserve the original reason because it tells
             * us whether this came from WhatsApp, Email, IVR, etc.
             */
            $queuedItem =
                LeadAllocationQueue::query()
                    ->where(
                        'lead_id',
                        $lockedLead->id
                    )
                    ->where(
                        'status',
                        'queued'
                    )
                    ->orderByDesc(
                        'queued_at'
                    )
                    ->lockForUpdate()
                    ->first();

            $queueReason =
                $queuedItem
                    ? $queuedItem->reason
                    : null;

            /*
             * Any old pending transfer request becomes invalid
             * because Super Admin is changing ownership now.
             */
            $pendingTransfers = LeadTransfer::query()
                ->where('lead_id', $lockedLead->id)
                ->where('status', 'pending')
                ->lockForUpdate()
                ->get();

            foreach ($pendingTransfers as $pendingTransfer) {
                $this->createTransferNote(
                    $lockedLead,
                    $pendingTransfer,
                    $actor,
                    'Cancelled',
                    'Cancelled because Super Admin directly reassigned the lead.'
                );

                $pendingTransfer->delete();
            }

            /*
             * Change ownership.
             */
            $lockedLead->representative_user_id =
                $toUser->id;

            $lockedLead->save();

            /*
             * If this was waiting in auto allocation,
             * remove it from the live queue immediately.
             *
             * Preserve queue reason/source.
             */
            $queuedCount =
                LeadAllocationQueue::query()
                    ->where(
                        'lead_id',
                        $lockedLead->id
                    )
                    ->where(
                        'status',
                        'queued'
                    )
                    ->update([
                        'assigned_to' =>
                            $toUser->id,

                        'status' =>
                            'assigned',

                        'processed_at' =>
                            now(),
                    ]);

                    if ($queuedCount > 0) {

                    LeadAllocationLog::create([
                        'lead_id' =>
                            $lockedLead->id,

                        'salesperson_id' =>
                            $toUser->id,

                        'action' =>
                            'assigned',

                        'result' =>
                            'success',

                        'details' =>
                            $onlyUnassigned ? 'Unassigned lead claimed by ' . $actor->name : 'Assigned manually by Super Admin from lead queue',
                    ]);
                }

            /*
             * Keep ownership history.
             */
            LeadAuditTrail::create([
                'id' =>
                    (string)
                    Str::uuid(),

                'lead_id' =>
                    $lockedLead->id,

                'field_name' =>
                    'representative_user_id',

                'old_value' =>
                    $oldRepresentative,

                'new_value' =>
                    $toUser->id,

                'changed_by' =>
                    $actor->id,

                'created_at' =>
                    now(),
            ]);

            return [
                'changed' =>
                    true,

                'was_queued' =>
                    $queuedCount > 0,

                'queue_reason' =>
                    $queueReason,

                'old_representative_id' =>
                    $oldRepresentative,
            ];
        }
    );
}

public function recordDirectAssignmentFollowup(
    Lead $lead,
    User $toUser,
    User $actor,
    ?string $fromUserId = null
): LeadFollowup {
    if (!$this->canDirectAssignLead($actor)) {
        throw ValidationException::withMessages([
            'transfer' =>
                'Only Admin or Operations can record direct lead transfer follow-ups.',
        ]);
    }

    if (
        !$this->isSalesUser($toUser)
        ||
        (int) $toUser->status !== 1
    ) {
        throw ValidationException::withMessages([
            'transfer' =>
                'The selected representative must be an active Sales Manager or Sales Executive.',
        ]);
    }

    $fromUser = $fromUserId
        ? User::query()->find($fromUserId)
        : null;

    $transferredAt = now();

    return LeadFollowup::create([
        'id' =>
            (string) Str::uuid(),

        'lead_id' =>
            $lead->id,

        'next_followup_date' =>
            $transferredAt,

        'followup_note' =>
            implode(PHP_EOL, [
                'Lead transferred by Super Admin.',
                'From: ' . (
                    optional($fromUser)->name
                    ?: 'Unassigned'
                ),
                'To: ' . $toUser->name,
                'Transferred at: '
                    . $transferredAt->format('d-M-Y h:i A')
                    . ' IST',
                'Transferred by: ' . $actor->name,
            ]),

        'followed_by' =>
            $toUser->id,

        'status' =>
            1,
    ]);
}

    private function createTransferNote(
        Lead $lead,
        LeadTransfer $transfer,
        ?User $actor,
        string $outcome,
        ?string $responseNote = null,
        ?string $followedBy = null
    ): void {
        $marker = '[LEAD TRANSFER:' . $transfer->id . ']';

        $alreadyExists = LeadFollowup::query()
            ->where('lead_id', $lead->id)
            ->where(
                'followup_note',
                'like',
                '%' . $marker . '%'
            )
            ->exists();

        if ($alreadyExists) {
            return;
        }

        $fromUser = User::query()
            ->find($transfer->from_user_id);

        $toUser = User::query()
            ->find($transfer->to_user_id);

        $requestedBy = User::query()
            ->find($transfer->requested_by);

        $processedAt = now();

        $noteLines = [
            $marker,
            'Lead Transfer ' . $outcome,
            'Transferred From: ' . (optional($fromUser)->name ?: 'Unknown'),
            'Requested For: ' . (optional($toUser)->name ?: 'Unknown'),
            'Requested By: ' . (optional($requestedBy)->name ?: 'Unknown'),
            'Processed By: ' . (optional($actor)->name ?: 'System'),
            'Reason: ' . (
                trim((string) $transfer->reason) !== ''
                    ? trim((string) $transfer->reason)
                    : '-'
            ),
            'Processed Date: '
                . $processedAt
                    ->copy()
                    ->timezone('Asia/Kolkata')
                    ->format('d-m-Y H:i'),
        ];

        if ($responseNote !== null && trim($responseNote) !== '') {
            $noteLines[] =
                'Response Note: ' . trim($responseNote);
        }

        LeadFollowup::create([
            'id' =>
                (string) Str::uuid(),

            'lead_id' =>
                $lead->id,

            'next_followup_date' =>
                $processedAt,

            'followup_note' =>
                implode(PHP_EOL, $noteLines),

            'followed_by' =>
                $followedBy ?: $actor?->id,

            'status' =>
                1,
        ]);
    }

    private function canRespondToTransfer(
        LeadTransfer $transfer,
        User $user
    ): bool {
        if ($this->isSuperAdmin($user)) {
            return true;
        }

        if ($this->requiresRecipientApproval($transfer)) {
            return (string) $transfer->to_user_id
                ===
                (string) $user->id;
        }

        return (string) $transfer->from_user_id
            ===
            (string) $user->id;
    }

    private function requiresRecipientApproval(
        LeadTransfer $transfer
    ): bool {
        return (string) $transfer->requested_by
            ===
            (string) $transfer->from_user_id;
    }

    private function approvalDeniedMessage(
        LeadTransfer $transfer
    ): string {
        if ($this->requiresRecipientApproval($transfer)) {
            return 'Only the requested recipient or Super Admin can approve this transfer.';
        }

        return 'Only the current lead owner or Super Admin can approve this transfer.';
    }

    private function rejectionDeniedMessage(
        LeadTransfer $transfer
    ): string {
        if ($this->requiresRecipientApproval($transfer)) {
            return 'Only the requested recipient or Super Admin can reject this transfer.';
        }

        return 'Only the current lead owner or Super Admin can reject this transfer.';
    }

    private function isSalesUser(User $user): bool
    {
        if (!$user->userType) {
            return false;
        }

        return in_array(
            $user->userType->user_type,
            UserType::SALES_ROLES,
            true
        );
    }

    private function isSuperAdmin(User $user): bool
    {
        return $user->authorizationRole() === UserType::SUPER_ADMIN;
    }

    public function canDirectAssignLead(User $user): bool
    {
        $role = $user?->authorizationRole();

        return $role === UserType::SUPER_ADMIN
            || in_array($role, UserType::ADMIN_ROLES, true)
            || in_array($role, UserType::OPERATIONS_ROLES, true);
    }
}
