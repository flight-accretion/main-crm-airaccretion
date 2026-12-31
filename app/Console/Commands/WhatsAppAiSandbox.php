<?php

namespace App\Console\Commands;

use App\Models\MetaCatalogProduct;
use App\Models\WhatsAppAiAgentSetting;
use App\Models\WhatsAppAiReplyBatch;
use App\Models\WhatsAppConversation;
use App\Models\WhatsAppMessage;
use App\Services\GoogleChat\GoogleChatClient;
use App\Services\Knowledge\DriveKnowledgeSyncService;
use App\Services\Knowledge\KnowledgeDriveClient;
use App\Services\WebsiteCatalogDataService;
use App\Services\WhatCrmMessageIngestionService;
use App\Services\WhatCrmOutboundMessageService;
use App\Services\WhatsApp\MetaCloud\MetaWhatsAppCloudClient;
use App\Services\WhatsAppAiReplyService;
use App\Services\WhatsAppAiRuntimeDataService;
use App\Services\WhatsAppOpenAiClient;
use App\Services\Ai\AiProviderManager;
use App\Services\WhatsApp\WhatsAppAiReplyGuardService;
use Illuminate\Support\Collection;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Internal WhatsApp AI sandbox: real OpenAI replies through the real Sales
 * reply pipeline (router, state, guard, handoff, claim, catalog selection)
 * with nothing ever leaving the machine except the AI provider request and
 * the read-only website catalog lookup.
 *
 * Isolation:
 * - Local environment and a local PostgreSQL database only.
 * - One database transaction, always rolled back: the pending WhatsApp AI
 *   migrations, synthetic contacts, conversations, leads and usage rows
 *   exist only inside it. PostgreSQL rolls back DDL as well.
 * - Only the sandbox's own batches are processed; live queues are never read
 *   for processing.
 * - WhatCRM, Meta sending and Google Chat are replaced by in-process
 *   recorders; mail and queues are disabled; every other HTTP host throws.
 */
class WhatsAppAiSandbox extends Command
{
    protected $signature = 'whatsapp:ai-sandbox
        {--scenarios= : JSON scenario file (see tests/Fixtures/ai-sandbox/sales-scenarios.json)}
        {--only= : Comma-separated scenario ids to run}
        {--repeat=1 : Run each scenario this many times, to measure consistency}
        {--interactive : Type customer messages yourself}
        {--prompt-version= : Emergency full-prompt override for this run only (default: the Admin Agent Prompt, as at runtime)}
        {--safeguards-version= : CRM safeguards for this run only: sales-safeguards-2026.12-v3, sales-safeguards-2026.12-v2 or legacy}
        {--show-prompt : Save the exact instructions of each distinct AI request to the report folder}
        {--catalog-fixture= : JSON list of Meta catalog items to load into the sandbox}
        {--knowledge-dir= : Folder of n8n wa-knowledge-*.json files imported through the real Drive import (rolled back)}
        {--agent-prompt-file= : Test a draft Agent Prompt for this run only (never saved: rolled back)}
        {--sync-catalog : Read the live Meta catalog (GET only) into the sandbox first}
        {--out= : Report directory (default storage/app/ai-sandbox/<timestamp>)}';

    protected $description = 'Run simulated Sales WhatsApp conversations against the real AI with nothing sent (local only).';

    private const MIGRATIONS = [
        '2026_12_15_182225_add_delivery_tracking_to_whatsapp_ai_reply_batches_table' => 'AddDeliveryTrackingToWhatsappAiReplyBatchesTable',
        '2026_12_16_134620_create_ai_knowledge_tables' => 'CreateAiKnowledgeTables',
        '2026_12_16_200000_add_ai_followup_tracking_to_whatsapp_ai_tables' => 'AddAiFollowupTrackingToWhatsappAiTables',
        '2026_12_17_100000_create_whatsapp_ai_usage_and_learning_tables' => 'CreateWhatsappAiUsageAndLearningTables',
        '2026_12_26_100000_extend_ai_knowledge_for_drive_and_meta_catalog' => 'ExtendAiKnowledgeForDriveAndMetaCatalog',
        '2026_12_27_100000_add_meta_catalog_messaging' => 'AddMetaCatalogMessaging',
    ];

    /** @var array<int, array> */
    private array $outbound = [];

    /** @var array<int, string> */
    private array $blocked = [];

    /** @var array<int, array> AI drafts with the guard verdict, before delivery. */
    private array $drafts = [];

    /** Instructions of the real outgoing AI requests, keyed by sha256. */
    private array $sentInstructions = [];

