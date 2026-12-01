<?php

namespace App\Services\Incentives;

use App\Models\Target;
use App\Services\Sales\SalesAchievementService;

/**
 * The one authoritative Incentive Eligibility Slab gate (approved rules 1-11).
 *
 * - The gate is the recipient's OWN live achievement for the target's own
 *   month/year from SalesAchievementService. Team or company sales never
 *   unlock it, and the persisted (possibly stale) targets.achieved_amount is
 *   never read.
 * - Unlocks only when own achievement >= a positive slab and the assigned
 *   target is positive. A null/zero/missing slab or a zero target stays locked.
 * - The gate decides only WHETHER incentive is earned. The payout base,
 *   multipliers and rounding stay in TargetIncentiveService (rules 8-9).
 *
 * Every Earned Incentive consumer reaches this through
 * TargetIncentiveService::calculate(), so all screens and exports agree.
 */
class IncentiveEligibilityService
{
    public const STATUS_UNLOCKED = 'unlocked';
    public const STATUS_BELOW_SLAB = 'below_slab';
    public const STATUS_MISSING_SLAB = 'missing_slab';
    public const STATUS_ZERO_TARGET = 'zero_target';
    public const STATUS_DISABLED = 'disabled';
    public const STATUS_INVALID_SLAB = 'invalid_slab';

    private SalesAchievementService $achievement;

    /** @var array<string, float> own achievement memo keyed by "owner|year|month" */
    private array $ownAchievement = [];

    public function __construct(SalesAchievementService $achievement)
    {
        $this->achievement = $achievement;
    }

    /**
     * @return array{status: string, unlocked: bool, slab_amount: ?float, own_achieved: ?float, shortfall: ?float}
     */
    public function evaluate(Target $target): array
    {
        $slab = $target->incentive_eligibility_slab_amount === null
            ? null
            : round((float) $target->incentive_eligibility_slab_amount, 2);

        if (!$target->incentive_enabled || $target->status !== 'active') {
            return $this->result(self::STATUS_DISABLED, $slab, null);
        }

        $own = $this->ownAchievement($target);

        if ($slab === null || $slab <= 0) {
            return $this->result(self::STATUS_MISSING_SLAB, $slab, $own);
        }

        if ((float) $target->target_amount <= 0) {
            return $this->result(self::STATUS_ZERO_TARGET, $slab, $own);
        }

        // A stored slab above the assigned target is an invalid configuration
        // (saves reject it, but legacy/imported rows may hold one). Stay locked
        // and flag it for review; never repair the saved record here.
        if ((int) round($slab * 100) > (int) round((float) $target->target_amount * 100)) {
            return $this->result(self::STATUS_INVALID_SLAB, $slab, $own);
        }

        // Compare in paise so 899999.995-style float noise can never unlock.
        $unlocked = (int) round($own * 100) >= (int) round($slab * 100);

        return $this->result($unlocked ? self::STATUS_UNLOCKED : self::STATUS_BELOW_SLAB, $slab, $own);
    }

    /**
     * Load own achievement for many targets with one query set per period,
     * so screens and exports do not grow queries per employee. Values are
     * identical to the per-target lookup in evaluate().
     */
    public function prime(iterable $targets, bool $includeInactive = false): void
    {
        $periods = [];
        foreach ($targets as $target) {
            if (!$includeInactive && (!$target->incentive_enabled || $target->status !== 'active')) {
                continue;
            }
            $periods[(int) $target->year . '-' . (int) $target->month][] = (string) $target->sales_executive_id;
        }

        foreach ($periods as $period => $owners) {
            [$year, $month] = array_map('intval', explode('-', $period));
            $owners = array_values(array_filter(array_unique($owners), fn ($owner) => !isset($this->ownAchievement[$owner . '|' . $year . '|' . $month])));
            if (!$owners) {
                continue;
            }
            $from = \Carbon\Carbon::create($year, $month, 1)->startOfMonth();
            $amounts = $this->achievement->amountsByUserForPeriod($from, $from->copy()->endOfMonth(), $owners);
            foreach ($owners as $owner) {
                $this->ownAchievement[$owner . '|' . $year . '|' . $month] = round((float) $amounts->get($owner, 0.0), 2);
            }
        }
    }

    public static function label(string $status): string
    {
        return [
            self::STATUS_UNLOCKED => 'Slab reached',
            self::STATUS_BELOW_SLAB => 'Below eligibility slab',
            self::STATUS_MISSING_SLAB => 'Slab not configured - review required',
            self::STATUS_ZERO_TARGET => 'Zero target - review required',
            self::STATUS_DISABLED => 'Incentive disabled',
            self::STATUS_INVALID_SLAB => 'Slab exceeds target - review required',
        ][$status] ?? $status;
    }

    /**
     * The target owner's own live achievement for the target's month (the same
     * SalesAchievementService value the gate compares), served from the memo
     * when prime() already loaded it.
     */
    public function ownAchievementFor(Target $target): float
    {
        return $this->ownAchievement($target);
    }

    private function ownAchievement(Target $target): float
    {
        $owner = (string) $target->sales_executive_id;
        $key = $owner . '|' . (int) $target->year . '|' . (int) $target->month;

        return $this->ownAchievement[$key] ??= round((float) $this->achievement
            ->amountForUsers([$owner], (int) $target->year, (int) $target->month), 2);
    }

    private function result(string $status, ?float $slab, ?float $own): array
    {
        return [
            'status' => $status,
            'unlocked' => $status === self::STATUS_UNLOCKED,
            'slab_amount' => $slab,
            'own_achieved' => $own,
            'shortfall' => $slab !== null && $own !== null ? round(max(0, $slab - $own), 2) : null,
        ];
    }
}
