<?php

namespace App\Services;

use App\Models\LeadFollowup;
use App\Models\PaymentAuditTrail;
use App\Models\LeadRefund;
use Carbon\Carbon;

class ExceptionalOpenCases
{
    public function rows(
        ?string $fromDate = null,
        ?string $toDate = null
    ) {
        $query = LeadFollowup::with([
            'enquiry.client',
            'enquiry.rideSegments',
        ]);

        if ($fromDate && $toDate) {
            $query->whereBetween('created_at', [
                Carbon::parse($fromDate)->startOfDay(),
                Carbon::parse($toDate)->endOfDay(),
            ]);
        } elseif ($fromDate) {
            $query->where(
                'created_at', '>=',
                Carbon::parse($fromDate)->startOfDay()
            );
        } elseif ($toDate) {
            $query->where(
                'created_at', '<=',
                Carbon::parse($toDate)->endOfDay()
            );
        }

        $history = LeadFollowup::with([
            'enquiry.client',
            'enquiry.rideSegments',
        ])->whereIn(
            'lead_id',
            (clone $query)->select('lead_id')
        );

        if ($toDate) {
            $history->where(
                'created_at', '<=',
                Carbon::parse($toDate)->endOfDay()
            );
        }

        $allPayments = $history
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $ids = $allPayments->pluck('id');

        $auditsByFollowup = PaymentAuditTrail::query()
            ->whereIn('lead_followup_id', $ids)
            ->get([
                'lead_followup_id',
                'paid_amount',
                'payment_status',
            ])
            ->groupBy('lead_followup_id');

        $auditedFollowupIds = PaymentAuditTrail::withReversed()
            ->whereIn('lead_followup_id', $ids)
            ->pluck('lead_followup_id')
            ->map(fn ($id) => (string) $id)
            ->flip();

        $refundsByFollowup = LeadRefund::query()
            ->whereIn('lead_followup_id', $ids)
            ->get()
            ->keyBy('lead_followup_id');

        return $allPayments
            ->groupBy('lead_id')
            ->map(function ($group) use (
                $auditsByFollowup,
                $refundsByFollowup,
                $auditedFollowupIds
            ) {
                $sorted = $group->sortByDesc('created_at')->values();
                $latest = $sorted->first();

                $client = $latest->enquiry->client ?? null;
                $ride = $latest->enquiry->rideSegments->first() ?? null;

                $priced = $sorted->first(function ($f) {
                    return isset($f->total_amount)
                        && (
                            (float) $f->total_amount > 0
                            || (
                                (float) $f->total_amount === 0.0
                                && $f->pricing_revision === true
                            )
                        );
                });

                $effective = $priced ?: $latest;
                $total = (float) ($effective->total_amount ?? 0);

                $legacyReceived = (float) $group->sum(
                    fn ($f) => (float) ($f->received_amount ?? 0)
                );

                $audits = $group->flatMap(
                    fn ($f) => $auditsByFollowup->get(
                        $f->id,
                        collect()
                    )
                );

                $approvedTotal = (float) $audits
                    ->where(
                        'payment_status',
                        PaymentAuditTrail::STATUS_APPROVED
                    )
                    ->sum('paid_amount');

                $hasAudit = $audits->isNotEmpty()
                    || $group->contains(
                        fn ($f) => isset(
                            $auditedFollowupIds[(string) $f->id]
                        )
                    );

                $received = $hasAudit
                    ? $approvedTotal
                    : $legacyReceived;

                $refund = $refundsByFollowup->get($effective->id);

                return (object) [
                    'followup_id' => $effective->id,
                    'lead_id' => $latest->lead_id,
                    'first_name' => $client->name ?? '',
                    'phone_number' => $client->contact_number ?? '',
                    'email' => $client->email ?? '',
                    'from_date' => $ride->from_date ?? null,
                    'total_amount' => $total,
                    'explicit_zero_price' =>
                        $total === 0.0
                        && $effective->pricing_revision === true,
                    'received_amount' => $received,
                    'received_amount_approved' => $approvedTotal,
                    'balance' => $total - $received,
                    'service_ids' => $effective->service_ids,
                    'has_refund_note' => (bool) $refund,
                    'refund_id' => $refund?->id,
                    'added_to_sales' =>
                        (bool) $effective->added_to_sales,
                    'created_at' => $latest->created_at,
                ];
            })
            ->filter(function ($item) {
                return (float) $item->received_amount
                    > $item->total_amount
                    && (
                        $item->total_amount > 0
                        || $item->explicit_zero_price
                    );
            })
            ->values();
    }

    public function pendingCount(): int
    {
        return $this->rows()
            ->filter(
                fn ($row) =>
                    !$row->added_to_sales
                    && !$row->has_refund_note
            )
            ->count();
    }
}