<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\LeadFollowup;
use App\Models\SalesExecutiveAssignment;
use App\Models\Target;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use App\Services\Sales\SalesBookingCohortService;

class TargetIncentiveService
{
    private array $ledgers = [];
    private array $teams = [];

    public function forTarget(Target $target): array
    {
        return $this->calculate($target, $target->incentive_enabled && $target->status === 'active'
            ? $this->ledger((int) $target->year, (int) $target->month) : collect());
    }

    public function calculate(Target $target, Collection $ledger): array
    {
        if (!$target->incentive_enabled || $target->status !== 'active') {
            return ['sales_amount' => 0.0, 'incentive' => 0.0];
        }
        $basis = $target->incentive_basis;
        $owner = (string) $target->sales_executive_id;
        $amount = $this->eligibleSales($target, $ledger)->sum('amount');

        if ($basis === 'team') {
            $ownSales = $ledger->where('owner', $owner)->sum('amount');
            $teamSales = max(0, $amount - $ownSales);
            $ownIncentive = round($ownSales * (float) $target->incentive_multiplier, 2);
            $teamIncentive = round($teamSales * (float) $target->incentive_team_multiplier, 2);
            return ['sales_amount' => round($amount, 2), 'own_sales' => round($ownSales, 2), 'team_sales' => round($teamSales, 2),
                'own_incentive' => $ownIncentive, 'team_incentive' => $teamIncentive, 'incentive' => round($ownIncentive + $teamIncentive, 2)];
        }
        return ['sales_amount' => round($amount, 2), 'incentive' => round($amount * (float) $target->incentive_multiplier, 2)];
    }

    public function eligibleSales(Target $target, Collection $ledger): Collection
    {
        $basis = $target->incentive_basis;
        $team = $basis === 'team' ? $this->team((string) $target->sales_executive_id) : [(string) $target->sales_executive_id];
        $productIds = $target->incentive_product_ids ?? [];
        return $ledger->filter(function ($sale) use ($basis, $team, $productIds) {
            if ($basis === 'company') {
                return !$productIds || (bool) array_intersect($productIds, $sale['products']);
            }
            return in_array($sale['owner'], $team, true);
        });
    }

    public function primeTeams(Collection $managerIds): void
    {
        $assignments = SalesExecutiveAssignment::active()->whereIn('manager_id', $managerIds)
            ->get(['manager_id', 'sales_executive_id'])->groupBy('manager_id');
        foreach ($managerIds as $manager) {
            $this->teams[(string) $manager] = $assignments->get($manager, collect())->pluck('sales_executive_id')
                ->push($manager)->map(fn ($id) => (string) $id)->unique()->values()->all();
        }
    }

    protected function team(string $manager): array
    {
        return $this->teams[$manager] ??= SalesExecutiveAssignment::active()->forManager($manager)
            ->pluck('sales_executive_id')->push($manager)->map(fn ($id) => (string) $id)->unique()->values()->all();
    }

    public function ledger(int $year, int $month): Collection
    {
        $key = "$year-$month";
        if (isset($this->ledgers[$key])) return $this->ledgers[$key];
        $from = Carbon::create($year, $month, 1)->startOfDay();
        return $this->ledgers[$key] = $this->ledgerForPeriod($from, $from->copy()->endOfMonth());
    }

   
public function ledgerForPeriod(Carbon $from, Carbon $to): Collection
{
    $paidLeadIds = app(SalesBookingCohortService::class)
        ->leadIdsForPeriod($from, $to);

    $ledger = collect();

    // One sale per booking, attributed to the month
    // of the first approved payment.
    Lead::whereIn('id', $paidLeadIds)
        ->select(['id', 'representative_user_id', 'product_ids'])
        ->chunkById(250, function ($leads) use ($ledger) {
            $ids = $leads->pluck('id');

            $qualifying = LeadFollowup::whereIn('lead_id', $ids)
            ->whereIn('status', LeadFollowup::salesAmountStatuses())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->unique('lead_id')
            ->keyBy('lead_id');

        $pricingSnapshots = LeadFollowup::latestPricingSnapshotsForLeads(
            $ids
        );

            $refunds = DB::table('lead_refunds')
                ->join(
                    'lead_followups',
                    'lead_followups.id',
                    '=',
                    'lead_refunds.lead_followup_id'
                )
                ->whereIn('lead_followups.lead_id', $ids)
                ->whereIn('lead_refunds.status', [1, 2])
                ->groupBy('lead_followups.lead_id')
                ->selectRaw(
                    'lead_followups.lead_id,
                     SUM(lead_refunds.refund_amount) AS refunded'
                )
                ->pluck('refunded', 'lead_id');

            foreach ($leads as $lead) {
                $eligibleFollowup = $qualifying->get($lead->id);

                if (!$eligibleFollowup) {
                    continue;
                }

                $followup = $pricingSnapshots->get($lead->id)
                    ?? $eligibleFollowup;

                // if (!$followup) {
                //     continue;
                // }

                $ledger->push([
                    'lead_id' => (string) $lead->id,
                    'owner' => (string) $lead->representative_user_id,
                    'products' => $lead->product_ids_array,
                    'amount' => SalesAmountCalculator::salesAmountForFollowup(
                        $followup,
                        (float) $refunds->get($lead->id, 0)
                    ),
                ]);
            }
        });

    return $ledger;
}

}
