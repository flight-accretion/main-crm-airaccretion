<?php

namespace Tests\Feature;

use App\Http\Controllers\TargetController;
use App\Models\Target;
use App\Models\User;
use App\Models\UserType;
use App\Services\TargetIncentiveService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class TargetIncentivePersistenceTest extends TestCase
{
    private array $staff = [];
    private string $product;
    private array $own = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default'=>'sqlite','database.connections.sqlite'=>['driver'=>'sqlite','database'=>':memory:','prefix'=>''], 'session.driver'=>'array']);
        DB::purge('sqlite');
        Schema::create('user_types', function (Blueprint $t) { $t->string('id')->primary(); $t->string('user_type'); });
        Schema::create('users', function (Blueprint $t) { $t->string('id')->primary(); $t->string('name'); $t->string('user_type_id'); $t->integer('status')->default(1); $t->timestamps(); });
        Schema::create('products', function (Blueprint $t) { $t->string('id')->primary(); $t->string('product'); });
        require_once base_path('database/migrations/2025_09_06_160536_create_targets_table.php');
        require_once base_path('database/migrations/2026_10_14_180000_add_incentive_settings_to_targets.php');
        require_once base_path('database/migrations/2026_11_28_120000_add_incentive_eligibility_slab_amount_to_targets.php');
        (new \CreateTargetsTable())->up(); (new \AddIncentiveSettingsToTargets())->up();
        // Existing rows are created before the slab migration runs: it must not backfill them.
        DB::table('targets')->insert(['id'=>'historic-target','sales_executive_id'=>'historic','assigned_by'=>'historic','year'=>2025,'month'=>1,'target_amount'=>1000000,'achieved_amount'=>0,'status'=>'active','incentive_enabled'=>true,'incentive_multiplier'=>'0.002','incentive_basis'=>'individual']);
        (new \AddIncentiveEligibilitySlabAmountToTargets())->up();
        // Live own achievement for the slab gate, without any sales tables.
        $own = &$this->own;
        $this->app->instance(\App\Services\Sales\SalesAchievementService::class, new class($own) extends \App\Services\Sales\SalesAchievementService {
            private array $own;
            public function __construct(array &$own) { $this->own = &$own; parent::__construct(new \App\Services\Sales\SalesBookingCohortService()); }
            public function amountForUsers(array $representativeIds, int $year, int $month): float
            {
                return round(array_sum(array_map(fn ($id) => $this->own[(string) $id] ?? 0.0, $representativeIds)), 2);
            }
        });
        Schema::create('sales_executive_assignments', function (Blueprint $t) { $t->string('id')->primary(); $t->string('manager_id'); $t->string('sales_executive_id'); $t->integer('status'); });
        foreach (['hr'=>UserType::HR,'admin'=>UserType::ADMIN,'manager'=>UserType::SALES_MANAGER,'operations'=>UserType::OPERATIONS_EXECUTIVE,'sales'=>UserType::SALES_EXECUTIVE] as $key=>$role) {
            $roleId=(string) Str::uuid(); DB::table('user_types')->insert(['id'=>$roleId,'user_type'=>$role]);
            $this->staff[$key]=User::create(['name'=>ucfirst($key),'user_type_id'=>$roleId,'status'=>1]);
        }
        $this->product=(string) Str::uuid(); DB::table('products')->insert(['id'=>$this->product,'product'=>'Charter']);
        auth()->setUser($this->staff['hr']);
    }

    private function request(array $overrides=[]): Request
    {
        return Request::create('/admin/targets','POST',array_merge(['sales_executive_id'=>$this->staff['operations']->id,'year'=>2026,'month'=>10,'target_amount'=>2000000,'incentive_eligibility_slab_amount'=>900000,'status'=>'active','incentive_enabled'=>1,'incentive_multiplier'=>'0.002','incentive_basis'=>'company','incentive_all_products'=>0,'incentive_product_ids'=>[$this->product]],$overrides));
    }

    private function newTarget(): Target
    {
        return Target::where('id', '!=', 'historic-target')->firstOrFail();
    }

    public function test_company_settings_are_persisted_for_operations_without_changing_target_amount(): void
    {
        $request=$this->request();$request->setLaravelSession(app('session.store'));
        (new TargetController(new TargetIncentiveService()))->store($request);
        $target=$this->newTarget();
        $this->assertEquals(2000000,$target->target_amount);
        $this->assertEquals('900000.00',$target->incentive_eligibility_slab_amount);
        $this->assertEquals(['0.00200000','company',[$this->product]],[$target->incentive_multiplier,$target->incentive_basis,$target->incentive_product_ids]);
    }

    public function test_incentive_download_rejects_a_person_outside_active_employee_scope(): void
    {
        $controller = new TargetController(new TargetIncentiveService());
        $this->expectException(HttpException::class);
        $controller->downloadIncentive(Request::create('/','GET',['year'=>2026,'month'=>10,'file_type'=>'csv','person_id'=>(string)Str::uuid()]));
    }

    public function test_team_has_separate_manager_rates_and_does_not_update_members(): void
    {
        DB::table('sales_executive_assignments')->insert(['id'=>(string)Str::uuid(),'manager_id'=>$this->staff['manager']->id,'sales_executive_id'=>$this->staff['sales']->id,'status'=>1]);
        $request=$this->request(['sales_executive_id'=>$this->staff['manager']->id,'incentive_basis'=>'team','incentive_team_multiplier'=>'0.005']);$request->setLaravelSession(app('session.store'));
        (new TargetController(new TargetIncentiveService()))->store($request);
        $target=$this->newTarget();$this->assertEquals('0.00500000',$target->incentive_team_multiplier);
        $this->own[$this->staff['manager']->id] = 900000;
        $result=(new TargetIncentiveService())->calculate($target,collect([['owner'=>$this->staff['manager']->id,'products'=>[],'amount'=>500000],['owner'=>$this->staff['sales']->id,'products'=>[],'amount'=>800000]]));
        $this->assertEquals(5000,$result['incentive']);
        $this->assertEquals(0,Target::where('sales_executive_id',$this->staff['sales']->id)->count());
    }

    /* ---------------- Incentive Eligibility Slab validation (QA 5, 12, 13) ---------------- */

    public function test_slab_validation_rejects_missing_zero_negative_malformed_and_above_target(): void
    {
        foreach ([
            ['incentive_eligibility_slab_amount' => null],
            ['incentive_eligibility_slab_amount' => 0],
            ['incentive_eligibility_slab_amount' => -1],
            ['incentive_eligibility_slab_amount' => 'nine lakh'],
            ['incentive_eligibility_slab_amount' => '900000.555'],
            ['incentive_eligibility_slab_amount' => 2000000.01],
            ['target_amount' => 0, 'incentive_eligibility_slab_amount' => 1],
        ] as $overrides) {
            try {
                (new TargetController(new TargetIncentiveService()))->store($this->request($overrides));
                $this->fail('Invalid slab accepted: '.json_encode($overrides));
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
        }
        $this->assertSame(0, Target::where('id', '!=', 'historic-target')->count());
    }

    public function test_slab_equal_to_target_is_valid_and_disabled_target_needs_no_slab(): void
    {
        $request=$this->request(['incentive_eligibility_slab_amount'=>2000000]);$request->setLaravelSession(app('session.store'));
        (new TargetController(new TargetIncentiveService()))->store($request);
        $this->assertEquals('2000000.00', $this->newTarget()->incentive_eligibility_slab_amount);

        Target::where('id', '!=', 'historic-target')->delete();
        $request=$this->request(['incentive_enabled'=>0,'incentive_eligibility_slab_amount'=>null,'target_amount'=>0]);$request->setLaravelSession(app('session.store'));
        (new TargetController(new TargetIncentiveService()))->store($request);
        $target=$this->newTarget();
        $this->assertFalse($target->incentive_enabled);
        $this->assertNull($target->incentive_eligibility_slab_amount);
    }

    public function test_update_without_incentive_fields_cannot_lower_target_below_saved_slab(): void
    {
        $request=$this->request();$request->setLaravelSession(app('session.store'));
        (new TargetController(new TargetIncentiveService()))->store($request);
        $target=$this->newTarget();
        $update=Request::create('/admin/targets/'.$target->id,'PUT',['sales_executive_id'=>$target->sales_executive_id,'year'=>2026,'month'=>10,'target_amount'=>800000,'status'=>'active']);
        try {
            (new TargetController(new TargetIncentiveService()))->update($update, $target->id);
            $this->fail('Target lowered below its slab.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('target_amount', $e->errors());
        }
        $this->assertEquals(2000000, $target->fresh()->target_amount);
        $this->assertEquals('900000.00', $target->fresh()->incentive_eligibility_slab_amount);
    }

    public function test_non_configurer_cannot_inject_slab(): void
    {
        auth()->setUser($this->staff['admin']);$this->expectException(HttpException::class);
        (new TargetController(new TargetIncentiveService()))->store(Request::create('/admin/targets','POST',['sales_executive_id'=>$this->staff['sales']->id,'year'=>2026,'month'=>10,'target_amount'=>2000000,'status'=>'active','incentive_eligibility_slab_amount'=>1]));
    }

    public function test_historical_target_is_not_backfilled_and_stays_locked(): void
    {
        $historic = Target::findOrFail('historic-target');
        $this->assertNull($historic->incentive_eligibility_slab_amount);
        $this->assertTrue($historic->needsIncentiveSlabReview());
        $this->own['historic'] = 5000000;
        $result = (new TargetIncentiveService())->calculate($historic, collect([['owner'=>'historic','products'=>[],'amount'=>5000000]]));
        $this->assertSame(0.0, $result['incentive']);
        $this->assertSame('missing_slab', $result['eligibility']['status']);
    }

    public function test_persisted_slab_above_target_stays_locked_without_changing_the_record(): void
    {
        // Bypass validation the way legacy or imported data would.
        DB::table('targets')->insert(['id'=>'invalid-target','sales_executive_id'=>'invalid','assigned_by'=>'historic','year'=>2026,'month'=>10,
            'target_amount'=>2000000,'incentive_eligibility_slab_amount'=>3000000,'achieved_amount'=>0,'status'=>'active',
            'incentive_enabled'=>true,'incentive_multiplier'=>'0.002','incentive_basis'=>'individual','updated_at'=>'2026-10-01 00:00:00']);
        $before = (array) DB::table('targets')->where('id', 'invalid-target')->first();
        $this->own['invalid'] = 5000000;

        $target = Target::findOrFail('invalid-target');
        $eligibility = app(\App\Services\Incentives\IncentiveEligibilityService::class)->evaluate($target);
        $this->assertSame(\App\Services\Incentives\IncentiveEligibilityService::STATUS_INVALID_SLAB, $eligibility['status']);
        $this->assertFalse($eligibility['unlocked']);
        $this->assertTrue($target->needsIncentiveSlabReview());
        $result = (new TargetIncentiveService())->calculate($target, collect([['owner'=>'invalid','products'=>[],'amount'=>5000000]]));
        $this->assertSame(0.0, $result['incentive']);
        $this->assertSame('invalid_slab', $result['eligibility']['status']);

        $this->assertSame($before, (array) DB::table('targets')->where('id', 'invalid-target')->first(), 'record left untouched');
    }

    public function test_operations_cannot_use_individual_incentives(): void
    {
        $this->expectException(ValidationException::class);
        (new TargetController(new TargetIncentiveService()))->store($this->request(['incentive_basis'=>'individual']));
    }

    public function test_admin_cannot_inject_incentive_configuration(): void
    {
        auth()->setUser($this->staff['admin']);$this->expectException(HttpException::class);
        (new TargetController(new TargetIncentiveService()))->store($this->request());
    }

    public function test_existing_records_default_to_disabled_incentives(): void
    {
        $target=Target::create(['id'=>(string)Str::uuid(),'sales_executive_id'=>$this->staff['sales']->id,'assigned_by'=>$this->staff['hr']->id,'year'=>2026,'month'=>10,'target_amount'=>1000000]);
        $this->assertFalse($target->fresh()->incentive_enabled);
        $this->assertEquals(0,(new TargetIncentiveService())->forTarget($target->fresh())['incentive']);
    }
}
