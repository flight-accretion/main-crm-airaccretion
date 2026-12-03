<?php

/*
 * Isolated PostgreSQL configuration for Google Chat tests.
 *
 * Opt-in only: GOOGLE_CHAT_PG_QA_ROOT must point at the marked isolated QA
 * directory (ISOLATED_WAVE1_QA + postgres-secret.json). The identity is pinned
 * to the disposable QA database/role on localhost, .env is never read, and
 * every test runs inside its own throwaway schema that is dropped afterwards.
 */

return [
    'credentials' => static function (): array {
        $root = getenv('GOOGLE_CHAT_PG_QA_ROOT');
        if (!$root || !is_file($root.'/ISOLATED_WAVE1_QA') || !is_file($root.'/postgres-secret.json')) {
            throw new RuntimeException('GOOGLE_CHAT_PG_QA_ROOT must be the marked isolated QA directory.');
        }
        $pg = json_decode(file_get_contents($root.'/postgres-secret.json'), true, 512, JSON_THROW_ON_ERROR);
        if (($pg['database'] ?? null) !== 'accretion_wave1_qa'
            || ($pg['username'] ?? null) !== 'accretion_wave1_qa_role'
            || !in_array($pg['host'] ?? null, ['127.0.0.1', 'localhost', '::1'], true)) {
            throw new RuntimeException('Refusing a non-isolated PostgreSQL identity.');
        }

        return $pg;
    },

    'configure' => static function ($app, array $pg, string $schema): void {
        if (!preg_match('/^gchat_qa_[a-f0-9]{12}$/', $schema)) {
            throw new RuntimeException('Invalid disposable schema name.');
        }
        $config = $app['config'];
        $config->set('database.default', 'chat_pg_qa');
        // Only the isolated connection exists, so nothing can fall back to another database.
        $config->set('database.connections', ['chat_pg_qa' => [
            'driver' => 'pgsql', 'host' => $pg['host'], 'port' => $pg['port'] ?? 5432,
            'database' => $pg['database'], 'username' => $pg['username'], 'password' => $pg['password'],
            'charset' => 'utf8', 'prefix' => '', 'schema' => $schema, 'sslmode' => 'prefer',
        ]]);
        $config->set('database.redis', []);
        $config->set('services.google_chat.enabled', false);
        $config->set('cache.default', 'array');
        $config->set('queue.default', 'sync');
        $config->set('session.driver', 'array');
        $config->set('mail.default', 'log');
        $config->set('logging.default', 'null');
        $config->set('logging.channels.null', ['driver' => 'monolog', 'handler' => \Monolog\Handler\NullHandler::class]);
    },
];