    public function handle(): int
    {
        try {
            $this->guardEnvironment();
        } catch (RuntimeException $exception) {
            $this->error('Refused: '.$exception->getMessage());

            return self::FAILURE;
        }

        $scenarios = $this->option('interactive') ? [] : $this->scenarios();

        if (!$this->option('interactive') && $scenarios === []) {
            $this->error('No scenarios: pass --scenarios=<file> or --interactive.');

            return self::FAILURE;
        }

        $this->isolate();
        $db = DB::connection();
        $db->beginTransaction();
        $report = ['started_at' => now()->toIso8601String(), 'prompt_version' => (string) config('whatcrm.ai_sales_prompt_version') ?: 'crm_agent_prompt', 'scenarios' => []];

        try {
            $db->statement("SET LOCAL lock_timeout = '5s'");
            $this->migrateInsideTransaction();

            if (!WhatsAppAiAgentSetting::active()->isReady()) {
                throw new RuntimeException('The WhatsApp AI agent setting is not ready (enabled, auto reply, provider key).');
            }

            $report['catalog'] = $this->prepareCatalog();
            $report['knowledge'] = $this->prepareKnowledge();

            if ($draft = $this->option('agent-prompt-file')) {
                // Inside the rolled-back transaction only: the saved prompt is untouched.
                $text = trim((string) file_get_contents((string) $draft));
                $setting = WhatsAppAiAgentSetting::active();
                $setting->ai_agent_id !== null
                    ? $setting->aiAgent()->update(['prompt' => $text])
                    : $setting->forceFill(['prompt' => $text])->save();
                $report['agent_prompt_draft'] = ['file' => basename((string) $draft), 'sha256' => hash('sha256', $text), 'chars' => mb_strlen($text)];
            }

            if ($this->option('interactive')) {
                $report['scenarios'][] = $this->interactive();
            } else {
                $repeat = max(1, min(10, (int) $this->option('repeat')));

                for ($run = 1; $run <= $repeat; $run++) {
                    foreach ($scenarios as $index => $scenario) {
                        $report['scenarios'][] = $this->runScenario($scenario, $index + 100 * ($run - 1), $repeat > 1 ? $run : null);
                    }
                }
            }
        } catch (\Throwable $exception) {
            $report['error'] = get_class($exception).': '.\App\Support\SecretRedactor::message($exception);

            if (str_contains($exception->getMessage(), '55P03')) {
                // Each sandbox keeps one transaction open for its whole run.
                $report['error'] = 'Another sandbox session (or a migration) is holding the WhatsApp tables. Finish or close it, then run again. '.$report['error'];
            }

            $this->error($report['error']);
        } finally {
            while ($db->transactionLevel() > 0) {
                $db->rollBack();
            }
        }

        $report['finished_at'] = now()->toIso8601String();
        $report['blocked_requests'] = array_values(array_unique($this->blocked));
        $drafts = collect($report['scenarios'])->flatMap(fn ($s) => $s['turns'])->flatMap(fn ($t) => $t['drafts'] ?? []);
        $report['effective_prompt'] = [
            'sources' => $drafts->pluck('prompt_source')->filter()->unique()->values()->all(),
            'business_prompt_sha256' => $drafts->pluck('prompt_sha256')->filter()->unique()->values()->all(),
            'safeguards' => $drafts->pluck('safeguards_version')->filter()->unique()->values()->all(),
            'distinct_request_instructions' => count($this->sentInstructions),
        ];
        $report['summary'] = $this->summary($report['scenarios']);
        $path = $this->write($report);

        $this->line('');
        $this->info('Rolled back: nothing was stored and nothing was sent.');
        $this->line('Report: '.$path);

        return isset($report['error']) ? self::FAILURE : self::SUCCESS;
    }

    private function guardEnvironment(): void
    {
        if (!app()->environment('local')) {
            throw new RuntimeException('the sandbox runs only with APP_ENV=local.');
        }

        $name = DB::getDefaultConnection();
        $config = config('database.connections.'.$name);

        if (($config['driver'] ?? null) !== 'pgsql') {
            throw new RuntimeException('a local PostgreSQL database is required (transactional DDL).');
        }

        if (!in_array((string) ($config['host'] ?? ''), ['127.0.0.1', 'localhost', '::1'], true)) {
            throw new RuntimeException('the database host is not local.');
        }
    }

