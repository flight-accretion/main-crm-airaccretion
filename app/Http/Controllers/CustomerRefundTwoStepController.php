<?php

namespace App\Http\Controllers;

use App\Models\CustomerRefundSettlement;
use App\Models\CustomerRefundTransaction;
use App\Models\Lead;
use App\Models\LeadRefund;
use App\Models\LeadRide;
use App\Models\UserType;
use App\Services\ActivityAuditService;
use App\Services\Rides\CustomerRefundWorkflowService as Workflow;
use App\Services\Rides\NoRideRefundService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use App\Support\RefundApproval;

class CustomerRefundTwoStepController extends Controller
{
    private function authorizeUser(): void
    {
        $user = auth()->user();
        abort_unless($user, 401);
        $role = optional($user->userType)->user_type;
        $allowed = array_merge(
            UserType::ADMIN_ROLES ?? [],
            UserType::ACCOUNTS_ROLES ?? [],
            UserType::OPERATIONS_ROLES ?? []
        );
        abort_unless(in_array($role, $allowed, true) || $role === UserType::OWNER, 403);
    }

private function canCorrectRefund(): bool
{
    $role = auth()->user()?->authorizationRole();

    return in_array($role, array_merge(
        UserType::ADMIN_ROLES,
        UserType::ACCOUNTS_ROLES,
        UserType::OPERATIONS_ROLES
    ), true);
}

private function authorizeCorrection(): void
{
    $this->authorizeUser();

    abort_unless($this->canCorrectRefund(), 403);
}

    /**
     * The ride a refund is opened from, or for a booking without a ride record
     * only its lead (id is null; no ride is created).
     *
     * @return LeadRide|object{id: null, lead_id: string}
     */
    private function ride($rideId): object
    {
        if (request()->route('leadId') !== null) {
            return (object) ['id' => null, 'lead_id' => (string) app(NoRideRefundService::class)->open((string) $rideId)->id];
        }

        return LeadRide::findOrFail($rideId);
    }

    private function currentCancelledFollowup(Lead $lead)
    {
        $current = app(\App\Services\LeadStatusTransitionService::class)->currentCancelledFollowup($lead);

        if (!$current) {
            throw ValidationException::withMessages([
                'ride' => ['The booking must be Cancelled before its refund can be processed.'],
            ]);
        }

        return $current;
    }

    private function rideCompleted(Lead $lead): bool
    {
        return app(\App\Services\LeadStatusTransitionService::class)->displayedBusinessStatus($lead)
            === \App\Models\LeadFollowup::STATUS_RIDE_COMPLETED;
    }

    /** Ordinary assessment editing needs a refund due; changed customer cash still needs a reassessment. */
    private function assessmentLock(?CustomerRefundSettlement $settlement, int $paid): ?string
    {
        return $settlement
            && Workflow::cents($settlement->refund_due) === 0
            && Workflow::cents($settlement->approved_paid) === $paid
                ? 'No Refund Required. This cancellation is locked because no refund is due on it.'
                : null;
    }

    /**
     * Approval state of the linked refund, for the Ride Status payment form.
     * After the ride is completed only an explicit approval allows payment.
     */
    private function approvalState(?CustomerRefundSettlement $settlement, bool $rideCompleted = false): ?array
    {
        $refund = $settlement ? LeadRefund::find($settlement->lead_refund_id) : null;

        if (!$refund) {
            return null;
        }

        $noRefund = Workflow::cents($settlement->refund_due) === 0;

        return [
            'status' => $noRefund ? null : $refund->approval_status,
            'label' => $noRefund ? 'No Refund Required' : RefundApproval::label($refund->approval_status),
            'payment_block' => $noRefund ? null : RefundApproval::blockReason($refund, $rideCompleted),
        ];
    }

    private function assertMatchingDuplicatePayment(CustomerRefundTransaction $transaction, array $data): void
    {
        $samePayment = Workflow::cents($transaction->amount) === Workflow::cents($data['amount'])
            && (string) $transaction->refund_type === (string) $data['refund_type']
            && optional($transaction->refund_date)->format('Y-m-d') === $data['refund_date']
            && trim((string) $transaction->remarks) === trim((string) ($data['remarks'] ?? ''));

        abort_unless(
            $samePayment,
            409,
            'Request ID has already been used for a different refund payment.'
        );
    }

