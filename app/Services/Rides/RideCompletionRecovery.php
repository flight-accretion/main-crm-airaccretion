<?php

namespace App\Services\Rides;

use App\Models\{Invoice, Lead, LeadFollowup, LeadRide, OperationCase, ReviewConversation, RideCompletionWork, User, Voucher};
use App\Services\ActivityAuditService;
use App\Services\AirpointsIntegrationService;
use App\Services\Operations\VendorBillFollowupService;
use App\Services\Review\ReviewWorkflowService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class RideCompletionRecovery
{
    private const STEPS = [
        'invoice' => 'invoice generation',
        'review' => 'post-ride review',
        'vendor' => 'vendor follow-up',
        'airpoints' => 'Airpoints',
    ];

    public function record(LeadFollowup $completion, LeadRide $ride, string $actorId, float $amount): RideCompletionWork
    {
        return RideCompletionWork::create([
            'id' => (string) $completion->id,
            'lead_id' => $completion->lead_id,
            'ride_id' => $ride->id,
            'actor_id' => $actorId,
            'voucher_id' => $ride->enquiry->vouchers()->first()?->id,
            'total_amount' => $amount,
        ]);
    }

    public function run(string $id): array
    {
        // Counts every pass (inline or scheduled) so scheduled retries stay bounded.
        RideCompletionWork::whereKey($id)->whereNull('finished_at')->increment('recovery_attempts');
        foreach (self::STEPS as $step => $label) {
            try {
                if ($step === 'airpoints') {
                    $this->reconcileAirpoints($id);
                } else {
                    $this->runLocalStep($id, $step);
                }
            } catch (Throwable $e) {
                Log::error('Ride completion step failed', ['completion_id' => $id, 'step' => $step, 'exception' => $e::class]);
            }
        }
        return DB::transaction(function () use ($id) {
            $work = RideCompletionWork::whereKey($id)->lockForUpdate()->firstOrFail();
            $warnings = [];
            foreach (self::STEPS as $step => $label) {
                if (!$work->getAttribute($step.'_done_at')) {
                    $warnings[] = $label;
                }
            }
            if (!$warnings && !$work->finished_at) {
                $work->finished_at = now();
                $work->save();
            }
            return [
                'completion_warnings' => $warnings,
                'airpoints_sync' => $work->airpoints_result,
                'invoice' => $work->invoice_number ? [
                    'invoice_id' => $work->invoice_number,
                    'redirect_url' => route('admin.account.invoices').'?status=1',
                ] : null,
            ];
        });
    }

    private function runLocalStep(string $id, string $step): void
    {
        DB::transaction(function () use ($id, $step) {
            $work = RideCompletionWork::whereKey($id)->lockForUpdate()->firstOrFail();
            $column = $step.'_done_at';
            if ($work->getAttribute($column)) {
                return;
            }

            $lead = Lead::whereKey($work->lead_id)->lockForUpdate()->firstOrFail();
            if ($step === 'invoice') {
                $work->invoice_number = $this->invoice($work, $lead)?->invoice_id;
            } elseif ($step === 'review') {
                $reviews = OperationCase::where('lead_id', $lead->id)->where('type', OperationCase::TYPE_REVIEW);
                $hasClosedReview = (clone $reviews)->whereNotNull('completed_at')->exists();
                $hasOpenReview = $reviews->whereNull('completed_at')->where('status', '!=', OperationCase::STATUS_COMPLETED)->exists();
                if (!ReviewConversation::where('lead_id', $lead->id)->exists() && (!$hasClosedReview || $hasOpenReview)) {
                    app(ReviewWorkflowService::class)->startForCompletedRide($lead);
                }
            } else {
                $ride = LeadRide::where('lead_id', $lead->id)->findOrFail($work->ride_id);
                app(VendorBillFollowupService::class)->createForCompletedRide($ride, User::findOrFail($work->actor_id));
            }
            $work->setAttribute($column, now());
            $work->save();
        });
    }

    private function invoice(RideCompletionWork $work, Lead $lead): ?Invoice
    {
        if (!$work->voucher_id) {
            return null;
        }
        $voucher = Voucher::whereKey($work->voucher_id)->where('lead_id', $lead->id)->lockForUpdate()->firstOrFail();
        $existing = Invoice::where('voucher_id', $voucher->id)->first();
        if ($existing) {
            return $existing;
        }

        $invoice = Invoice::create([
            'id' => Str::uuid(),
            'invoice_id' => Invoice::nextInvoiceNumber(),
            'voucher_id' => $voucher->id,
            'company_name' => $lead->client?->company_name ?: null,
            'gst_number' => $lead->client?->gst_number ?: null,
            'billing_address' => $lead->client?->address,
            'status' => 1,
        ]);
        app(ActivityAuditService::class)->record('invoice', 'generated', $invoice, [],
            ['invoice_number' => $invoice->invoice_id, 'amount' => null, 'status' => $invoice->status],
            ['lead_id' => $lead->id, 'client_id' => $lead->client_id, 'voucher_id' => $voucher->id,
                'completed_by' => $work->actor_id]);
        return $invoice;
    }

    private function reconcileAirpoints(string $id): void
    {
        $work = RideCompletionWork::findOrFail($id);
        if ($work->airpoints_done_at) {
            return;
        }
        $provider = app(AirpointsIntegrationService::class);
        $sync = $provider->checkRideSynced($work->ride_id);
        if (!($sync['success'] ?? false) || !is_bool($sync['synced'] ?? null)) {
            $this->storeAirpoints($id, ['success' => false, 'message' => 'Unable to verify existing Airpoints credits.']);
            return;
        }
        if ($sync['synced']) {
            $this->storeAirpoints($id, ['success' => true, 'point_claim_id' => $sync['point_claim_id'] ?? null]);
            return;
        }

        if ($work->airpoints_attempted_at) {
            // A submission was already sent and its outcome is unknown: never resubmit automatically.
            $this->storeAirpoints($id, ['success' => false, 'message' => 'Airpoints submission requires reconciliation.']);
            return;
        }

        $ride = LeadRide::where('lead_id', $work->lead_id)->findOrFail($work->ride_id);
        // Commit the reservation before the outbound request. A worker seeing it may reconcile,
        // but cannot issue another claim because delivery of the first request may be uncertain.
        $reserved = RideCompletionWork::whereKey($id)->whereNull('airpoints_attempted_at')->whereNull('airpoints_done_at')
            ->update(['airpoints_attempted_at' => now()]);
        if (!$reserved) {
            $this->storeAirpoints($id, ['success' => false, 'message' => 'Airpoints submission requires reconciliation.']);
            return;
        }

        $result = $provider->processCompletedRide($ride, (float) $work->total_amount, (string) $work->actor_id);
        $this->storeAirpoints($id, ($result['success'] ?? false) ? [
            'success' => true,
            'point_claim_id' => data_get($result, 'point_claim.point_claim_id'),
            'points_awarded' => $result['points_awarded'] ?? null,
        ] : ['success' => false, 'message' => 'Airpoints submission requires reconciliation.']);
    }

    private function storeAirpoints(string $id, array $result): void
    {
        DB::transaction(function () use ($id, $result) {
            $work = RideCompletionWork::whereKey($id)->lockForUpdate()->firstOrFail();
            if ($work->airpoints_done_at) {
                return;
            }
            $work->airpoints_result = $result;
            if ($result['success'] ?? false) {
                $work->airpoints_done_at = now();
            }
            $work->save();
        });
    }
}
