<?php

namespace Tests\Unit;

use App\Exceptions\AiProviderException;
use App\Jobs\ProcessLeadAiScore;
use App\Models\Lead;
use App\Models\LeadAiScore;
use App\Models\LeadFollowup;
use App\Services\LeadAiOpenAiClient;
use App\Services\LeadAiPayloadBuilder;
use App\Services\LeadAiScoringService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;
use Throwable;

/**
 * Lead AI business behaviour with automation monitoring present.
 *
 * Original (HEAD) contract: every provider HTTP failure reached
 * LeadAiScoringService as a RuntimeException, the score was marked failed
 * and the exception was rethrown so the queue retried the job
 * (tries=4, backoff 15/60/180). These tests pin that contract for each
 * HTTP status, the UTF-8 encoding correction and the command exit code.
 *
 * Uses the fixtures of LeadAiScoringServiceTest (in-memory SQLite). The
 * monitoring tables are absent here, which also proves monitoring degrades
 * to a no-op without touching the business outcome.
 */
class LeadAiRetryBehaviourTest extends TestCase
{
    private const ORIGINAL_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    private LeadAiScoringServiceTest $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite', [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false,
        ]);
        DB::purge('sqlite');
        DB::reconnect('sqlite');

        $this->fixtures = new LeadAiScoringServiceTest('fixtures');
        $this->fixture('createSchema');
        $this->fixture('activeSetting');
    }

    /** Runs a private fixture helper of LeadAiScoringServiceTest (they only use facades and models). */
    private function fixture(string $method, ...$args)
    {
        return \Closure::bind(fn () => $this->{$method}(...$args), $this->fixtures, LeadAiScoringServiceTest::class)();
    }

    /** @return array{0: Lead, 1: LeadFollowup, 2: LeadAiScore} */
    private function pendingScore(string $note = 'Customer asked for helicopter ride dates.'): array
    {
        $user = $this->fixture('salesUser');
        $lead = Lead::create(['id' => (string) Str::uuid(), 'representative_user_id' => $user->id]);
        $followup = $this->fixture('followup', $lead, $user, $note, null, Carbon::create(2026, 9, 8, 9, 0, 0));
        $score = LeadAiScore::create(['id' => (string) Str::uuid(), 'lead_id' => $lead->id, 'followup_id' => $followup->id, 'status' => 'pending']);

        return [$lead, $followup, $score];
    }

    /** @return array{0: ?Throwable, 1: LeadAiScore} */
    private function processWith(LeadAiScore $score, callable $analyse): array
    {
        $this->mock(LeadAiOpenAiClient::class, fn ($mock) => $mock->shouldReceive('analyse')->andReturnUsing($analyse));
        $caught = null;

        try {
            app(LeadAiScoringService::class)->process($score->id);
        } catch (Throwable $e) {
            $caught = $e;
        }

        return [$caught, $score->fresh()];
    }

    public function provider_statuses(): array
    {
        return ['400' => [400], '401' => [401], '402' => [402], '403' => [403], '404' => [404],
            '408' => [408], '422' => [422], '429' => [429], '500' => [500], '503' => [503]];
    }

    /** @dataProvider provider_statuses */
    public function test_provider_error_fails_score_and_rethrows_exactly_as_the_original_runtime_exception(int $status): void
    {
        // Current: provider clients throw AiProviderException(retryable=true, statusCode).
        [, , $current] = $this->pendingScore();
        $thrown = new AiProviderException('AI provider request failed.', true, $status);
        [$currentCaught, $currentScore] = $this->processWith($current, function () use ($thrown) {
            throw $thrown;
        });

        // Original (HEAD): a plain RuntimeException with the same message.
        [, , $original] = $this->pendingScore();
        [$originalCaught, $originalScore] = $this->processWith($original, function () {
            throw new RuntimeException('AI provider request failed.');
        });

        $this->assertSame($thrown, $currentCaught, 'the same exception reaches the queue');
        $this->assertInstanceOf(RuntimeException::class, $originalCaught);
        $this->assertSame(
            ['rethrown' => true, 'status' => 'failed', 'last_error' => 'AI provider request failed.', 'attempt_count' => 1],
            ['rethrown' => $originalCaught !== null, 'status' => $originalScore->status, 'last_error' => $originalScore->last_error, 'attempt_count' => (int) $originalScore->attempt_count]
        );
        $this->assertSame(
            ['rethrown' => true, 'status' => 'failed', 'last_error' => 'AI provider request failed.', 'attempt_count' => 1],
            ['rethrown' => $currentCaught !== null, 'status' => $currentScore->status, 'last_error' => $currentScore->last_error, 'attempt_count' => (int) $currentScore->attempt_count]
        );
    }

    public function test_queue_worker_releases_the_failed_job_with_original_backoff_and_retry_completes_it(): void
    {
        $this->useDatabaseQueue();
        [, , $score] = $this->pendingScore();
        $calls = 0;
        $this->mock(LeadAiOpenAiClient::class, function ($mock) use (&$calls) {
            $mock->shouldReceive('analyse')->andReturnUsing(function () use (&$calls) {
                if (++$calls === 1) {
                    throw new AiProviderException('AI provider request failed.', true, 401);
                }

                return $this->fixture('aiResult');
            });
        });

        Carbon::setTestNow('2026-12-10 10:00:00');
        ProcessLeadAiScore::dispatch($score->id)->onConnection('database');
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--queue' => 'default']);

        $job = DB::table('jobs')->sole();
        $this->assertSame(1, (int) $job->attempts, 'released for retry, not failed');
        $this->assertSame(Carbon::parse('2026-12-10 10:00:15')->timestamp, (int) $job->available_at, 'first backoff is 15 seconds');
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame('failed', $score->fresh()->status);

        Carbon::setTestNow('2026-12-10 10:00:16');
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--queue' => 'default']);

        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame(['completed', 2, null], [$score->fresh()->status, (int) $score->fresh()->attempt_count, $score->fresh()->last_error]);
        $this->assertSame(2, $calls);
    }

    public function test_valid_input_hash_is_byte_identical_to_the_original_encoding(): void
    {
        [, , $score] = $this->pendingScore("नमस्ते — helicopter 🚁 for 2 \"adults\" from Mumbai/Goa, budget ₹45,000");
        $captured = null;
        [$caught, $fresh] = $this->processWith($score, function ($setting, $payload) use (&$captured) {
            $captured = $payload;

            return $this->fixture('aiResult');
        });

        $this->assertNull($caught);
        $this->assertSame('completed', $fresh->status);
        $original = json_encode($captured, self::ORIGINAL_FLAGS);
        $this->assertNotFalse($original);
        $this->assertSame($original, json_encode($captured, self::ORIGINAL_FLAGS | JSON_INVALID_UTF8_SUBSTITUTE));
        $this->assertSame(hash('sha256', LeadAiScoringService::PROMPT_VERSION . '|' . $original), $fresh->input_hash);
    }

    public function test_invalid_utf8_is_substituted_only_in_the_encoded_input_and_stored_note_is_unchanged(): void
    {
        $note = "Customer wants a ride \xC3\x28 next week";
        [, $followup, $score] = $this->pendingScore($note);
        $captured = null;
        [$caught, $fresh] = $this->processWith($score, function ($setting, $payload) use (&$captured) {
            $captured = $payload;

            return $this->fixture('aiResult');
        });

        $this->assertNull($caught);
        $this->assertSame('completed', $fresh->status);
        $this->assertFalse(json_encode($captured, self::ORIGINAL_FLAGS), 'the original encoding could not represent this input');
        $encoded = json_encode($captured, self::ORIGINAL_FLAGS | JSON_INVALID_UTF8_SUBSTITUTE);
        $this->assertStringContainsString("ride \u{FFFD}( next week", $encoded);
        $this->assertSame(hash('sha256', LeadAiScoringService::PROMPT_VERSION . '|' . $encoded), $fresh->input_hash);
        $this->assertSame($note, DB::table('lead_followups')->where('id', $followup->id)->value('followup_note'), 'stored customer data untouched');
    }

    public function test_other_encoding_failures_fail_the_score_rethrow_and_never_expose_input(): void
    {
        [, , $score] = $this->pendingScore();
        $this->mock(LeadAiPayloadBuilder::class, fn ($mock) => $mock->shouldReceive('build')
            ->andReturn(['note' => 'Customer Ravi 9876543210 ravi@example.com', 'amount' => INF]));
        [$caught, $fresh] = $this->processWith($score, function () {
            $this->fail('the provider must not be called with input that cannot be encoded');
        });

        $this->assertInstanceOf(AiProviderException::class, $caught);
        $this->assertTrue($caught->retryable, 'rethrown for queue retry, as the original RuntimeException was');
        $this->assertInstanceOf(\JsonException::class, $caught->getPrevious());
        $this->assertSame('failed', $fresh->status);
        $this->assertStringStartsWith('Unable to encode lead scoring input:', $fresh->last_error);

        foreach (['Ravi', '9876543210', 'ravi@example.com'] as $secret) {
            $this->assertStringNotContainsString($secret, $caught->getMessage());
            $this->assertStringNotContainsString($secret, (string) $fresh->last_error);
        }
    }

    public function test_command_exit_code_reports_failure_and_never_reprocesses_failed_scores(): void
    {
        [, , $score] = $this->pendingScore();
        $calls = 0;
        $this->mock(LeadAiOpenAiClient::class, function ($mock) use (&$calls) {
            $mock->shouldReceive('analyse')->andReturnUsing(function () use (&$calls) {
                $calls++;

                throw new AiProviderException('AI provider request failed.', true, 503);
            });
        });

        $this->assertSame(1, Artisan::call('lead-ai:process-pending', ['--limit' => 10]));
        $this->assertStringContainsString('failed: 1', Artisan::output());
        $this->assertSame('failed', $score->fresh()->status);

        // The next scheduler minute does not pick the failed score again.
        $this->assertSame(0, Artisan::call('lead-ai:process-pending', ['--limit' => 10]));
        $this->assertSame(1, $calls);
        $this->assertSame(['failed', 1], [$score->fresh()->status, (int) $score->fresh()->attempt_count]);
    }

    private function useDatabaseQueue(): void
    {
        Schema::create('jobs', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        Schema::create('failed_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });

        config([
            'queue.default' => 'database',
            'queue.connections.database' => ['driver' => 'database', 'connection' => 'sqlite', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 240, 'after_commit' => false],
            'queue.failed' => ['driver' => 'database-uuids', 'database' => 'sqlite', 'table' => 'failed_jobs'],
        ]);
        $this->app->forgetInstance('queue.failer');
        $this->app->forgetInstance('queue');
        \Illuminate\Support\Facades\Facade::clearResolvedInstance('queue');
        $this->app->forgetInstance('queue.worker');
        $this->app['events']->listen(\Illuminate\Queue\Events\JobFailed::class, function ($event) {
            $this->app['queue.failer']->log($event->connectionName, $event->job->getQueue(), $event->job->getRawBody(), $event->exception);
        });
    }
}