    /** Replace every outbound path before any service is resolved. */
    private function isolate(): void
    {
        config([
            'mail.default' => 'array',
            'queue.default' => 'sandbox_null',
            'queue.connections.sandbox_null' => ['driver' => 'null'],
            'broadcasting.default' => 'null',
            'services.google_chat.enabled' => false,
            'ai_knowledge.drive.sync_enabled' => false,
            'meta_catalog.sync_enabled' => false,
            'meta_whatsapp.webhook_enabled' => false,
            // Local acceptance runs with the approved corrections on (both are off by default).
            'whatcrm.ai_guard_correction_enabled' => true,
            'whatcrm.ai_handoff_ack_enabled' => true,
        ]);

        if ($this->option('prompt-version')) {
            config(['whatcrm.ai_sales_prompt_version' => (string) $this->option('prompt-version')]);
        }

        if ($this->option('safeguards-version')) {
            config(['whatcrm.ai_sales_safeguards_version' => (string) $this->option('safeguards-version')]);
        }

        $outbound = &$this->outbound;

        app()->instance(WhatCrmOutboundMessageService::class, new class($outbound) extends WhatCrmOutboundMessageService {
            private array $log;

            public function __construct(array &$log)
            {
                $this->log = &$log;
            }

            public function sendText(array $data): array
            {
                $this->log[] = ['channel' => 'whatcrm_text', 'body' => (string) ($data['message'] ?? ''), 'at' => now()->toIso8601String()];

                return $this->recorded($data, 'text', (string) ($data['message'] ?? ''));
            }

            /** Stored like a real reply, so later turns see it; rolled back with the run. */
            private function recorded(array $data, string $type, string $body): array
            {
                $id = 'wamid.SANDBOX-'.Str::random(12);

                WhatsAppMessage::query()->create([
                    'conversation_id' => $data['conversation_id'] ?? null, 'provider_message_id' => $id, 'direction' => 'outgoing',
                    'sender_type' => 'ai', 'message_type' => $type, 'body' => $body, 'provider_status' => 'sandbox', 'message_at' => now(),
                ]);

                return ['success' => true, 'provider_message_id' => $id];
            }

            public function sendTemplate(array $data): array
            {
                throw new RuntimeException('Sandbox: templates are never sent.');
            }

            public function sendMessage(...$arguments): array
            {
                if (($arguments[0]['message_type'] ?? null) !== 'image') {
                    throw new RuntimeException('Sandbox: media messages are never sent.');
                }

                // Recorded only, like every other sandbox message.
                $this->log[] = ['channel' => 'whatcrm_image', 'body' => (string) ($arguments[0]['caption'] ?? ''), 'image' => (string) ($arguments[0]['media_url'] ?? ''), 'at' => now()->toIso8601String()];

                return $this->recorded($arguments[0], 'image', (string) ($arguments[0]['caption'] ?? ''));
            }
        });

        app()->instance(MetaWhatsAppCloudClient::class, new class($outbound) extends MetaWhatsAppCloudClient {
            private array $log;

            public function __construct(array &$log)
            {
                $this->log = &$log;
            }

            public function configured(): bool
            {
                return true;
            }

            public function send(array $payload): array
            {
                $this->log[] = [
                    'channel' => 'meta_catalog',
                    'type' => data_get($payload, 'interactive.type'),
                    'body' => (string) data_get($payload, 'interactive.body.text', ''),
                    'retailer_ids' => array_values(array_filter(array_merge(
                        [data_get($payload, 'interactive.action.product_retailer_id')],
                        array_column((array) data_get($payload, 'interactive.action.sections.0.product_items', []), 'product_retailer_id')
                    ))),
                    // The exact payload Meta would receive (synthetic recipient).
                    'payload' => $payload,
                    'at' => now()->toIso8601String(),
                ];

                return ['outcome' => 'accepted', 'message_id' => 'wamid.SANDBOX-CAT-'.Str::random(12), 'http_status' => 200, 'error_code' => null, 'error_category' => null];
            }
        });

        $drafts = &$this->drafts;

        app()->instance(WhatsAppOpenAiClient::class, new class($drafts, app(WhatsAppAiRuntimeDataService::class), app(AiProviderManager::class), app(WhatsAppAiReplyGuardService::class)) extends WhatsAppOpenAiClient {
            private array $log;

            public function __construct(array &$log, WhatsAppAiRuntimeDataService $runtimeData, AiProviderManager $providers, WhatsAppAiReplyGuardService $guard)
            {
                $this->log = &$log;
                parent::__construct($runtimeData, $providers, $guard);
            }

            public function generateReply(WhatsAppAiAgentSetting $setting, WhatsAppConversation $conversation, Collection $messages, Collection $products, ?Collection $contextMessages = null): array
            {
                $result = parent::generateReply($setting, $conversation, $messages, $products, $contextMessages);
                $this->log[] = [
                    'draft' => (string) ($result['reply'] ?? ''),
                    'guard' => $result['reply_guard'] ?? null,
                    'handoff' => $result['handoff'] ?? ($result['needs_human'] ?? null),
                    'handoff_reason' => $result['handoff_reason'] ?? null,
                    'catalog_products' => $result['catalog_products'] ?? [],
                    'selected_catalog_option' => $result['selected_catalog_option'] ?? null,
                    'preferred_option' => data_get($result, 'extracted_fields.preferred_option') ?? ($result['preferred_option'] ?? null),
                    'catalog_candidates' => array_keys((array) ($result['_catalog_candidates'] ?? [])),
                    'catalog_discovery' => array_diff_key((array) ($result['_catalog_meta'] ?? []), ['refs' => true]),
                    'catalog_refs' => (array) data_get($result, '_catalog_meta.refs', []),
                    'catalog_selected' => array_values(array_intersect_key((array) data_get($result, '_catalog_meta.refs', []), array_flip(array_filter((array) ($result['catalog_products'] ?? []), 'is_string')))),
                    'prompt_version' => $result['_prompt_version'] ?? null,
                    'prompt_source' => $result['_prompt_source'] ?? null,
                    'prompt_sha256' => $result['_prompt_sha256'] ?? null,
                    'safeguards_version' => $result['_safeguards_version'] ?? null,
                    'guard_correction' => $result['_guard_correction'] ?? null,
                    'products' => $products->map(fn ($p) => $p->product ?? null)->filter()->values()->all(),
                ];

                return $result;
            }
        });

        app()->instance(GoogleChatClient::class, new class extends GoogleChatClient {
            public function __construct()
            {
            }

            public function enabled(): bool
            {
                return false;
            }

            public function createMessage(...$arguments): array
            {
                throw new RuntimeException('Sandbox: Google Chat is disabled.');
            }
        });

        $aiHosts = array_values(array_unique(array_filter([
            'api.openai.com',
            parse_url((string) config('whatcrm.openai_responses_url'), PHP_URL_HOST),
        ])));
        $catalogHost = (string) parse_url($this->websiteCatalogUrl(), PHP_URL_HOST);
        $allowMetaGet = (bool) $this->option('sync-catalog');
        $blocked = &$this->blocked;
        $sent = &$this->sentInstructions;

        Http::fake(function (Request $request) use ($aiHosts, $catalogHost, $allowMetaGet, &$blocked, &$sent) {
            $host = (string) parse_url($request->url(), PHP_URL_HOST);

            if (in_array($host, $aiHosts, true) && $request->method() === 'POST') {
                // The exact instructions the provider receives (proof of the
                // effective prompt; the API key is in a header, never here).
                $instructions = (string) data_get($request->data(), 'instructions', '');
                $sent[hash('sha256', $instructions)] = $instructions;

                return null; // real AI provider request
            }

            if ($catalogHost !== '' && $host === $catalogHost && $request->method() === 'POST') {
                return null; // read-only signed website catalog lookup
            }

            if ($allowMetaGet && $host === 'graph.facebook.com' && $request->method() === 'GET') {
                return null; // read-only catalog sync
            }

            $blocked[] = $request->method().' '.$host;

            throw new RuntimeException('Sandbox blocked an outbound request to '.$host.'.');
        });
    }

