<?php

namespace Tests\Unit;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\Support\TestEnvironmentGuard;
use Tests\TestCase;

/**
 * Proves the permanent test safety guard (FIX-04) fails closed.
 * No assertion here opens a socket to a real database or external host:
 * blocked queries throw before connecting; HTTP goes to a dead local proxy.
 */
class TestEnvironmentGuardTest extends TestCase
{
    public function test_default_connection_is_in_memory_sqlite(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertSame(1, (int) DB::selectOne('select 1 as one')->one);
    }

    public function test_configured_server_connections_are_neutralised_without_credentials(): void
    {
        foreach (['pgsql', 'mysql', 'sqlsrv'] as $name) {
            $connection = config('database.connections.'.$name);
            $this->assertSame('127.0.0.1', $connection['host'], $name);
            $this->assertSame('1', (string) $connection['port'], $name);
            $this->assertSame(TestEnvironmentGuard::BLOCKED_DATABASE, $connection['database'], $name);
            $this->assertSame('', $connection['password'], $name);
            $this->assertArrayNotHasKey('url', $connection, $name);
        }
    }

    public function test_query_on_named_pgsql_connection_is_refused_before_connecting(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Test database guard');

        DB::connection('pgsql')->select('select 1');
    }

    public function test_runtime_configured_real_looking_server_database_is_refused(): void
    {
        foreach (['pgsql' => 5432, 'mysql' => 3306] as $driver => $port) {
            config(['database.connections.guard_probe_'.$driver => [
                'driver' => $driver, 'host' => '127.0.0.1', 'port' => $port,
                'database' => 'crm_development', 'username' => 'crm', 'password' => 'not-a-real-secret',
                'charset' => 'utf8', 'prefix' => '', 'schema' => 'public',
            ]]);

            try {
                DB::connection('guard_probe_'.$driver)->select('select 1');
                $this->fail("{$driver} query was not refused.");
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('Test database guard', $exception->getMessage());
                $this->assertStringNotContainsString('not-a-real-secret', $exception->getMessage());
            } finally {
                DB::purge('guard_probe_'.$driver);
            }
        }
    }

    public function test_pretend_mode_sql_compilation_on_server_driver_is_still_allowed(): void
    {
        config(['database.connections.guard_pretend' => [
            'driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => 5432, 'database' => 'compile_only',
            'username' => 'compile_only', 'password' => '', 'charset' => 'utf8', 'prefix' => '', 'schema' => 'public',
        ]]);

        $queries = DB::connection('guard_pretend')->pretend(function ($db) {
            $db->table('leads')->where('id', 1)->get();
        });
        DB::purge('guard_pretend');

        $this->assertCount(1, $queries);
    }