    public function show(string $rideId, Workflow $workflow)
    {
        $this->authorizeUser();
        $ride = $this->ride($rideId);
        $lead = Lead::findOrFail($ride->lead_id);
        // Assessment is read-only on a completed ride; an approved refund can still be paid.
        $readOnly = $this->rideCompleted($lead);
        if (!$readOnly) {
            $this->currentCancelledFollowup($lead);
        }
        $settlement = CustomerRefundSettlement::with('transactions')
            ->where('lead_id', $lead->id)->first();
        $paid = $workflow->approvedPaidForFollowups($lead->leadFollowups()->pluck('id'));
        // Load existing customer refund records.
$legacyRefunds = LeadRefund::whereIn(
    'lead_followup_id',
    $lead->leadFollowups()->pluck('id')
)
->orderByDesc('created_at')
->orderByDesc('id')
->get();

$legacy = $legacyRefunds->isNotEmpty();

        if ($readOnly && !$settlement && !$legacy) {
            $this->currentCancelledFollowup($lead);
        }

$oldRefund = $legacyRefunds->count() === 1
    ? $legacyRefunds->first()
    : null;

// Only an unpaid, pending historical assessment can be adopted.
$safeLegacy = $oldRefund
    && (int) $oldRefund->status === 0
    && in_array(
        $oldRefund->approval_status,
        [null, 'pending'],
        true
    )
    && empty($oldRefund->refund_type)
    && empty($oldRefund->refund_proof)
    && empty($oldRefund->refund_invoice_id)
    && Workflow::cents($oldRefund->original_amount) === $paid
    && Workflow::cents($oldRefund->refund_amount) >= 0
    && Workflow::cents($oldRefund->refund_amount) <= $paid
    && trim((string) $oldRefund->refund_reason) !== '';

        // Saved values must remain visible even when editing is blocked.
        $legacyValues = $oldRefund ? [
            'original_amount' => $oldRefund->original_amount,

            'cancellation_amount' => Workflow::money(
                max(
                    0,
                    Workflow::cents($oldRefund->original_amount)
                        - Workflow::cents($oldRefund->refund_amount)
                )
            ),

            'refund_due' => $oldRefund->refund_amount,
            'reason' => $oldRefund->refund_reason,
            'status' => (int) $oldRefund->status,
            'approval_status' => $oldRefund->approval_status,
        ] : null;

        $canCorrectPayment = $this->canCorrectRefund();

        return response()->json([
            'success' => true,
            'approved_paid' => Workflow::money($paid),
            'settlement' => $settlement ? $workflow->snapshot($settlement) : null,
            'approval' => $this->approvalState($settlement, $readOnly),
            'assessment_lock' => $this->assessmentLock($settlement, $paid),
            'legacy_blocked' => !$settlement && $legacy && !$safeLegacy,
            'legacy_values' => !$settlement
                ? $legacyValues
                : null,

            'legacy_adoptable' => !$readOnly && !$settlement && (bool) $safeLegacy,
            'read_only' => $readOnly,

            'can_correct_payment' => !$readOnly && $canCorrectPayment,

            'message' => $readOnly
                ? ($settlement && Workflow::cents($workflow->snapshot($settlement)['remaining']) > 0
                    ? 'The ride is completed. The saved cancellation is locked; an approved refund can still be paid.'
                    : 'Saved refund history is read-only while the ride is completed.')
                : (!$settlement && $legacy
                ? (
                    $safeLegacy
                        ? 'Customer cancellation details are already saved. Review the details below and select Confirm Saved Cancellation to continue refund processing.'
                        : 'Customer refund details are already recorded. You can view them below. Please ask Accounts to review this record before making changes.'
                )
                : null),
        ]);
    }