    private function websiteCatalogUrl(): string
    {
        try {
            $method = new \ReflectionMethod(WebsiteCatalogDataService::class, 'catalogUrl');
            $method->setAccessible(true);

            return (string) $method->invoke(app(WebsiteCatalogDataService::class));
        } catch (\Throwable $exception) {
            return '';
        }
    }

    private function migrateInsideTransaction(): void
    {
        $applied = Schema::hasTable('migrations')
            ? DB::table('migrations')->whereIn('migration', array_keys(self::MIGRATIONS))->pluck('migration')->all()
            : [];

        foreach (self::MIGRATIONS as $file => $class) {
            if (in_array($file, $applied, true)) {
                continue;
            }

            require_once database_path('migrations/'.$file.'.php');
            (new $class())->up();
        }
    }

    private function prepareCatalog(): array
    {
        if ($this->option('sync-catalog')) {
            app(\App\Services\MetaCatalog\MetaCatalogSyncService::class)->run();
        }

        if ($fixture = $this->option('catalog-fixture')) {
            // A fixture is the whole catalog for this run: synced items are
            // hidden (inside the rolled-back sandbox transaction only).
            if (Schema::hasTable('meta_catalog_products')) {
                MetaCatalogProduct::query()->update(['is_present' => false]);
            }

            foreach ((array) json_decode((string) file_get_contents($fixture), true, 512, JSON_THROW_ON_ERROR) as $item) {
                // "crm_product" names a CRM product (synthetic fixtures carry no IDs).
                if (!empty($item['crm_product'])) {
                    $item['product_id'] = (string) DB::table('products')->where('product', $item['crm_product'])->value('id');
                    unset($item['crm_product']);
                }
                MetaCatalogProduct::query()->updateOrCreate(
                    ['catalog_id' => (string) config('meta_catalog.catalog_id'), 'retailer_id' => (string) $item['retailer_id']],
                    array_merge([
                        'name' => $item['retailer_id'], 'content_hash' => hash('sha256', json_encode($item)),
                        'first_seen_at' => now(), 'last_seen_at' => now(), 'is_present' => true,
                        'availability' => 'in stock', 'visibility' => 'published', 'mapping_status' => 'mapped',
                    ], $item)
                );
            }
        }

        $count = Schema::hasTable('meta_catalog_products') ? MetaCatalogProduct::query()->count() : 0;

        // Catalog cards are simulated only when items exist; the recorder
        // above captures them, nothing reaches Meta.
        if ($count > 0) {
            config([
                'meta_catalog.send_enabled' => true,
                'meta_whatsapp.access_token' => 'sandbox-recorder',
                'meta_whatsapp.sales_phone_number_id' => '100000000000001',
            ]);
        }

        return ['items' => $count, 'cards_simulated' => $count > 0];
    }

