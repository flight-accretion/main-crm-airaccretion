<?php

namespace Tests\Feature;

use App\Console\Commands\RecoverRideCompletions;
use App\Models\RideCompletionWork;
use App\Services\AirpointsIntegrationService;
use App\Services\Rides\RideCompletionRecovery;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class RideCompletionRecoverySchedulerTest extends TestCase
{
    private string $originalConnection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalConnection = DB::getDefaultConnection();
        config()->set('database.connections.recovery_testing', [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false,
        ]);
        config()->set('database.default', 'recovery_testing');
        DB::purge('recovery_testing');
        DB::setDefaultConnection('recovery_testing');
    }

    protected function tearDown(): void
    {
        DB::disconnect('recovery_testing');
        DB::setDefaultConnection($this->originalConnection);
        DB::purge('recovery_testing');
        parent::tearDown();
    }

    private function migrate(): void
    {
        (require database_path('migrations/2026_12_08_120000_create_ride_completion_work_table.php'))->up();
    }

    private function work(array $attributes = []): string
    {
        $id = (string) Str::uuid();
        DB::table('ride_completion_work')->insert($attributes + [
            'id' => $id, 'lead_id' => (string) Str::uuid(), 'ride_id' => (string) Str::uuid(),
            'actor_id' => (string) Str::uuid(), 'total_amount' => 500, 'recovery_attempts' => 1,
            'created_at' => now()->subHour(), 'updated_at' => now()->subMinutes(10),
        ]);
        return $id;
    }

    private function recordRecoveryCalls(): \ArrayObject
    {
        $calls = new \ArrayObject();
        $this->mock(RideCompletionRecovery::class, fn ($mock) => $mock->shouldReceive('run')
            ->andReturnUsing(function ($id) use ($calls) {
                $calls[] = $id;
                return ['completion_warnings' => [], 'airpoints_sync' => null, 'invoice' => null];
            }));
        return $calls;
    }

    public function test_scheduler_runs_recovery_every_five_minutes_without_overlap_and_keeps_other_commands(): void
    {
        $this->app->make(Kernel::class);
        $events = collect($this->app->make(Schedule::class)->events());
        $recovery = $events->filter(fn ($event) => str_contains((string) $event->command, 'rides:recover-completions'));

        $this->assertCount(1, $recovery);
        $event = $recovery->first();
        $this->assertSame('*/5 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(30, $event->expiresAt);
        $this->assertStringContainsString('--limit=25', (string) $event->command);
        foreach (['crm:scheduler-heartbeat', 'reminders:send-ride-reminders', 'airpoints:sync-products'] as $existing) {
            $this->assertTrue($events->contains(fn ($e) => str_contains((string) $e->command, $existing)), $existing);
        }
    }

    public function test_missing_table_during_deployment_is_a_quiet_success(): void
    {
        $calls = $this->recordRecoveryCalls();
        $this->assertSame(0, Artisan::call('rides:recover-completions'));
        $this->assertStringContainsString('not available yet', Artisan::output());
        $this->assertSame(0, Artisan::call('rides:recover-completions', ['--pending' => true]));
        $this->assertCount(0, $calls);
    }

    public function test_scheduled_pass_selects_only_bounded_eligible_work(): void
    {
        $this->migrate();
        $done = now()->subHour();
        $eligible = $this->work(['updated_at' => now()->subMinutes(20)]);
        $checkFailedOnly = $this->work(['invoice_done_at' => $done, 'review_done_at' => $done, 'vendor_done_at' => $done]);
        $this->work(['recovery_attempts' => RecoverRideCompletions::MAX_ATTEMPTS]);
        $this->work(['updated_at' => now()->subMinute()]);
        $this->work(['finished_at' => $done]);
        $this->work(['invoice_done_at' => $done, 'review_done_at' => $done, 'vendor_done_at' => $done,
            'airpoints_attempted_at' => $done]);
        $calls = $this->recordRecoveryCalls();

        $this->assertSame(0, Artisan::call('rides:recover-completions'));
        $this->assertSame([$eligible, $checkFailedOnly], $calls->getArrayCopy());
    }

    public function test_manual_completion_option_bypasses_attempt_limit(): void
    {
        $this->migrate();
        $exhausted = $this->work(['recovery_attempts' => RecoverRideCompletions::MAX_ATTEMPTS]);
        $calls = $this->recordRecoveryCalls();
        $this->assertSame(0, Artisan::call('rides:recover-completions', ['--completion' => $exhausted]));
        $this->assertSame([$exhausted], $calls->getArrayCopy());
    }

    public function test_pending_report_lists_unconfirmed_airpoints_without_writing(): void
    {
        $this->migrate();
        $done = now()->subHour();
        $uncertain = $this->work(['invoice_done_at' => $done, 'review_done_at' => $done, 'vendor_done_at' => $done,
            'airpoints_attempted_at' => $done,
            'airpoints_result' => json_encode(['success' => false, 'message' => 'Airpoints submission requires reconciliation.'])]);
        $this->work(['finished_at' => $done]);
        $before = DB::table('ride_completion_work')->orderBy('id')->get()->toArray();
        $calls = $this->recordRecoveryCalls();

        $this->assertSame(0, Artisan::call('rides:recover-completions', ['--pending' => true]));
        $output = Artisan::output();
        $this->assertStringContainsString($uncertain, $output);
        $this->assertStringContainsString('submitted, outcome unconfirmed', $output);
        $this->assertStringContainsString('requires reconciliation', $output);
        $this->assertStringContainsString('1 unfinished completion(s).', $output);
        $this->assertEquals($before, DB::table('ride_completion_work')->orderBy('id')->get()->toArray());
        $this->assertCount(0, $calls);
    }

    public function test_recovery_counts_attempts_and_never_resubmits_an_uncertain_claim(): void
    {
        $this->migrate();
        $done = now()->subHour();
        $uncertain = $this->work(['invoice_done_at' => $done, 'review_done_at' => $done, 'vendor_done_at' => $done,
            'airpoints_attempted_at' => $done]);
        $credited = $this->work(['invoice_done_at' => $done, 'review_done_at' => $done, 'vendor_done_at' => $done]);
        $this->mock(AirpointsIntegrationService::class, function ($mock) use ($credited) {
            $mock->shouldReceive('checkRideSynced')->andReturnUsing(fn ($rideId) => [
                'success' => true,
                'synced' => $rideId === RideCompletionWork::findOrFail($credited)->ride_id,
                'point_claim_id' => 77,
            ]);
            $mock->shouldNotReceive('processCompletedRide');
        });
        $recovery = app(RideCompletionRecovery::class);

        $this->assertSame(['Airpoints'], $recovery->run($uncertain)['completion_warnings']);
        $this->assertSame(['Airpoints'], $recovery->run($uncertain)['completion_warnings']);
        $work = RideCompletionWork::findOrFail($uncertain);
        $this->assertSame(3, (int) $work->recovery_attempts);
        $this->assertNull($work->airpoints_done_at);
        $this->assertSame('Airpoints submission requires reconciliation.', $work->airpoints_result['message']);

        $this->assertSame([], $recovery->run($credited)['completion_warnings']);
        $finished = RideCompletionWork::findOrFail($credited);
        $this->assertNotNull($finished->finished_at);
        $this->assertSame(77, $finished->airpoints_result['point_claim_id']);
        // A finished record is never counted or reprocessed again.
        $recovery->run($credited);
        $this->assertSame(2, (int) $finished->fresh()->recovery_attempts);
    }
}