    public function assessment(Request $request, string $rideId, Workflow $workflow)
    {
        $this->authorizeUser();
        $data = $request->validate([
            'cancellation_amount' => ['required', 'numeric', 'min:0'],
            'reason' => ['required', 'string', 'max:4000'],
        ]);
        $ride = $this->ride($rideId);

        $assessmentEdit = null;
        $result = DB::transaction(function () use ($ride, $workflow, $data, &$assessmentEdit) {
            $lead = Lead::whereKey($ride->lead_id)->lockForUpdate()->firstOrFail();
            $followup = $this->currentCancelledFollowup($lead);
            $paid = $workflow->approvedPaidForFollowups($lead->leadFollowups()->pluck('id'));
            $charge = Workflow::cents($data['cancellation_amount']);
            if ($charge > $paid) {
                throw ValidationException::withMessages([
                    'cancellation_amount' => ['Cancellation charge cannot exceed approved customer payments.'],
                ]);
            }
            $due = $paid - $charge;
            $settlement = CustomerRefundSettlement::where('lead_id', $lead->id)
                ->lockForUpdate()->first();

           if (!$settlement) {

                $oldRefunds = LeadRefund::whereIn(
                    'lead_followup_id',
                    $lead->leadFollowups()->pluck('id')
                )
                ->lockForUpdate()
                ->get();

                if ($oldRefunds->isNotEmpty()) {

                    $oldRefund = $oldRefunds->count() === 1
                        ? $oldRefunds->first()
                        : null;

                    $matches = $oldRefund
                        && (int) $oldRefund->status === 0
                        && in_array(
                            $oldRefund->approval_status,
                            [null, 'pending'],
                            true
                        )
                        && empty($oldRefund->refund_type)
                        && empty($oldRefund->refund_proof)
                        && empty($oldRefund->refund_invoice_id)
                        && Workflow::cents($oldRefund->original_amount) === $paid
                        && Workflow::cents($oldRefund->refund_amount) === $due
                        && trim((string) $oldRefund->refund_reason)
                            === trim($data['reason']);

                    if (!$matches) {
                        throw ValidationException::withMessages([
                            'refund' => [
                                'Saved refund details differ or require Accounts review. Existing refund was not changed.',
                            ],
                        ]);
                    }

                    // Reuse the same historical refund ID.
                    // No new LeadRefund record is created.
                    $refund = $oldRefund;

                } else {

                    // New cancellation assessment.
                    $refund = LeadRefund::create([
                        'id' => (string) Str::uuid(),
                        'lead_followup_id' => $followup->id,
                        'original_amount' => Workflow::money($paid),
                        'refund_amount' => Workflow::money($due),
                        'refund_reason' => $data['reason'],
                        'status' => $due === 0 ? 2 : 0,
                    ]);
                }
                $settlement = CustomerRefundSettlement::create([
                    'id' => (string) Str::uuid(),
                    'lead_id' => $lead->id,
                   'lead_followup_id' => $refund->lead_followup_id,
                    'lead_refund_id' => $refund->id,
                    'approved_paid' => Workflow::money($paid),
                    'cancellation_amount' => Workflow::money($charge),
                    'refund_due' => Workflow::money($due),
                    'reason' => $data['reason'],
                    'assessed_by' => auth()->id(),
                    'assessed_at' => now(),
                ]);
            } else {
                // Locked with the settlement so a concurrent payment/correction
                // cannot change the picture between this check and the update.
                $transactions = CustomerRefundTransaction::where(
    'settlement_id',
    $settlement->id
)->lockForUpdate()->get(['id', 'amount', 'reversed_at']);

// Reassessment is allowed only when NO effective refund payment survives:
// every historical transaction has been corrected through the audited
// correction workflow (reversed_at set). Corrected rows, reasons, actors and
// timestamps are kept untouched. If effective refund cash exists, block:
// no additional partial-payment workflow is enabled here.
$effectiveRefunded = $transactions->whereNull('reversed_at')
    ->sum(fn ($t) => Workflow::cents($t->amount));
if ($effectiveRefunded > 0 || $transactions->whereNull('reversed_at')->isNotEmpty()) {
    throw ValidationException::withMessages([
        'refund' => [
            'Refund payment history exists. Use the audited correction workflow.'
        ],
    ]);
}
$correctedCount = $transactions->count();

$refund = LeadRefund::whereKey(
    $settlement->lead_refund_id
)->lockForUpdate()->firstOrFail();

// A zero-refund assessment may have status 2 even
// though no refund payment was ever processed.
// Do not treat that alone as an actual payment.
$isZeroRefundAssessment =
    Workflow::cents($settlement->refund_due) === 0;

if (
    (int) $refund->status === 2 &&
    !$isZeroRefundAssessment
) {
    throw ValidationException::withMessages([
        'refund' => [
            'Completed refund cannot be reopened through assessment editing.'
        ],
    ]);
}
                $assessmentEdit = [
                    'corrected_refund_payments' => $correctedCount,
                    'old' => [
                        'approved_paid' => $settlement->approved_paid,
                        'cancellation_amount' => $settlement->cancellation_amount,
                        'refund_due' => $settlement->refund_due,
                        'reason' => $settlement->reason,
                    ],
                    'new' => [
                        'approved_paid' => Workflow::money($paid),
                        'cancellation_amount' => Workflow::money($charge),
                        'refund_due' => Workflow::money($due),
                        'reason' => $data['reason'],
                    ],
                ];
                $assessmentChanged =
                Workflow::cents($settlement->approved_paid) !== $paid
                || Workflow::cents($settlement->cancellation_amount) !== $charge
                || Workflow::cents($settlement->refund_due) !== $due
                || trim((string) $settlement->reason) !== trim($data['reason']);

            if ($assessmentChanged && ($lock = $this->assessmentLock($settlement, $paid))) {
                throw ValidationException::withMessages(['refund' => [$lock]]);
            }

            $approvalReset = $assessmentChanged
                && RefundApproval::available('lead_refunds')
                && $refund->approval_status !== RefundApproval::PENDING;

            if ($approvalReset) {
                $assessmentEdit['old']['approval_status'] = $refund->approval_status;
                $assessmentEdit['old']['approval_note'] = $refund->approval_note;
                $assessmentEdit['new']['approval_status'] = RefundApproval::PENDING;
            }
                $refundUpdate = [
                'original_amount' => Workflow::money($paid),
                'refund_amount' => Workflow::money($due),
                'refund_reason' => $data['reason'],
                'status' => $due === 0 ? 2 : 0,
            ];

            if ($approvalReset) {
                $refundUpdate = array_merge($refundUpdate, RefundApproval::resetAttributes($refund));
            }

            $refund->update($refundUpdate);
                $settlement->update([
                    'approved_paid' => Workflow::money($paid),
                    'cancellation_amount' => Workflow::money($charge),
                    'refund_due' => Workflow::money($due),
                    'reason' => $data['reason'],
                    'assessed_by' => auth()->id(),
                    'assessed_at' => now(),
                ]);
            }
            return $workflow->snapshot($settlement->fresh('transactions'));
        }, 3);

        if ($assessmentEdit) {
            app(ActivityAuditService::class)->record(
                'customer_refund',
                'assessment_updated',
                CustomerRefundSettlement::where('lead_id', $ride->lead_id)->first(),
                $assessmentEdit['old'],
                $assessmentEdit['new'],
                ['lead_id' => $ride->lead_id, 'ride_id' => $ride->id,
                    'corrected_refund_payments' => $assessmentEdit['corrected_refund_payments']]
            );
        }

        // Preserve Operations refund queue visibility used by the legacy workflow.
       $this->syncCustomerRefundCase($ride, $workflow);
        $saved = CustomerRefundSettlement::where('lead_id', $ride->lead_id)->first();
        return response()->json([
            'success' => true,
            'settlement' => $result,
            'approval' => $this->approvalState($saved),
            'assessment_lock' => $this->assessmentLock($saved, Workflow::cents($saved->approved_paid)),
        ]);
    }