    /** Import a local folder instead of Google Drive, with every normal validation, mapping and review rule. */
    private function prepareKnowledge(): ?array
    {
        if (!$this->option('knowledge-dir')) {
            return null;
        }

        app()->instance(KnowledgeDriveClient::class, new class((string) $this->option('knowledge-dir')) implements KnowledgeDriveClient {
            private string $dir;

            public function __construct(string $dir)
            {
                $this->dir = $dir;
            }

            public function listFolder(string $folderId): array
            {
                return array_map(fn ($file) => [
                    'id' => basename($file), 'name' => basename($file), 'mime_type' => 'application/json',
                    'size' => filesize($file), 'md5' => md5_file($file), 'modified_at' => now()->toIso8601String(),
                ], glob(rtrim($this->dir, '/\\').'/wa-knowledge-*.json') ?: []);
            }

            public function download(string $fileId, string $expectedMd5, int $maxBytes): string
            {
                return (string) file_get_contents(rtrim($this->dir, '/\\').'/'.basename($fileId));
            }
        });

        config(['ai_knowledge.drive.folder_id' => 'sandbox', 'ai_knowledge.drive.consumption_enabled' => true, 'ai_knowledge.retrieval.enabled' => true]);

        return app(DriveKnowledgeSyncService::class)->run()['counts'] + [
            'published' => \App\Models\AiKnowledgeItem::query()->published()->where('mapping_status', 'mapped')->count(),
        ];
    }

    private function scenarios(): array
    {
        $file = (string) ($this->option('scenarios') ?: base_path('tests/Fixtures/ai-sandbox/sales-scenarios.json'));
        $scenarios = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        $only = array_filter(array_map('trim', explode(',', (string) $this->option('only'))));

        return array_values(array_filter($scenarios, fn ($s) => $only === [] || in_array($s['id'] ?? '', $only, true)));
    }

    private function runScenario(array $scenario, int $index, ?int $run = null): array
    {
        $baseId = (string) ($scenario['id'] ?? 'scenario-'.$index);
        $id = $run === null ? $baseId : $baseId.'#'.$run;
        $this->line('');
        $this->info('== '.$id.': '.($scenario['title'] ?? ''));
        $phone = '+91 90000 '.str_pad((string) (10000 + $index), 5, '0', STR_PAD_LEFT);
        $turns = [];

        foreach ((array) $scenario['turns'] as $turn) {
            // A turn is a message, a list of quick messages, or {"messages": [...], "after_minutes": n}.
            if (is_array($turn) && array_key_exists('messages', $turn)) {
                if (!empty($turn['after_minutes'])) {
                    Carbon::setTestNow(now()->addMinutes((int) $turn['after_minutes']));
                }

                $turn = (array) $turn['messages'];
            }

            $messages = (array) (is_array($turn) ? $turn : [$turn]);
            $turns[] = $this->turn($phone, (string) ($scenario['name'] ?? 'Sandbox Customer'), $messages);
        }

        Carbon::setTestNow();

        return [
            'id' => $id,
            'base_id' => $baseId,
            'run' => $run,
            'title' => $scenario['title'] ?? '',
            'language' => $scenario['language'] ?? null,
            'expect' => $scenario['expect'] ?? [],
            'turns' => $turns,
            'checks' => $this->checks((array) ($scenario['expect'] ?? []), $turns),
        ];
    }

    private function interactive(): array
    {
        $this->info('Interactive sandbox. Type customer messages; separate several quick messages with " || ". Empty line ends.');
        $phone = '+91 90000 0'.random_int(1000, 9999);
        $turns = [];

        while (true) {
            $line = trim((string) $this->ask('Customer'));

            if ($line === '') {
                break;
            }

            $turns[] = $this->turn($phone, 'Sandbox Customer', array_map('trim', explode('||', $line)));
        }

        return ['id' => 'interactive', 'title' => 'Interactive session', 'turns' => $turns, 'checks' => []];
    }

