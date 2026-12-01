<?php

namespace App\Services\Operations;

use App\Models\{Lead, LeadFollowup, LeadRefund, LeadRide, OperationCase, OperationCaseActivity, Target, User, UserType, VendorRefund};
use App\Services\Kpi\KpiDashboardService;
use App\Services\TargetIncentiveService;

class OperationsHomeService
{
    public function forUser(User $actor, ?string $caseBucket = null): array
    {
        $actor->loadMissing('userType');
        $role = $actor->authorizationRole();
        // Match the existing Operations call dashboard's manager/team scope.
        $team = in_array($role, [...UserType::ADMIN_ROLES, UserType::OPERATIONS_MANAGER, UserType::SENIOR_OPERATIONS_MANAGER], true);
        $personalKpi = in_array($role, UserType::OPERATIONS_ROLES, true);
        $today = now()->startOfDay();
        $tomorrow = $today->copy()->addDay();
        $cases = OperationCase::query();
        if (!$team) $cases->where('assigned_to', $actor->id);
        $open = (clone $cases)->whereNull('completed_at')->where('status', '!=', OperationCase::STATUS_COMPLETED);
        $leads = Lead::query();
        if (!$team) {
            $leads->where(fn ($query) => $query
                ->whereHas('activeOperationsAssignment', fn ($assignment) => $assignment->where('operations_user_id', $actor->id))
                ->orWhereIn('id', (clone $open)->select('lead_id')));
        }
        $rides = LeadRide::query()
        ->active()
        ->whereIn('lead_id', (clone $leads)->select('id'))
            ->whereHas('enquiry.vouchers')->whereLeadNotCancelled()
            ->where(fn ($query) => $query->whereNull('is_tba')->orWhere('is_tba', false));
        $nextRide = (clone $rides)->where('from_date', '>=', now())->oldest('from_date')->orderBy('id')->first();
        $todayRides = (clone $rides)->where('from_date', '>=', $today)->where('from_date', '<', $tomorrow)->count();
        // latestFollowup() orders rows but its existence query can still match old statuses.
        $latestStatus = fn ($followup) => $followup->where('lead_followups.id', function ($latest) {
            $latest->select('latest.id')->from('lead_followups as latest')
                ->whereColumn('latest.lead_id', 'lead_followups.lead_id')
                ->orderByDesc('latest.created_at')->orderByDesc('latest.id')->limit(1);
        });
        $unconfirmed = (clone $rides)->whereBetween('from_date', [now(), now()->addHours(48)])
            ->whereHas('enquiry', fn ($query) => $query->whereDoesntHave('leadFollowups', fn ($followup) => $latestStatus($followup)->where('status', LeadFollowup::STATUS_CONFIRMED)))->count();
        // Use the first recorded service date; never reset the approved 90-day clock.
        $expiring = (clone $open)->where('type', OperationCase::TYPE_RESCHEDULE)
            ->where('metadata->reschedule->state', 'open')->get(['id', 'metadata'])->filter(function ($case) {
                $date = data_get($case->metadata, 'reschedule.original.from_date');
                if (!$date) return false;
                $window = app(RescheduleTrackingService::class)->window($date);
                return $window['days_left'] >= 0 && $window['days_left'] <= 10;
            })->count();
        $oldest = (clone $open)->with('lead.client')->oldest('opened_at')->orderBy('id')->limit(5)->get();
        $vendor = (clone $open)->where('type', OperationCase::TYPE_VENDOR_FOLLOWUP);
        $calls = (clone $open)->where('type', OperationCase::TYPE_CUSTOMER_CALL);
        $review = (clone $open)->where('type', OperationCase::TYPE_REVIEW)
            ->whereHas('reviewConversation', fn ($conversation) => $conversation->whereNotNull('initial_message_sent_at')->where('customer_replied', false));
        $activities = OperationCaseActivity::query()->with(['case.lead.client', 'user'])
            ->whereIn('operation_case_id', (clone $cases)->select('id'))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(5)->get();
        $caseRows = null;
        if ($caseBucket) {
            $selection = (clone $open)->with('lead.client');
            if ($caseBucket === 'due') $this->whereDueToday($selection, $today, $tomorrow);
            if ($caseBucket === 'recent') $selection->where('opened_at', '>=', $today->copy()->subDay());
            if ($caseBucket === 'week') $selection->where('opened_at', '>=', $today->copy()->subDays(7))->where('opened_at', '<', $today->copy()->subDay());
            if ($caseBucket === 'older') $selection->where('opened_at', '<', $today->copy()->subDays(7));
            $caseRows = $selection->oldest('opened_at')->orderBy('id')->paginate(25)->withQueryString();
        }
        // Preserve legacy refund exposure while calculating
// settlement-linked refunds from actual outstanding amounts.
$legacyCustomerQuery = LeadRefund::query()
    ->where('status', 1)
    ->whereHas('leadFollowup', function ($followup) use ($leads) {
        $followup->whereIn(
            'lead_id',
            (clone $leads)->select('id')
        );
    });

$hasTwoStepRefunds =
    \Illuminate\Support\Facades\Schema::hasTable(
        'customer_refund_settlements'
    )
    && \Illuminate\Support\Facades\Schema::hasTable(
        'customer_refund_transactions'
    );

if ($hasTwoStepRefunds) {
    $legacyCustomerQuery->whereNotIn(
        'id',
        \App\Models\CustomerRefundSettlement::query()
            ->select('lead_refund_id')
    );
}

$customerRefund = (float) $legacyCustomerQuery
    ->sum('refund_amount');

if ($hasTwoStepRefunds) {
    \App\Models\CustomerRefundSettlement::query()
        ->whereIn(
            'lead_id',
            (clone $leads)->select('id')
        )
        ->with('transactions')
        ->orderBy('id')
        ->chunk(200, function ($settlements) use (&$customerRefund) {
            $workflow = app(
                \App\Services\Rides\CustomerRefundWorkflowService::class
            );

            foreach ($settlements as $settlement) {
                $snapshot = $workflow->snapshot($settlement);

                $customerRefund += (float) $snapshot['remaining'];
            }
        });
}

$customerRefund = round($customerRefund, 2);
        $vendorRefund = VendorRefund::whereIn('lead_id', (clone $leads)->select('id'))
            ->where(fn ($query) => $query->whereNull('status')->orWhere('status', '!=', VendorRefund::STATUS_COMPLETED))->sum('refund_amount');
       
        $partPaid = (clone $leads)
            ->whereIn(
                'id',
                (clone $rides)
                    ->whereBetween('from_date', [
                        now()->startOfDay(),
                        now()->addDays(7)->endOfDay(),
                    ])
                    ->select('lead_id')
            )
            ->with([
                'leadFollowups' => function ($query) {
                    $query
                        ->with('paymentAuditTrail')
                        ->orderByDesc('created_at')
                        ->orderByDesc('id');
                },
            ])
            ->get()
            ->map(function ($lead) {
                $followups = $lead->leadFollowups;

               // Use the latest valid pricing revision, including explicit zero.
                $pricingSnapshot = LeadFollowup::latestPricingSnapshot(
                    (string) $lead->id
                );

                $totalAmount = $pricingSnapshot !== null
                    ? (float) $pricingSnapshot->total_amount
                    : 0.0;

                $approvedReceived = $followups
                    ->flatMap(
                        fn ($followup) =>
                            $followup->paymentAuditTrail
                    )
                    ->where(
                        'payment_status',
                        \App\Models\PaymentAuditTrail::STATUS_APPROVED
                    )
                    ->sum('paid_amount');

                $approvedReceived = round(
                    (float) $approvedReceived,
                    2
                );

                $totalAmount = round($totalAmount, 2);

                return [
                    'lead_id' => $lead->id,
                    'total' => $totalAmount,
                    'received' => $approvedReceived,
                    'balance' => max(
                        0,
                        $totalAmount - $approvedReceived
                    ),
                ];
            })
            ->filter(
                fn ($booking) =>
                    $booking['total'] > 0
                    && $booking['received'] > 0
                    && $booking['received'] < $booking['total']
            )
            ->values();
        $kpi = ['day' => null, 'month' => null];
        if ($personalKpi) {
            $kpi['day'] = app(KpiDashboardService::class)->forUser($actor, now(), $today)['overall_score'] ?? null;
            $kpi['month'] = app(KpiDashboardService::class)->forUser($actor, now(), now()->startOfMonth())['overall_score'] ?? null;
        }
        $incentive = ['status' => $personalKpi ? 'not_configured' : 'not_selected', 'amount' => null];
        if ($personalKpi) {
            $targets = Target::where('sales_executive_id', $actor->id)->where('year', now()->year)
                ->where('month', now()->month)->where('status', 'active')->limit(2)->get();
            if ($targets->count() > 1) {
                $incentive['status'] = 'duplicate';
            } elseif ($targets->first()?->incentive_enabled) {
                $incentive = ['status' => 'configured', 'amount' => (float) app(TargetIncentiveService::class)->forTarget($targets->first())['incentive']];
            }
        }

        return compact('team', 'personalKpi', 'todayRides', 'nextRide', 'unconfirmed', 'expiring', 'oldest', 'activities', 'caseRows', 'caseBucket', 'customerRefund', 'vendorRefund', 'kpi', 'incentive') + [
            'partPaidCount' => $partPaid->count(),
            'partPaidBalance' => $partPaid->sum('balance'),
            'openCount' => (clone $open)->count(),
            'dueToday' => $this->whereDueToday(clone $open, $today, $tomorrow)->count(),
            'nextDue' => (clone $open)->where('next_followup_at', '>=', now())->where('next_followup_at', '<', $tomorrow)->min('next_followup_at'),
            'age' => [
                'recent' => (clone $open)->where('opened_at', '>=', $today->copy()->subDay())->count(),
                'week' => (clone $open)->where('opened_at', '>=', $today->copy()->subDays(7))->where('opened_at', '<', $today->copy()->subDay())->count(),
                'older' => (clone $open)->where('opened_at', '<', $today->copy()->subDays(7))->count(),
            ],
            'vendorCount' => (clone $vendor)->count(),
            'vendorOverdue' => (clone $vendor)->where('next_followup_at', '<', $today)->count(),
            'vendorOldest' => (clone $vendor)->min('opened_at'),
            'reviewCount' => (clone $review)->count(),
            'reviewOldest' => (clone $review)->min('opened_at'),
            'callsCount' => (clone $calls)->count(),
            'callsOldest' => (clone $calls)->min('opened_at'),
        ];
    }

    /** Include un-dated open cases in today's follow-up work queue. */
    private function whereDueToday($query, $today, $tomorrow)
    {
        return $query->where(function ($due) use ($today, $tomorrow) {
            $due->where(function ($dated) use ($today, $tomorrow) {
                $dated->where('next_followup_at', '>=', $today)
                    ->where('next_followup_at', '<', $tomorrow);
            })->orWhereNull('next_followup_at');
        });
    }
}
