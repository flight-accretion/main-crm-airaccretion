<?php

namespace App\Services\Rides;

use App\Models\LeadFollowup;
use App\Models\LeadRefund;
use App\Models\LeadVendorPayment;
use App\Models\PaymentAuditTrail;
use App\Models\CustomerRefundSettlement;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Collection;
use Carbon\CarbonInterface;

class RideRefundStatusService
{
    public function forLeadIds(Collection $leadIds): array
    {
        $ids = $leadIds->filter()->unique()->values()->all();

        if (empty($ids)) {
            return [];
        }

        $followups = LeadFollowup::query()
            ->whereIn('lead_id', $ids)
            ->get(['id', 'lead_id']);

        $followupIds = $followups->pluck('id')->all();
        $followupLeadMap = $followups->pluck('lead_id', 'id');

        $refunds = empty($followupIds)
            ? collect()
            : LeadRefund::query()
                ->whereIn('lead_followup_id', $followupIds)
                ->get()
                ->groupBy(function ($refund) use ($followupLeadMap) {
                    return (string) $followupLeadMap->get(
                        $refund->lead_followup_id
                    );
                });

        $payments = empty($followupIds)
            ? collect()
            : PaymentAuditTrail::query()
                ->whereIn('lead_followup_id', $followupIds)
                ->where(
                    'payment_status',
                    PaymentAuditTrail::STATUS_APPROVED
                )
                ->get(['lead_followup_id', 'paid_amount'])
                ->groupBy(function ($payment) use ($followupLeadMap) {
                    return (string) $followupLeadMap->get(
                        $payment->lead_followup_id
                    );
                });

        $vendorPayments = LeadVendorPayment::query()
            ->with(['vendorPayments', 'vendorRefunds'])
            ->whereIn('lead_id', $ids)
            ->get()
            ->groupBy('lead_id');

        // The migration may not yet be installed on an environment during a
        // staged release. In that case retain the existing LeadRefund view.
        $customerSettlements = Schema::hasTable('customer_refund_settlements')
            && Schema::hasTable('customer_refund_transactions')
            ? CustomerRefundSettlement::with('transactions')
                ->whereIn('lead_id', $ids)
                ->get()
                ->keyBy('lead_id')
            : collect();

        $customerWorkflow = app(CustomerRefundWorkflowService::class);

        $result = [];

        foreach ($ids as $leadId) {
            $key = (string) $leadId;

            $approvedAmount = round(
                (float) $payments->get($key, collect())->sum('paid_amount'),
                2
            );

            $result[$key] = [
                'customer' => $customerSettlements->has($key)
                    ? $this->settlementStatus(
                        $customerWorkflow->position(
                            null,
                            $customerSettlements->get($key),
                            CustomerRefundWorkflowService::cents($approvedAmount)
                        ),
                        $customerSettlements->get($key)
                    )
                    : $this->customerStatus(
                        $refunds->get($key, collect()),
                        $approvedAmount
                    ),

                'vendor' => $this->vendorStatus(
                    $vendorPayments->get($key, collect())
                ),
            ];
        }

        return $result;
    }

    /**
     * Display only: true when a lead carries customer or vendor refund history
     * (an assessment, settlement or refund record), so the card keeps showing it
     * after the booking leaves Cancelled (e.g. a restored Ride Completed status).
     */
    public static function hasRefundHistory(array $display): bool
    {
        $noHistory = ['No Payment Received', 'No Vendor Settlement', 'Assessment Pending'];
        foreach (['customer', 'vendor'] as $side) {
            $label = $display[$side]['label'] ?? null;
            if ($label !== null && !in_array($label, $noHistory, true)) {
                return true;
            }
        }

        return false;
    }

    /** @param array $position CustomerRefundWorkflowService::position() */
    private function settlementStatus(
        array $position,
        CustomerRefundSettlement $settlement
    ): array
    {
        $latestTransaction = $settlement->transactions
            ->sortByDesc('created_at')
            ->first();

        return $this->display(
            $position['status'],
            $this->toneFor($position),
            (float) $position['outstanding'],
            $latestTransaction?->created_at ?: $settlement->assessed_at,
            $position
        );
    }

    private function toneFor(array $position): string
    {
        if ($position['stale']) return 'warning';
        if ((float) $position['assessed'] <= 0) return 'neutral';
        if ((float) $position['outstanding'] <= 0) return 'success';
        return (float) $position['paid'] > 0 ? 'info' : 'warning';
    }