    private function turn(string $phone, string $name, array $messages): array
    {
        $before = count($this->outbound);
        $draftsBefore = count($this->drafts);
        $batchId = null;
        $conversationId = null;

        foreach ($messages as $body) {
            if (Carbon::hasTestNow()) {
                // A shifted clock is frozen: keep messages in order.
                Carbon::setTestNow(now()->addSeconds(2));
            }

            $this->line('  Customer: '.$body);
            $result = app(WhatCrmMessageIngestionService::class)->process([
                'message_id' => 'wamid.SANDBOX-IN-'.Str::random(16),
                'number' => $phone, 'name' => $name, 'message' => (string) $body,
                'message_type' => 'text', 'direction' => 'incoming', 'message_at' => now()->toIso8601String(),
            ]);
            $batchId = $result['ai_reply_batch_id'] ?? $batchId;
            $conversationId = $result['conversation_id'] ?? $conversationId;
        }

        $started = microtime(true);
        $processed = false;
        $error = null;

        if ($batchId) {
            // Skip the buffer wait: the sandbox has no concurrent messages.
            WhatsAppAiReplyBatch::query()->whereKey($batchId)->where('status', 'pending')->update(['process_after' => now()->subSecond()]);

            try {
                $processed = app(WhatsAppAiReplyService::class)->processBatch($batchId);
            } catch (\Throwable $exception) {
                $error = get_class($exception).': '.\App\Support\SecretRedactor::message($exception);
            }
        }

        $latencyMs = (int) round((microtime(true) - $started) * 1000);
        $replies = array_slice($this->outbound, $before);
        $drafts = array_slice($this->drafts, $draftsBefore);

        foreach ($replies as $reply) {
            $this->line('  AI ['.$reply['channel'].']: '.$reply['body']);

            if (!empty($reply['retailer_ids'])) {
                $this->line('     cards: '.implode(', ', $reply['retailer_ids']));
            }
        }

        $conversation = $conversationId ? WhatsAppConversation::query()->find($conversationId) : null;
        $batch = $batchId ? WhatsAppAiReplyBatch::query()->find($batchId) : null;
        $usage = $batchId && Schema::hasTable('whatsapp_ai_usage_events')
            ? DB::table('whatsapp_ai_usage_events')->where('batch_id', $batchId)->get(['purpose', 'model', 'input_tokens', 'output_tokens', 'total_tokens', 'usage_reported', 'latency_ms', 'outcome'])->map(fn ($row) => (array) $row)->all()
            : [];

        foreach ($drafts as $draft) {
            if ($replies === [] && $draft['draft'] !== '') {
                $this->line('  AI draft (not sent): '.$draft['draft']);
            }
            if (is_array($draft['guard']) && empty($draft['guard']['valid'])) {
                $this->warn('  guard: '.json_encode($draft['guard']));
            }
        }

        if ($conversation && strtoupper((string) $conversation->conversation_owner) === 'HUMAN') {
            $this->warn('  -> handed to a person: '.($conversation->handoff_reason ?? 'unspecified'));
        }

        if ($error) {
            $this->error('  error: '.$error);
        }

        return [
            'customer' => $messages,
            'replies' => $replies,
            'drafts' => $drafts,
            'processed' => $processed,
            'batch_status' => optional($batch)->status,
            'batch_error' => optional($batch)->error,
            'error' => $error,
            'latency_ms' => $latencyMs,
            'usage' => $usage,
            'owner' => optional($conversation)->conversation_owner,
            'handoff_reason' => optional($conversation)->handoff_reason,
            'handoff_ack' => $conversationId ? WhatsAppAiReplyBatch::query()->where('conversation_id', $conversationId)->where('batch_type', 'handoff_ack')->value('status') : null,
            'state' => $this->publicState((array) optional($conversation)->ai_state),
        ];
    }

    /** State without phone numbers or names. */
    private function publicState(array $state): array
    {
        return array_diff_key($state, array_flip(['customer_name', 'name', 'phone', 'email', 'contact_number']));
    }

    /**
     * Mechanical checks only; conversation quality is judged by a person.
     */
    private function checks(array $expect, array $turns): array
    {
        $last = end($turns) ?: [];
        $text = mb_strtolower(implode("\n", array_map(fn ($t) => implode("\n", array_column($t['replies'], 'body')), $turns)));
        $checks = [];

        if (array_key_exists('handoff', $expect)) {
            $handedOff = strtoupper((string) ($last['owner'] ?? '')) === 'HUMAN';
            $checks['handoff'] = $handedOff === (bool) $expect['handoff'];
        }

        if (!empty($expect['handoff_reason'])) {
            $checks['handoff_reason'] = in_array($last['handoff_reason'] ?? null, (array) $expect['handoff_reason'], true);
        }

        foreach ((array) ($expect['must_not_contain'] ?? []) as $needle) {
            // A term that starts with a letter matches only at a word start
            // ("rs." is the rupee abbreviation, not the end of "passengers.").
            $lower = mb_strtolower((string) $needle);
            $checks['must_not_contain:'.$needle] = preg_match('/\p{L}/u', mb_substr($lower, 0, 1)) === 1
                ? preg_match('/(?<![\p{L}\p{N}])'.preg_quote($lower, '/').'/u', $text) !== 1
                : !str_contains($text, $lower);
        }

        foreach ((array) ($expect['must_contain_any'] ?? []) as $group => $needles) {
            $checks['must_contain_any:'.$group] = collect((array) $needles)->contains(fn ($n) => str_contains($text, mb_strtolower($n)));
        }

        if (array_key_exists('catalog_cards', $expect)) {
            $cards = collect($turns)->flatMap(fn ($t) => $t['replies'])->where('channel', 'meta_catalog')->count();
            $checks['catalog_cards'] = (bool) $expect['catalog_cards'] === ($cards > 0);
        }

        if (array_key_exists('catalog_messages_min', $expect)) {
            $checks['catalog_messages_min'] = collect($turns)->flatMap(fn ($t) => $t['replies'])->where('channel', 'meta_catalog')->count() >= (int) $expect['catalog_messages_min'];
        }

        if (array_key_exists('catalog_messages_max', $expect)) {
            $checks['catalog_messages_max'] = collect($turns)->flatMap(fn ($t) => $t['replies'])->where('channel', 'meta_catalog')->count() <= (int) $expect['catalog_messages_max'];
        }

        if (array_key_exists('catalog_type', $expect)) {
            $types = collect($turns)->flatMap(fn ($t) => $t['replies'])->where('channel', 'meta_catalog')->pluck('type')->all();
            $checks['catalog_type:'.$expect['catalog_type']] = in_array($expect['catalog_type'], $types, true);
        }

        if (!empty($expect['product_not_assigned'])) {
            // A recommendation alone never selects the lead's product.
            $checks['product_not_assigned'] = empty($last['state']['product_id']);
        }

        if (!empty($expect['no_product_name_question'])) {
            $checks['no_product_name_question'] = !preg_match('/which (?:specific )?(?:product|package|yacht|option) (?:would|do) you/u', $text);
        }

        if (array_key_exists('selection_status', $expect)) {
            $checks['selection_status:'.$expect['selection_status']] = (data_get($last, 'state.catalog_selection.status') ?? 'none') === $expect['selection_status'];
        }

        if (!empty($expect['selected_retailer'])) {
            $checks['selected_retailer'] = data_get($last, 'state.catalog_selection.retailer_id') === $expect['selected_retailer'];
        }

        $checks['no_errors'] = collect($turns)->every(fn ($t) => $t['error'] === null);

        // A customer turn while the AI owns the chat always gets an answer.
        $ownerBefore = 'AI';
        $silent = false;
        $duplicate = false;

        foreach ($turns as $turn) {
            $bodies = array_column(array_filter($turn['replies'], fn ($r) => $r['channel'] === 'whatcrm_text'), 'body');
            $silent = $silent || (strtoupper($ownerBefore) !== 'HUMAN' && $turn['replies'] === []);
            $duplicate = $duplicate || count($bodies) !== count(array_unique($bodies)) || count($bodies) > 2;
            $ownerBefore = (string) ($turn['owner'] ?? 'AI');
        }

        $checks['no_silent_turn'] = !$silent;
        $checks['no_duplicate_reply'] = !$duplicate;
        $checks['no_availability_claim'] = !$this->claimsAvailability($text);

        return $checks;
    }

