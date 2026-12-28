<?php

namespace Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use RuntimeException;

/**
 * Fail-closed safety guard for every PHPUnit run.
 *
 * Standard tests: the developer .env (or a config cache) can never route a test
 * to a real database, Redis, mail server or external HTTP endpoint. Server
 * database connections are neutralised (credentials removed, dead port) and any
 * non-pretend query on them throws before a socket is opened. SQLite is allowed
 * only in memory.
 *
 * Isolated PostgreSQL tests (wave1_qa_bootstrap / google_chat_pg_qa): every
 * pgsql connection must be the disposable QA identity on loopback, and its
 * actual current_database()/current_user is verified on first use.
 *
 * Lives under tests/ only: application runtime configuration is untouched.
 */
class TestEnvironmentGuard
{
    public const DEAD_PROXY = 'http://127.0.0.1:9';

    public const BLOCKED_DATABASE = 'blocked_by_test_guard';

    public const ISOLATED_DATABASE = 'accretion_wave1_qa';

    public const ISOLATED_ROLE = 'accretion_wave1_qa_role';

    public const LOOPBACK = ['127.0.0.1', 'localhost', '::1'];

    private const SERVER_DRIVERS = ['pgsql', 'mysql', 'sqlsrv'];

    /**
     * Route all process-level HTTP(S) through a dead local proxy: Guzzle (and
     * therefore Laravel's Http client) and PHP http stream wrappers. Http::fake
     * still works because it intercepts before the transport.
     */
    public static function blockOutboundNetwork(): void
    {
        foreach (['HTTP_PROXY', 'HTTPS_PROXY', 'http_proxy', 'https_proxy'] as $name) {
            putenv($name.'='.self::DEAD_PROXY);
            $_ENV[$name] = $_SERVER[$name] = self::DEAD_PROXY;
        }

        foreach (['NO_PROXY', 'no_proxy'] as $name) {
            putenv($name.'=');
            $_ENV[$name] = $_SERVER[$name] = '';
        }

        stream_context_set_default([
            'http' => ['proxy' => 'tcp://127.0.0.1:9', 'request_fulluri' => true, 'timeout' => 2],
        ]);
    }

    /** Standard (non-isolated) test application. */
    public static function protectStandard(Application $app): void
    {
        $app->afterBootstrapping(LoadConfiguration::class, static function ($app): void {
            self::sanitizeConfiguration($app['config']);
        });

        $app->resolving('db', static function (DatabaseManager $db): void {
            foreach (self::SERVER_DRIVERS as $driver) {
                $db->extend($driver, static function (array $config, string $name) use ($db) {
                    return self::blockServerConnection(self::factory($db)->make($config, $name), $name);
                });
            }

            $db->extend('sqlite', static function (array $config, string $name) use ($db) {
                if (!self::isSafeSqlitePath($config['database'] ?? null)) {
                    throw new RuntimeException("Test database guard: SQLite connection [{$name}] must use :memory: in standard tests.");
                }

                return self::factory($db)->make($config, $name);
            });
        });
    }

    /** Isolated PostgreSQL QA application: verify the real identity on first use. */
    public static function protectIsolated(Application $app): void
    {
        $app->resolving('db', static function (DatabaseManager $db): void {
            $db->extend('pgsql', static function (array $config, string $name) use ($db) {
                self::assertIsolatedConfig($config, $name);
                $connection = self::factory($db)->make($config, $name);
                $verified = false;

                $connection->beforeExecuting(static function ($query, $bindings, Connection $connection) use (&$verified, $name): void {
                    if ($verified || $connection->pretending()) {
                        return;
                    }

                    $identity = $connection->getPdo()
                        ->query('SELECT current_database() AS db, current_user AS role')
                        ->fetch(\PDO::FETCH_ASSOC);
                    self::assertIsolatedIdentity((string) ($identity['db'] ?? ''), (string) ($identity['role'] ?? ''), $name);
                    $verified = true;
                });

                return $connection;
            });
        });
    }

    public static function assertIsolatedConfig(array $config, string $name): void
    {
        if (($config['database'] ?? null) !== self::ISOLATED_DATABASE
            || ($config['username'] ?? null) !== self::ISOLATED_ROLE
            || !in_array($config['host'] ?? null, self::LOOPBACK, true)
            || !empty($config['url'])
            || isset($config['read']) || isset($config['write'])) {
            throw new RuntimeException("Test database guard: PostgreSQL connection [{$name}] is not the isolated QA identity.");
        }
    }

    public static function assertIsolatedIdentity(string $database, string $role, string $name = 'pgsql'): void
    {
        if ($database !== self::ISOLATED_DATABASE || $role !== self::ISOLATED_ROLE) {
            throw new RuntimeException("Test database guard: connection [{$name}] reached an unexpected database identity.");
        }
    }