    public function test_sqlite_file_database_is_refused(): void
    {
        config(['database.connections.guard_file' => [
            'driver' => 'sqlite', 'database' => database_path('database.sqlite'), 'prefix' => '',
        ]]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('must use :memory:');

        DB::connection('guard_file')->select('select 1');
    }

    public function test_hostile_environment_defaults_are_overridden(): void
    {
        $saved = [];
        foreach (['DB_CONNECTION' => 'pgsql', 'DB_HOST' => '10.0.0.5', 'DB_PORT' => '5432', 'DB_DATABASE' => 'production_crm'] as $key => $value) {
            $saved[$key] = [$_SERVER[$key] ?? null, $_ENV[$key] ?? null, getenv($key)];
            $_SERVER[$key] = $_ENV[$key] = $value;
            putenv($key.'='.$value);
        }

        try {
            $app = $this->createApplication();

            $this->assertSame('sqlite', $app['config']->get('database.default'));
            $this->assertSame('127.0.0.1', $app['config']->get('database.connections.pgsql.host'));
            $this->assertSame(TestEnvironmentGuard::BLOCKED_DATABASE, $app['config']->get('database.connections.pgsql.database'));
            $this->assertSame([], TestEnvironmentGuard::violations($app['config']->get('database'), TestEnvironmentGuard::DEAD_PROXY));
        } finally {
            foreach ($saved as $key => [$server, $env, $put]) {
                if ($server === null) unset($_SERVER[$key]); else $_SERVER[$key] = $server;
                if ($env === null) unset($_ENV[$key]); else $_ENV[$key] = $env;
                putenv($put === false ? $key : $key.'='.$put);
            }
        }
    }

    public function test_policy_rejects_unsafe_configuration_snapshots(): void
    {
        $safe = [
            'connections' => [
                'sqlite' => ['driver' => 'sqlite', 'database' => ':memory:'],
                'pgsql' => ['driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => '1', 'database' => TestEnvironmentGuard::BLOCKED_DATABASE],
                'qa' => ['driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => 5432, 'database' => 'accretion_wave1_qa', 'username' => 'accretion_wave1_qa_role'],
            ],
            'redis' => ['client' => 'phpredis', 'default' => ['host' => '127.0.0.1', 'port' => '1']],
        ];
        $this->assertSame([], TestEnvironmentGuard::violations($safe, TestEnvironmentGuard::DEAD_PROXY));

        $unsafe = [
            'developer pgsql' => ['connections' => ['pgsql' => ['driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => 5432, 'database' => 'accretion_crm']]],
            'remote pgsql' => ['connections' => ['pgsql' => ['driver' => 'pgsql', 'host' => 'db.example.com', 'port' => '1', 'database' => TestEnvironmentGuard::BLOCKED_DATABASE]]],
            'qa name on remote host' => ['connections' => ['pgsql' => ['driver' => 'pgsql', 'host' => '10.1.1.1', 'port' => 5432, 'database' => 'accretion_wave1_qa', 'username' => 'accretion_wave1_qa_role']]],
            'url override' => ['connections' => ['pgsql' => ['driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => '1', 'database' => TestEnvironmentGuard::BLOCKED_DATABASE, 'url' => 'pgsql://u:p@prod/crm']]],
            'mysql' => ['connections' => ['mysql' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'crm']]],
            'sqlite file' => ['connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => 'C:/data/crm.sqlite']]],
            'redis' => ['connections' => [], 'redis' => ['default' => ['host' => '127.0.0.1', 'port' => '6379']]],
        ];

        foreach ($unsafe as $label => $snapshot) {
            $this->assertNotSame([], TestEnvironmentGuard::violations($snapshot, TestEnvironmentGuard::DEAD_PROXY), $label);
        }

        $this->assertNotSame([], TestEnvironmentGuard::violations($safe, null), 'missing proxy');
    }

    public function test_isolated_identity_rules_reject_non_disposable_targets(): void
    {
        TestEnvironmentGuard::assertIsolatedConfig(['database' => 'accretion_wave1_qa', 'username' => 'accretion_wave1_qa_role', 'host' => '127.0.0.1'], 'qa');
        TestEnvironmentGuard::assertIsolatedIdentity('accretion_wave1_qa', 'accretion_wave1_qa_role');

        $badConfigs = [
            ['database' => 'accretion_crm', 'username' => 'accretion_wave1_qa_role', 'host' => '127.0.0.1'],
            ['database' => 'accretion_wave1_qa', 'username' => 'postgres', 'host' => '127.0.0.1'],
            ['database' => 'accretion_wave1_qa', 'username' => 'accretion_wave1_qa_role', 'host' => 'prod.internal'],
            ['database' => 'accretion_wave1_qa', 'username' => 'accretion_wave1_qa_role', 'host' => '127.0.0.1', 'url' => 'pgsql://x'],
        ];
        foreach ($badConfigs as $index => $config) {
            try {
                TestEnvironmentGuard::assertIsolatedConfig($config, 'probe');
                $this->fail('Accepted unsafe isolated config #'.$index);
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('not the isolated QA identity', $exception->getMessage());
            }
        }

        $this->expectException(RuntimeException::class);
        TestEnvironmentGuard::assertIsolatedIdentity('accretion_crm', 'accretion_wave1_qa_role');
    }

    public function test_side_effect_channels_are_neutralised(): void
    {
        $this->assertSame('array', config('mail.default'));
        $this->assertSame('sync', config('queue.default'));
        $this->assertSame('array', config('cache.default'));
        $this->assertSame('null', config('broadcasting.default'));
        $this->assertSame('1', (string) config('database.redis.default.port'));
        $this->assertSame(TestEnvironmentGuard::DEAD_PROXY, getenv('HTTPS_PROXY'));
    }

    public function test_unfaked_external_http_cannot_leave_the_machine(): void
    {
        $this->expectException(ConnectionException::class);

        Http::timeout(3)->get('https://example.com/guard-probe');
    }

    public function test_guard_is_not_referenced_by_application_runtime(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (['app', 'config', 'bootstrap', 'routes', 'public'] as $directory) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/'.$directory, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file->getExtension() === 'php') {
                    $this->assertStringNotContainsString('TestEnvironmentGuard', file_get_contents($file->getPathname()), $file->getPathname());
                }
            }
        }
    }
}
