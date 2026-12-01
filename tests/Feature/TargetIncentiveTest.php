<?php

namespace Tests\Feature;

use App\Models\Target;
use App\Services\Incentives\IncentiveEligibilityService;
use App\Services\Sales\SalesAchievementService;
use App\Services\Sales\SalesBookingCohortService;
use App\Services\TargetIncentiveService;
use Tests\TestCase;

class TargetIncentiveTest extends TestCase
{
    /** @var array<string, float> own live achievement per recipient (eligibility gate input) */
    private array $own = [];

    protected function setUp(): void
    {
        parent::setUp();
        // The slab gate reads live SalesAchievementService. Stub it so these pure
        // calculation tests never touch any database connection.
        $own = &$this->own;
        $this->app->instance(SalesAchievementService::class, new class($own) extends SalesAchievementService {
            private array $own;
            public function __construct(array &$own) { $this->own = &$own; parent::__construct(new SalesBookingCohortService()); }
            public function amountForUsers(array $representativeIds, int $year, int $month): float
            {
                return round(array_sum(array_map(fn ($id) => $this->own[(string) $id] ?? 0.0, $representativeIds)), 2);
            }
        });
    }

    private function target(array $attributes): Target
    {
        return new Target(array_merge(['year' => 2026, 'month' => 8, 'status' => 'active', 'target_amount' => 2000000,
            'incentive_eligibility_slab_amount' => 900000, 'incentive_enabled' => true], $attributes));
    }

    public function test_stored_slab_above_target_stays_locked_with_review_status(): void
    {
        $this->own['person'] = 5000000; // far above both slab and target
        $evaluator = app(IncentiveEligibilityService::class);
        foreach ([1000000.01, 1500000, 99999999] as $slab) {
            $target = $this->target(['sales_executive_id' => 'person', 'incentive_basis' => 'individual', 'incentive_multiplier' => '0.002',
                'target_amount' => 1000000, 'incentive_eligibility_slab_amount' => $slab]);
            $result = $evaluator->evaluate($target);
            $this->assertSame(IncentiveEligibilityService::STATUS_INVALID_SLAB, $result['status'], (string) $slab);
            $this->assertFalse($result['unlocked']);
            $this->assertSame(round((float) $slab, 2), $result['slab_amount']);
            $this->assertSame(5000000.0, $result['own_achieved']);
            $this->assertTrue($target->needsIncentiveSlabReview());
            $this->assertSame('Slab exceeds target - review required', IncentiveEligibilityService::label($result['status']));
            $calc = (new TargetIncentiveService())->calculate($target, collect([['owner' => 'person', 'products' => [], 'amount' => 5000000]]));
            $this->assertSame(0.0, $calc['incentive']);
            $this->assertFalse($calc['unlocked']);
            $this->assertSame(5000000.0, $calc['sales_amount'], 'eligible sales stay visible');
            // Nothing is silently repaired on the in-memory model either.
            $this->assertEquals($slab, $target->incentive_eligibility_slab_amount);
            $this->assertEquals(1000000, $target->target_amount);
        }

        // Boundary: slab exactly equal to target is valid and can unlock.
        $equal = $this->target(['sales_executive_id' => 'person', 'incentive_basis' => 'individual', 'incentive_multiplier' => '0.002',
            'target_amount' => 1000000, 'incentive_eligibility_slab_amount' => 1000000]);
        $this->assertSame(IncentiveEligibilityService::STATUS_UNLOCKED, $evaluator->evaluate($equal)['status']);
        $this->assertFalse($equal->needsIncentiveSlabReview());
    }

    public function test_disabled_and_inactive_targets_do_not_earn_incentives(): void
    {
        $this->own['person'] = 2000000;
        $service = new TargetIncentiveService();
        foreach ([['incentive_enabled' => false, 'status' => 'active'], ['incentive_enabled' => true, 'status' => 'inactive']] as $settings) {
            $target = new Target(array_merge(['sales_executive_id' => 'person', 'incentive_basis' => 'individual', 'incentive_multiplier' => '0.002',
                'target_amount' => 2000000, 'incentive_eligibility_slab_amount' => 900000], $settings));
            $result = $service->calculate($target, collect([['owner' => 'person', 'products' => [], 'amount' => 1000000]]));
            $this->assertEquals(0, $result['incentive']);
            $this->assertFalse($result['unlocked']);
            $this->assertSame(IncentiveEligibilityService::STATUS_DISABLED, $result['eligibility']['status']);
        }
    }