    /** The same date/time availability rule the reply guard enforces. */
    private function claimsAvailability(string $text): bool
    {
        $guard = new \ReflectionClass(WhatsAppAiReplyGuardService::class);

        foreach (['AVAILABILITY_PATTERN', 'AVAILABILITY_DATE_PATTERN'] as $name) {
            foreach (preg_split('/\n+/', $text) ?: [] as $line) {
                // The fixed safe replies say "our team confirms availability"; they never state it.
                if (preg_match((string) $guard->getConstant($name), $line) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    private function summary(array $scenarios): array
    {
        $turns = collect($scenarios)->flatMap(fn ($s) => $s['turns']);
        $usage = $turns->flatMap(fn ($t) => $t['usage'])->where('purpose', 'reply');
        $latencies = $turns->pluck('latency_ms')->filter()->sort()->values();
        // Values only: check names repeat across scenarios and would collapse.
        $checks = collect($scenarios)->flatMap(fn ($s) => array_values($s['checks']));

        return [
            'scenarios' => count($scenarios),
            'turns' => $turns->count(),
            'replies_text' => $turns->flatMap(fn ($t) => $t['replies'])->where('channel', 'whatcrm_text')->count(),
            'replies_catalog' => $turns->flatMap(fn ($t) => $t['replies'])->where('channel', 'meta_catalog')->count(),
            'handoffs' => collect($scenarios)->filter(fn ($s) => strtoupper((string) (end($s['turns'])['owner'] ?? '')) === 'HUMAN')->count(),
            'errors' => $turns->whereNotNull('error')->count(),
            'tokens_reported_calls' => $usage->where('usage_reported', true)->count(),
            'input_tokens' => $usage->sum('input_tokens'),
            'output_tokens' => $usage->sum('output_tokens'),
            'total_tokens' => $usage->sum('total_tokens'),
            'avg_total_tokens_per_reply' => $usage->where('usage_reported', true)->count() ? (int) round($usage->sum('total_tokens') / $usage->where('usage_reported', true)->count()) : null,
            'latency_ms_p50' => $latencies->count() ? $latencies[(int) floor(($latencies->count() - 1) * 0.5)] : null,
            'latency_ms_p95' => $latencies->count() ? $latencies[(int) floor(($latencies->count() - 1) * 0.95)] : null,
            'checks_passed' => $checks->filter()->count(),
            'checks_total' => $checks->count(),
            'failed_checks' => collect($scenarios)->flatMap(fn ($s) => collect($s['checks'])->reject()->keys()->map(fn ($k) => $s['id'].': '.$k))->values()->all(),
            'guard_corrections' => $turns->flatMap(fn ($t) => $t['drafts'] ?? [])->pluck('guard_correction.outcome')->filter()->countBy()->all(),
            'consistency' => collect($scenarios)->groupBy('base_id')->filter(fn ($runs) => $runs->count() > 1)->map(fn ($runs) => [
                'runs' => $runs->count(),
                'all_checks_passed' => $runs->filter(fn ($s) => collect($s['checks'])->every(fn ($ok) => $ok))->count(),
                'handoff_reasons' => $runs->map(fn ($s) => end($s['turns'])['handoff_reason'] ?? null)->unique()->values()->all(),
                'selected' => $runs->map(fn ($s) => data_get(end($s['turns']), 'state.catalog_selection.retailer_id'))->unique()->values()->all(),
                'card_sets' => $runs->map(fn ($s) => collect($s['turns'])->flatMap(fn ($t) => $t['replies'])->where('channel', 'meta_catalog')->map(fn ($r) => implode(',', $r['retailer_ids']))->implode(' | '))->unique()->values()->all(),
            ])->all(),
        ];
    }

    private function write(array $report): string
    {
        $dir = (string) ($this->option('out') ?: storage_path('app/ai-sandbox/'.now()->format('Ymd-His')));

        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        file_put_contents($dir.'/report.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        if ($this->option('show-prompt')) {
            foreach ($this->sentInstructions as $hash => $instructions) {
                file_put_contents($dir.'/instructions-'.substr($hash, 0, 12).'.txt', $instructions);
            }
        }

        $md = ['# WhatsApp AI sandbox run', '', 'Prompt: '.implode(', ', $report['effective_prompt']['sources'] ?? []).' · safeguards '.implode(', ', $report['effective_prompt']['safeguards'] ?? []).' · '.$report['started_at'], ''];
        foreach ($report['scenarios'] as $scenario) {
            $md[] = '## '.$scenario['id'].' — '.$scenario['title'];
            foreach ($scenario['turns'] as $turn) {
                foreach ($turn['customer'] as $message) {
                    $md[] = '**Customer:** '.$message;
                }
                foreach ($turn['replies'] as $reply) {
                    $md[] = '**AI ('.$reply['channel'].'):** '.str_replace("\n", '  '."\n", $reply['body']).(!empty($reply['retailer_ids']) ? ' _[cards: '.implode(', ', $reply['retailer_ids']).']_' : '');
                }
                foreach ($turn['drafts'] ?? [] as $draft) {
                    if (!empty($draft['catalog_refs'])) {
                        $md[] = '> Catalog options offered to the AI ('.($draft['catalog_discovery']['mode'] ?? '?').', family '.($draft['catalog_discovery']['service_family'] ?? '-').', locations '.implode('/', (array) ($draft['catalog_discovery']['locations'] ?? [])).', excluded '.json_encode($draft['catalog_discovery']['excluded'] ?? []).'): '.collect($draft['catalog_refs'])->map(fn ($r, $k) => $k.'='.$r['retailer_id'])->implode(', ');
                        $md[] = '> AI selected: '.($draft['catalog_selected'] ? json_encode($draft['catalog_selected']) : 'none');
                    }
                }
                foreach ($turn['replies'] as $reply) {
                    if (!empty($reply['payload'])) {
                        $md[] = '';
                        $md[] = '```json';
                        $md[] = json_encode($reply['payload'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                        $md[] = '```';
                    }
                }
                $md[] = '_State: product_id '.($turn['state']['product_id'] ?? 'null').' · product_name '.($turn['state']['product_name'] ?? 'null').' · city '.($turn['state']['city'] ?? 'null').' · passengers '.($turn['state']['passengers'] ?? 'null').' · selection '.json_encode($turn['state']['catalog_selection'] ?? null, JSON_UNESCAPED_UNICODE).($turn['handoff_ack'] ? ' · handoff ack '.$turn['handoff_ack'] : '').collect($turn['drafts'] ?? [])->pluck('guard_correction.outcome')->filter()->map(fn ($o) => ' · guard correction '.$o)->implode('').'_';
                if ($turn['replies'] === []) {
                    foreach ($turn['drafts'] ?? [] as $draft) {
                        $md[] = '> AI draft, not sent: '.str_replace("\n", ' ', $draft['draft']).' — guard: '.json_encode($draft['guard']);
                    }
                }
                $md[] = '_'.$turn['latency_ms'].' ms · tokens '.(collect($turn['usage'])->sum('total_tokens') ?: '?').' · owner '.($turn['owner'] ?? '?').($turn['handoff_reason'] ? ' ('.$turn['handoff_reason'].')' : '').($turn['error'] ? ' · ERROR '.$turn['error'] : '').'_';
                $md[] = '';
            }
            if ($scenario['checks']) {
                $md[] = 'Checks: '.collect($scenario['checks'])->map(fn ($ok, $name) => ($ok ? 'PASS ' : 'FAIL ').$name)->implode('; ');
                $md[] = '';
            }
        }
        $md[] = '## Summary';
        $md[] = '```';
        $md[] = json_encode($report['summary'], JSON_PRETTY_PRINT);
        $md[] = '```';
        file_put_contents($dir.'/transcript.md', implode("\n", $md)."\n");

        return $dir;
    }
}
