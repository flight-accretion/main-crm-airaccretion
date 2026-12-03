<?php

/*
 * Separate-process worker for the PostgreSQL concurrency test.
 *
 * Args: <schema> <start-at unix float> <message json> [<message json> ...]
 * Ingests each message after the shared start time, without the cache lock
 * (array cache is per process), so only PostgreSQL row locks and the unique
 * google_message_name index guard against duplicates. Prints one JSON line.
 */

use App\Services\GoogleChat\{GoogleChatClient, GoogleChatInboundService};
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;

require __DIR__.'/../../vendor/autoload.php';

[$script, $schema, $startAt] = array_slice($argv, 0, 3);
$messages = array_map(fn ($json) => json_decode($json, true, 512, JSON_THROW_ON_ERROR), array_slice($argv, 3));

$qa = require __DIR__.'/google_chat_pg_qa.php';
$pg = $qa['credentials']();
$app = require __DIR__.'/../../bootstrap/app.php';
$app->afterBootstrapping(LoadConfiguration::class, function ($app) use ($qa, $pg, $schema) {
    $qa['configure']($app, $pg, $schema);
    $app['config']->set('services.google_chat.allowed_spaces', ['spaces/one']);
});
$app->make(Kernel::class)->bootstrap();

$app->instance(GoogleChatClient::class, new class extends GoogleChatClient {
    public function listSpaceMembers(string $spaceName): array
    {
        return [['state' => 'JOINED', 'member' => ['name' => 'users/ops']]];
    }
});

$inbound = $app->make(GoogleChatInboundService::class);
while (microtime(true) < (float) $startAt) {
    usleep(1000);
}

$results = [];
foreach ($messages as $message) {
    try {
        $results[] = $inbound->ingest($message)->label();
    } catch (\Throwable $e) {
        // A unique-index violation is an acceptable concurrent outcome: the row exists once.
        $results[] = 'error:'.(str_contains($e->getMessage(), '23505') ? 'unique_violation' : get_class($e));
    }
}
echo json_encode($results), PHP_EOL;