    private function display(
        string $label,
        string $tone = 'neutral',
        float $due = 0,
        ?CarbonInterface $activityAt = null,
        ?array $position = null
    ): array {
        $result = [
            'label' => $label,
            'tone' => $tone,
            'due' => round(max(0, $due), 2),
            'date' => $activityAt?->format('d M Y, H:i'),
        ];
        if ($position !== null) {
            // Distinct figures (shared rule); 'due' stays the outstanding balance.
            $result['assessed'] = round((float) $position['assessed'], 2);
            $result['paid'] = round((float) $position['paid'], 2);
            $result['outstanding'] = round((float) $position['outstanding'], 2);
        }

        return $result;
    }

    private function customerStatus(
        Collection $refunds,
        float $approvedAmount
    ): array {
        if ($refunds->isEmpty()) {
            return $approvedAmount <= 0
                ? $this->display('No Payment Received')
                : $this->display('Assessment Pending', 'warning');
        }

        // Current customer workflow stores a single LeadRefund
        // per follow-up. Prefer the most recent record for display.
        $refund = $refunds->sortByDesc('created_at')->first();
        $activityAt = $refund->updated_at ?: $refund->created_at;

        // Same shared rule as the Refund Queue and refund invoice.
        $position = app(CustomerRefundWorkflowService::class)->position(
            $refund,
            null,
            CustomerRefundWorkflowService::cents($approvedAmount)
        );
        $status = (int) $refund->status;
        $tone = $position['stale'] ? 'warning' : ([0 => 'warning', 1 => 'info', 2 => 'success', 3 => 'neutral'][$status] ?? 'warning');
        if ((float) $position['assessed'] <= 0) {
            $tone = 'neutral';
        }
        $label = in_array($status, [0, 1, 2, 3], true) || (float) $position['assessed'] <= 0
            ? $position['status']
            : 'Assessment Pending';

        $due = $label === 'Assessment Pending' ? 0.0 : (float) $position['outstanding'];

        return $this->display($label, $tone, $due, $activityAt, $position);
    }

    private function vendorStatus(Collection $payments): array
    {
        if ($payments->isEmpty()) {
            return $this->display('No Vendor Settlement');
        }

        $totalDue = 0;
        $totalRefunded = 0;
        $hasSettlement = false;
        $hasUncompletedRecord = false;
        $latestActivityAt = null;

        foreach ($payments as $payment) {
            if ($payment->cancellation_amount === null) {
                continue;
            }

            $hasSettlement = true;

            // Existing LeadVendorPayment financial accessors.
            $totalDue += (float) $payment->vendor_refund_due;
            $totalRefunded += (float) $payment->total_refunded;
            $latestActivityAt = $this->latestDate(
                $latestActivityAt,
                $payment->updated_at
            );

            foreach ($payment->vendorRefunds as $refund) {
                $latestActivityAt = $this->latestDate(
                    $latestActivityAt,
                    $refund->completed_at ?: $refund->updated_at ?: $refund->created_at
                );

                if (
                    (int) $refund->status !==
                    \App\Models\VendorRefund::STATUS_COMPLETED
                    &&
                    !$refund->no_refund_required
                ) {
                    $hasUncompletedRecord = true;
                }
            }
        }

        if (!$hasSettlement) {
            return $this->display('Assessment Pending', 'warning');
        }

        $totalDue = round($totalDue, 2);

        if ($totalDue > 0) {
            return $totalRefunded > 0
                ? $this->display(
                    'Partially Refunded',
                    'info',
                    $totalDue,
                    $latestActivityAt
                )
                : $this->display(
                    'Refund Pending',
                    'warning',
                    $totalDue,
                    $latestActivityAt
                );
        }

        if ($hasUncompletedRecord) {
            return $this->display('Refund Processing', 'info', 0, $latestActivityAt);
        }

        if ($totalRefunded > 0) {
            return $this->display('Refunded', 'success', 0, $latestActivityAt);
        }

        return $this->display('No Refund Required', 'neutral', 0, $latestActivityAt);
    }

    private function latestDate(
        ?CarbonInterface $current,
        ?CarbonInterface $candidate
    ): ?CarbonInterface {
        if (!$candidate) {
            return $current;
        }

        return !$current || $candidate->gt($current) ? $candidate : $current;
    }
}
