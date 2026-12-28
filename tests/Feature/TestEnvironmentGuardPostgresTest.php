<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\IsolatedWave2PostgresTestCase;

/** FIX-04: the isolated PostgreSQL harness verifies identity before use. */
class TestEnvironmentGuardPostgresTest extends IsolatedWave2PostgresTestCase
{
    public function test_isolated_connection_is_identity_verified_and_other_targets_refused(): void
    {
        $identity = DB::selectOne('SELECT current_database() AS db, current_user AS role');
        $this->assertSame('accretion_wave1_qa', $identity->db);
        $this->assertSame('accretion_wave1_qa_role', $identity->role);

        $other = array_merge(config('database.connections.pgsql'), ['database' => 'postgres']);
        config(['database.connections.guard_other_db' => $other]);

        try {
            DB::connection('guard_other_db')->select('select 1');
            $this->fail('A non-QA PostgreSQL database was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('not the isolated QA identity', $exception->getMessage());
        } finally {
            DB::purge('guard_other_db');
        }
    }
}