    public function test_individual_incentive_is_on_every_sale_not_only_target_excess(): void
    {
        $this->own['person'] = 1000000;
        $target = $this->target(['sales_executive_id' => 'person', 'incentive_basis' => 'individual', 'incentive_multiplier' => '0.002']);
        $result = (new TargetIncentiveService())->calculate($target, collect([['owner' => 'person', 'products' => [], 'amount' => 1000000], ['owner' => 'other', 'products' => [], 'amount' => 500000]]));
        $this->assertEquals(1000000, $result['sales_amount']);
        // Slab reached: payout is on the complete eligible base, not only sales above the slab.
        $this->assertEquals(2000, $result['incentive']);
        $this->assertTrue($result['unlocked']);
    }

    public function test_company_products_count_a_matching_sale_only_once(): void
    {
        $this->own['ops'] = 900000;
        $target = $this->target(['sales_executive_id' => 'ops', 'incentive_basis' => 'company', 'incentive_multiplier' => '0.005', 'incentive_product_ids' => ['charter', 'yacht']]);
        $result = (new TargetIncentiveService())->calculate($target, collect([['owner' => 'any', 'products' => ['charter', 'yacht'], 'amount' => 100000], ['owner' => 'other', 'products' => ['helicopter'], 'amount' => 900000]]));
        $this->assertEquals(100000, $result['sales_amount']);
        $this->assertEquals(500, $result['incentive']);
    }

    public function test_manager_receives_own_and_team_sales_at_separate_rates(): void
    {
        $this->own['manager'] = 950000;
        $target = $this->target(['sales_executive_id' => 'manager', 'incentive_basis' => 'team', 'incentive_multiplier' => '0.002', 'incentive_team_multiplier' => '0.005']);
        $service = new class extends TargetIncentiveService {
            protected function team(string $manager): array { return ['manager', 'member']; }
        };
        $result = $service->calculate($target, collect([['owner'=>'manager','products'=>[],'amount'=>500000],['owner'=>'member','products'=>[],'amount'=>800000],['owner'=>'outsider','products'=>[],'amount'=>900000]]));
        $this->assertEquals(1000, $result['own_incentive']);
        $this->assertEquals(4000, $result['team_incentive']);
        $this->assertEquals(5000, $result['incentive']);
    }

    /* ---------------- Incentive Eligibility Slab (QA 1-6, 13) ---------------- */

    public function test_slab_threshold_locks_below_and_unlocks_at_or_above_with_full_base(): void
    {
        $ledger = collect([['owner' => 'person', 'products' => [], 'amount' => 1200000]]);
        $cases = [
            [899999.00, false, 0.0],      // QA 1: one rupee short stays locked
            [899999.99, false, 0.0],      // one paisa short stays locked
            [900000.00, true, 2400.0],    // QA 2: exactly the slab unlocks the complete base
            [1200000.00, true, 2400.0],   // QA 3
            [2000000.00, true, 2400.0],   // QA 3
        ];
        foreach ($cases as [$achieved, $unlocked, $incentive]) {
            $this->own = ['person' => $achieved];
            $target = $this->target(['sales_executive_id' => 'person', 'incentive_basis' => 'individual', 'incentive_multiplier' => '0.002']);
            $result = (new TargetIncentiveService())->calculate($target, $ledger);
            $this->assertSame($unlocked, $result['unlocked'], "achieved {$achieved}");
            $this->assertEquals($incentive, $result['incentive'], "achieved {$achieved}");
            // Eligible sales remain visible as a separate metric while locked.
            $this->assertEquals(1200000, $result['sales_amount']);
            $this->assertSame($unlocked ? IncentiveEligibilityService::STATUS_UNLOCKED : IncentiveEligibilityService::STATUS_BELOW_SLAB, $result['eligibility']['status']);
        }
    }