    public function payment(Request $request, string $rideId, Workflow $workflow)
    {
        $this->authorizeUser();
        $data = $request->validate([
            'request_id' => ['required', 'uuid'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'refund_type' => ['required', 'string', 'max:100'],
            'refund_date' => ['required', 'date'],
            'refund_proof' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:2048'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ]);
        $ride = $this->ride($rideId);
        $storedProof = null;
        $notificationTransactionId = null;
        try {
            // Duplicate request IDs must not result in a second refund payment.
            $existing = CustomerRefundTransaction::where('request_id', $data['request_id'])->first();
            if ($existing) {
                $settlement = CustomerRefundSettlement::findOrFail($existing->settlement_id);
                abort_unless((string) $settlement->lead_id === (string) $ride->lead_id, 409);
                $this->assertMatchingDuplicatePayment($existing, $data);
                return response()->json(['success' => true, 'duplicate' => true, 'settlement' => $workflow->snapshot($settlement)]);
            }

            $storedProof = $request->file('refund_proof')->store('customer-refunds', 'public');
            if (!$storedProof) {
                throw ValidationException::withMessages([
                    'refund_proof' => [
                        'Refund proof could not be uploaded. Please try again. No refund payment was recorded.',
                    ],
                ]);
            }
            $paymentResult = DB::transaction(function () use (
            $ride,
            $data,
            $storedProof,
            $workflow
        ) {
                $lead = Lead::whereKey($ride->lead_id)->lockForUpdate()->firstOrFail();
                // A refund approved for a cancelled booking stays payable after the ride
                // is completed. The ride status itself is never changed here.
                $rideCompleted = $this->rideCompleted($lead);
                if (!$rideCompleted) {
                    $this->currentCancelledFollowup($lead);
                }
                $settlement = CustomerRefundSettlement::where('lead_id', $lead->id)
                    ->lockForUpdate()->first();
                if (!$settlement) {
                    if ($rideCompleted) {
                        $this->currentCancelledFollowup($lead);
                    }
                    throw ValidationException::withMessages(['refund' => ['Save Step 1 first.']]);
                }
                $duplicate = CustomerRefundTransaction::where('request_id', $data['request_id'])->first();
                if ($duplicate) {
                    abort_unless((string) $duplicate->settlement_id === (string) $settlement->id, 409);
                    $this->assertMatchingDuplicatePayment($duplicate, $data);
                    return [
                    'snapshot' => $workflow->snapshot(
                        $settlement->fresh('transactions')
                    ),
                    'transaction_id' => null,
                    'duplicate' => true,
                ];
                }
                // Assessment is not payment: money goes out only on an approved
                // refund. Checked under the same lead lock the decision takes.
                $refund = LeadRefund::whereKey($settlement->lead_refund_id)->lockForUpdate()->firstOrFail();
                $due = Workflow::cents($settlement->refund_due);
                if ($due > 0 && ($reason = RefundApproval::blockReason($refund, $rideCompleted))) {
                    throw ValidationException::withMessages(['refund' => [$reason]]);
                }

                $paid = CustomerRefundTransaction::where('settlement_id', $settlement->id)
                    ->whereNull('reversed_at')
                    ->get(['amount'])->sum(fn ($t) => Workflow::cents($t->amount));
                $amount = Workflow::cents($data['amount']);
                // Stale-assessment guard (under the lead + settlement locks): the saved
                // refund_due is only valid while current effective approved customer
                // cash still equals the cash it was assessed on. A later payment
                // reversal (or new approval) makes it stale; block and require a
                // fresh Step 1 assessment. Saved assessment and prior refund payments
                // are never modified here.
                $currentPaid = $workflow->approvedPaidForFollowups($lead->leadFollowups()->pluck('id'));
                if ($currentPaid !== Workflow::cents($settlement->approved_paid)) {
                    throw ValidationException::withMessages(['refund' => [sprintf(
                        'Approved customer payments changed after this refund was assessed (assessed on Rs.%s, now Rs.%s). Reassess Step 1 before recording a refund payment.',
                        number_format(Workflow::cents($settlement->approved_paid) / 100, 2, '.', ''),
                        number_format($currentPaid / 100, 2, '.', '')
                    )]]);
                }
                // Never refund more than current effective cash less the agreed charge.
                $supportable = max(0, $currentPaid - Workflow::cents($settlement->cancellation_amount));
                $due = min($due, $supportable);
                $outstanding = $due - $paid;
                if ($outstanding <= 0) {
                    // Completed (or nothing due): a refund can never be paid twice.
                    throw ValidationException::withMessages(['amount' => ['No refund is outstanding. The customer refund is already completed or no refund is due.']]);
                }
                // Approved policy: a customer refund is ONE payment of the full
                // refundable (outstanding) amount. Arbitrary partial amounts are
                // rejected; historical partial installments stay untouched.
                if ($amount !== $outstanding) {
                    throw ValidationException::withMessages(['amount' => [sprintf(
                        'Customer refund must be paid in full in one payment: Rs.%s. Partial or higher amounts are not accepted.',
                        number_format($outstanding / 100, 2, '.', '')
                    )]]);
                }
                $newPayment = CustomerRefundTransaction::create([
                    'id' => (string) Str::uuid(),
                    'settlement_id' => $settlement->id,
                    'request_id' => $data['request_id'],
                    'amount' => Workflow::money($amount),
                    'refund_type' => $data['refund_type'],
                    'refund_date' => $data['refund_date'],
                    'refund_proof' => $storedProof,
                    'remarks' => $data['remarks'] ?? null,
                    'created_by' => auth()->id(),
                ]);
                // Send a notification only for a newly recorded payment.
            //    $notificationTransactionId = (string) $newPayment->id;
                $refund->update([
                    // refund_amount remains the assessed TOTAL due, not this installment.
                    'status' => ($paid + $amount >= $due) ? 2 : 1,
                    'refund_type' => $data['refund_type'],
                    'refund_date' => $data['refund_date'],
                    'refund_proof' => $storedProof,
                ]);
                return [
                'snapshot' => $workflow->snapshot(
                    $settlement->fresh('transactions')
                ),
                'transaction_id' => (string) $newPayment->id,
                'duplicate' => false,
            ];
            }, 3);

            $snapshot = $paymentResult['snapshot'];
            $notificationTransactionId = $paymentResult['transaction_id'];

            // The transaction has committed.
            // For a concurrent duplicate, its newly uploaded proof
            // is unused and can now be removed safely.
            if ($paymentResult['duplicate']) {
               if ($storedProof) {
    try {
        $deleted = Storage::disk('public')->delete($storedProof);

        if (!$deleted) {
            \Log::warning('Unused refund proof deletion failed', [
                'proof_path' => $storedProof,
                'ride_id' => $rideId,
                'request_id' => $data['request_id'],
                'reason' => 'duplicate_payment',
            ]);
        }
    } catch (\Throwable $cleanupException) {
        \Log::warning('Unused refund proof deletion exception', [
            'proof_path' => $storedProof,
            'ride_id' => $rideId,
            'error' => $cleanupException->getMessage(),
        ]);
    }

    $storedProof = null;
}
            } else {
                // The committed transaction now owns this proof.
                // Do not remove it if later notification/case sync fails.
                $storedProof = null;
            }

           $this->syncCustomerRefundCase($ride, $workflow);

            // Notification delivery must never prevent a recorded refund payment.
            // Reuse the established customer-only sender so notification-master
            // recipients and customer/vendor contact isolation remain consistent.
            if ($notificationTransactionId !== null) {
            $this->queueCustomerRefundNotifications(
                $ride->id === null ? null : (string) $ride->id,
                $notificationTransactionId,
                (string) $ride->lead_id
            );
        }

            return response()->json([
                'success' => true,
                'settlement' => $snapshot,
                'approval' => $this->approvalState(CustomerRefundSettlement::where('lead_id', $ride->lead_id)->first()),
            ]);
        } catch (\Throwable $exception) {
           if ($storedProof) {
    try {
        if (!Storage::disk('public')->delete($storedProof)) {
            \Log::warning('Refund proof rollback cleanup failed', [
                'proof_path' => $storedProof,
                'ride_id' => $rideId,
                'request_id' => $data['request_id'],
            ]);
        }
    } catch (\Throwable $cleanupException) {
        \Log::warning('Refund proof rollback cleanup exception', [
            'proof_path' => $storedProof,
            'ride_id' => $rideId,
            'error' => $cleanupException->getMessage(),
        ]);
    }
}
            throw $exception;
        }
    }

    private function syncCustomerRefundCase(
    object $ride,
    Workflow $workflow
): void {
    try {
        DB::transaction(function () use ($ride, $workflow) {
            // Serialize case synchronization with assessment/payment.
            $lead = Lead::query()
                ->whereKey($ride->lead_id)
                ->lockForUpdate()
                ->firstOrFail();

            $settlement = CustomerRefundSettlement::query()
                ->where('lead_id', $lead->id)
                ->lockForUpdate()
                ->first();

            if (!$settlement) {
                return;
            }

            // Always derive the case state from the latest ledger.
            $snapshot = $workflow->snapshot(
                $settlement->fresh('transactions')
            );

            $caseService = app(
                \App\Services\Operations\OperationCaseService::class
            );

            $openCase = \App\Models\OperationCase::query()
                ->where('lead_id', $lead->id)
                ->where('type', 'refund')
                ->whereNull('completed_at')
                ->lockForUpdate()
                ->first();

            if ((float) $snapshot['remaining'] > 0) {
                // Preserve existing case and its ownership/status.
                if (!$openCase) {
                    $caseService->open(
                        $lead,
                        'refund',
                        array_filter([
                            'source' => 'customer_two_step',
                            'ride_id' => (string) $ride->id,
                        ]),
                        (string) auth()->id()
                    );
                }

                return;
            }

            // Zero outstanding: never open a pending refund case. The open case
            // is shared with the vendor refund, so it stays open until that is done.
            app(\App\Services\Operations\RefundCaseCompletionService::class)->completeIfSettled(
                (string) $lead->id,
                auth()->user(),
                'Customer refund paid in full.'
            );
        }, 3);
    } catch (\Throwable $e) {
        \Log::warning(
            'Could not synchronize customer refund Operations case',
            [
                'ride_id' => $ride->id,
                'error' => $e->getMessage(),
            ]
        );
    }
}

    private function queueCustomerRefundNotifications(
    ?string $rideId,
    string $transactionId,
    string $leadId
): void {
    app()->terminating(function () use ($rideId, $transactionId, $leadId) {
        try {
            $response = app(RideController::class)
                ->sendRefundEmail(
                    request(),
                    $rideId,
                    $transactionId,
                    // Only a booking without a ride is resolved by its lead.
                    $rideId === null ? $leadId : null
                );


$payload = $response->getData(true);

$failed = $response->getStatusCode() >= 300
    || ($payload['success'] ?? false) !== true;

if ($failed) {
    \Log::warning(
        'Customer refund notification was not fully accepted',
        [
            'ride_id' => $rideId,
            'transaction_id' => $transactionId,
            'http_status' => $response->getStatusCode(),
            'channels' => $payload['channels'] ?? [],
            'errors' => $payload['errors'] ?? [],
        ]
    );
} else {
    \Log::info(
        'Customer refund notification requests accepted',
        [
            'ride_id' => $rideId,
            'transaction_id' => $transactionId,
            'channels' => $payload['channels'] ?? [],
        ]
    );
}
            } catch (\Throwable $exception) {
                \Log::warning('Customer refund notification failed (refund payment remains saved)', [
                    'ride_id' => $rideId,
                    'error' => $exception->getMessage(),
                ]);
            }
        });
    }

    public function correctPayment(Request $request, string $rideId, Workflow $workflow)
    {
        $this->authorizeCorrection();
        $data = $request->validate([
            'transaction_id' => ['required', 'uuid'],
            'reason' => ['required', 'string', 'max:2000'],
        ]);
        $ride = $this->ride($rideId);

        $snapshot = DB::transaction(function () use ($ride, $data, $workflow) {
            $lead = Lead::whereKey($ride->lead_id)->lockForUpdate()->firstOrFail();
            $status = app(\App\Services\LeadStatusTransitionService::class)->displayedBusinessStatus($lead);
            if ($status === \App\Models\LeadFollowup::STATUS_RIDE_COMPLETED) {
                throw ValidationException::withMessages(['refund' => 'Saved refund history is read-only while the ride is completed.']);
            }
            $settlement = CustomerRefundSettlement::where('lead_id', $lead->id)
                ->lockForUpdate()->firstOrFail();
            $transaction = CustomerRefundTransaction::whereKey($data['transaction_id'])
                ->where('settlement_id', $settlement->id)->lockForUpdate()->firstOrFail();

            $current = $workflow->snapshot($settlement->fresh('transactions'));
            if (Workflow::cents($current['remaining']) === 0) {
                throw ValidationException::withMessages(['refund' => ['Completed customer refunds cannot be changed. Contact Accounts for a formal correction.']]);
            }
            if ($transaction->reversed_at) {
                throw ValidationException::withMessages(['refund' => ['This refund payment has already been corrected.']]);
            }

            $transaction->update([
                'reversed_at' => now(),
                'reversed_by' => auth()->id(),
                'reversal_reason' => $data['reason'],
            ]);
            app(ActivityAuditService::class)->record(
                'customer_refund', 'payment_reversed_for_correction', $transaction,
                ['amount' => $transaction->amount, 'method' => $transaction->refund_type],
                ['reversal_reason' => $data['reason']],
                ['lead_id' => $lead->id, 'ride_id' => $ride->id]
            );

            return $workflow->snapshot($settlement->fresh('transactions'));
        }, 3);

        return response()->json([
            'success' => true,
            'message' => 'Payment marked for correction. Record the replacement payment with the correct details.',
            'settlement' => $snapshot,
        ]);
    }
}
