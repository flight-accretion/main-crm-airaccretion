<?php

namespace Tests\Unit;

use App\Services\EffectiveCustomerPayments;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * D-03 / D-07: request-scoped customer_payment_reversals availability check.
 * Same return value as Schema::hasTable, at most one probe per connection per
 * request / job, refreshed whenever the schema can have changed.
 */
class EffectiveCustomerPaymentsAvailabilityTest extends TestCase
{
    private int $probes = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.availability_a' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.connections.availability_b' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'schema' => 'b']]);
        DB::setDefaultConnection('availability_a');
        Event::listen(QueryExecuted::class, function ($query) {
            if (stripos($query->sql, 'sqlite_master') !== false || stripos($query->sql, 'information_schema') !== false) {
                $this->probes++;
            }
        });
    }

    private function service(): EffectiveCustomerPayments
    {
        return app(EffectiveCustomerPayments::class);
    }

    public function test_same_instance_within_a_request_and_one_probe(): void
    {
        $this->assertSame($this->service(), $this->service(), 'scoped binding');
        $this->assertFalse($this->service()->available());
        $this->assertFalse($this->service()->available());
        $this->assertSame('1 = 1', $this->service()->predicate());
        $this->assertSame(1, $this->probes, 'one probe for repeated checks');
    }

    public function test_create_drop_and_rolled_back_ddl_refresh_the_result(): void
    {
        $this->assertFalse($this->service()->available());

        Schema::create('customer_payment_reversals', fn (Blueprint $t) => $t->string('id'));
        $this->assertTrue($this->service()->available(), 'after create table');
        $this->assertStringStartsWith('NOT EXISTS', $this->service()->predicate('payment_audit_trail'));

        Schema::drop('customer_payment_reversals');
        $this->assertFalse($this->service()->available(), 'after drop table');

        DB::beginTransaction();
        Schema::create('customer_payment_reversals', fn (Blueprint $t) => $t->string('id'));
        $this->assertTrue($this->service()->available());
        DB::rollBack();
        $this->assertSame(Schema::hasTable('customer_payment_reversals'), $this->service()->available(), 'after rollback');
    }

    public function test_each_connection_is_checked_separately(): void
    {
        Schema::connection('availability_a')->create('customer_payment_reversals', fn (Blueprint $t) => $t->string('id'));
        $this->assertTrue($this->service()->available());

        DB::setDefaultConnection('availability_b');
        $this->assertFalse($this->service()->available(), 'other connection has no table');

        DB::setDefaultConnection('availability_a');
        $this->assertTrue($this->service()->available());
    }

    public function test_queue_job_boundary_gets_a_fresh_instance(): void
    {
        $first = $this->service();
        $this->assertFalse($first->available());
        DB::connection()->getPdo()->exec('create table customer_payment_reversals (id varchar)'); // no Laravel event
        $this->assertFalse($this->service()->available(), 'cached within the same request / job');

        $this->app->forgetScopedInstances(); // what the queue worker does before every job
        $this->assertNotSame($first, $this->service());
        $this->assertTrue($this->service()->available());
    }
}