    public function test_missing_zero_slab_and_zero_target_stay_locked(): void
    {
        $this->own['person'] = 5000000;
        $ledger = collect([['owner' => 'person', 'products' => [], 'amount' => 1000000]]);
        foreach ([
            [['incentive_eligibility_slab_amount' => null], IncentiveEligibilityService::STATUS_MISSING_SLAB],   // QA 13 historical target
            [['incentive_eligibility_slab_amount' => 0], IncentiveEligibilityService::STATUS_MISSING_SLAB],
            [['target_amount' => 0, 'incentive_eligibility_slab_amount' => 900000], IncentiveEligibilityService::STATUS_ZERO_TARGET],
        ] as [$attributes, $status]) {
            $target = $this->target(array_merge(['sales_executive_id' => 'person', 'incentive_basis' => 'individual', 'incentive_multiplier' => '0.002'], $attributes));
            $result = (new TargetIncentiveService())->calculate($target, $ledger);
            $this->assertSame(0.0, $result['incentive']);
            $this->assertFalse($result['unlocked']);
            $this->assertSame($status, $result['eligibility']['status']);
            $this->assertTrue($target->needsIncentiveSlabReview());
        }
    }

    public function test_team_sales_cannot_unlock_a_manager_below_own_slab(): void
    {
        // Team sales alone are far above the slab; the manager's own sales are not.
        $this->own = ['manager' => 400000, 'member' => 3000000];
        $target = $this->target(['sales_executive_id' => 'manager', 'incentive_basis' => 'team', 'incentive_multiplier' => '0.002', 'incentive_team_multiplier' => '0.005']);
        $service = new class extends TargetIncentiveService {
            protected function team(string $manager): array { return ['manager', 'member']; }
        };
        $result = $service->calculate($target, collect([['owner'=>'manager','products'=>[],'amount'=>400000],['owner'=>'member','products'=>[],'amount'=>3000000]]));
        $this->assertSame(0.0, $result['own_incentive']);
        $this->assertSame(0.0, $result['team_incentive']);
        $this->assertSame(0.0, $result['incentive']);
        $this->assertEquals(400000, $result['own_sales']);
        $this->assertEquals(3000000, $result['team_sales']);
        $this->assertEquals(400000, $result['eligibility']['own_achieved']);
    }

    public function test_company_scope_gate_uses_recipient_own_sales_not_company_sales(): void
    {
        $this->own = ['ops' => 0.0];
        $target = $this->target(['sales_executive_id' => 'ops', 'incentive_basis' => 'company', 'incentive_multiplier' => '0.005']);
        $result = (new TargetIncentiveService())->calculate($target, collect([['owner' => 'a', 'products' => [], 'amount' => 5000000]]));
        $this->assertEquals(5000000, $result['sales_amount']);
        $this->assertSame(0.0, $result['incentive']);

        $this->own = ['ops' => 900000];
        $result = (new TargetIncentiveService())->calculate($target, collect([['owner' => 'a', 'products' => [], 'amount' => 5000000]]));
        $this->assertEquals(25000, $result['incentive']);
    }

    public function test_gate_ignores_stale_persisted_achieved_amount(): void
    {
        $this->own['person'] = 100000;
        $target = $this->target(['sales_executive_id' => 'person', 'incentive_basis' => 'individual', 'incentive_multiplier' => '0.002', 'achieved_amount' => 5000000]);
        $result = (new TargetIncentiveService())->calculate($target, collect([['owner' => 'person', 'products' => [], 'amount' => 1000000]]));
        $this->assertFalse($result['unlocked']);
        $this->assertSame(0.0, $result['incentive']);
    }

    public function test_exported_text_is_not_an_executable_formula(): void
    {
        $export = new \App\Exports\TargetIncentiveExport(collect());
        $sheet = (new \PhpOffice\PhpSpreadsheet\Spreadsheet())->getActiveSheet();
        foreach (['=1+1', ' @SUM(1)', "\t=1+1"] as $value) {
            $cell = $sheet->getCell('A1'); $export->bindValue($cell, $value);
            $this->assertEquals(\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING, $cell->getDataType());
            $this->assertEquals("'".$value, $cell->getValue());
        }
    }
}