    /**
     * Violations of the standard-test policy in a configuration snapshot.
     * Empty array = safe. Messages never contain credentials.
     */
    public static function violations(array $database, ?string $httpsProxy): array
    {
        $violations = [];

        foreach ($database['connections'] ?? [] as $name => $connection) {
            $driver = $connection['driver'] ?? null;

            if ($driver === 'sqlite') {
                if (!self::isSafeSqlitePath($connection['database'] ?? null)) {
                    $violations[] = "sqlite connection [{$name}] is not in memory";
                }
                continue;
            }

            $neutralised = in_array($connection['host'] ?? null, self::LOOPBACK, true)
                && (string) ($connection['port'] ?? '') === '1'
                && ($connection['database'] ?? null) === self::BLOCKED_DATABASE
                && empty($connection['url']);
            $isolated = $driver === 'pgsql'
                && ($connection['database'] ?? null) === self::ISOLATED_DATABASE
                && ($connection['username'] ?? null) === self::ISOLATED_ROLE
                && in_array($connection['host'] ?? null, self::LOOPBACK, true)
                && empty($connection['url']);

            if (!$neutralised && !$isolated) {
                $violations[] = "{$driver} connection [{$name}] is not neutralised or isolated";
            }
        }

        foreach ($database['redis'] ?? [] as $name => $redis) {
            if (is_array($redis) && array_key_exists('host', $redis)
                && ((string) ($redis['port'] ?? '') !== '1' || !empty($redis['url']))) {
                $violations[] = "redis connection [{$name}] is not neutralised";
            }
        }

        if ($httpsProxy !== self::DEAD_PROXY) {
            $violations[] = 'outbound HTTPS is not routed to the dead proxy';
        }

        return $violations;
    }

    public static function assertSafe(Application $app): void
    {
        $violations = self::violations((array) $app['config']->get('database'), getenv('HTTPS_PROXY') ?: null);

        if ($violations !== []) {
            throw new RuntimeException('Test environment guard refused to run: '.implode('; ', $violations).'.');
        }
    }

    private static function sanitizeConfiguration($config): void
    {
        $connections = (array) $config->get('database.connections', []);

        foreach ($connections as $name => $connection) {
            if (($connection['driver'] ?? null) === 'sqlite') {
                if (!self::isSafeSqlitePath($connection['database'] ?? null)) {
                    $connection['database'] = ':memory:';
                }
                unset($connection['url']);
            } else {
                $connection = array_merge($connection, [
                    'host' => '127.0.0.1',
                    'port' => '1',
                    'database' => self::BLOCKED_DATABASE,
                    'username' => 'blocked',
                    'password' => '',
                ]);
                unset($connection['url'], $connection['read'], $connection['write'], $connection['unix_socket']);
            }
            $connections[$name] = $connection;
        }

        if (!isset($connections['sqlite'])) {
            $connections['sqlite'] = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true];
        }

        $config->set('database.connections', $connections);

        $default = $config->get('database.default');
        if (($connections[$default]['driver'] ?? null) !== 'sqlite') {
            $config->set('database.default', 'sqlite');
        }

        foreach ((array) $config->get('database.redis', []) as $name => $redis) {
            if (is_array($redis) && array_key_exists('host', $redis)) {
                unset($redis['url']);
                $redis['host'] = '127.0.0.1';
                $redis['port'] = '1';
                $redis['password'] = null;
                $config->set('database.redis.'.$name, $redis);
            }
        }

        $config->set('mail.default', 'array');
        $config->set('broadcasting.default', 'null');
        $config->set('cache.default', 'array');
        $config->set('session.driver', 'array');
        $config->set('queue.default', 'sync');
    }

    private static function blockServerConnection(Connection $connection, string $name): Connection
    {
        $connection->beforeExecuting(static function ($query, $bindings, Connection $connection) use ($name): void {
            if (!$connection->pretending()) {
                throw new RuntimeException("Test database guard: server database connection [{$name}] is blocked in standard tests. Use the isolated PostgreSQL harness (CRM_WAVE1_QA_ROOT).");
            }
        });

        return $connection;
    }

    /** In-memory, or a file inside the marked disposable QA directory. */
    private static function isSafeSqlitePath($database): bool
    {
        if ($database === ':memory:') {
            return true;
        }

        $root = getenv('CRM_WAVE1_QA_ROOT');
        if (!is_string($database) || !$root || !is_file($root.'/ISOLATED_WAVE1_QA')) {
            return false;
        }

        $root = realpath($root);
        $file = realpath($database);

        return $root !== false && $file !== false
            && strncasecmp(str_replace('\\', '/', $file), str_replace('\\', '/', $root).'/', strlen($root) + 1) === 0;
    }

    private static function factory(DatabaseManager $db): \Illuminate\Database\Connectors\ConnectionFactory
    {
        return app('db.factory');
    }
}
