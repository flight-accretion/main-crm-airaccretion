<?php

namespace Tests\Feature\Knowledge;

use App\Console\Commands\SyncDriveKnowledge;
use App\Console\Commands\SyncMetaCatalog;
use App\Models\AiKnowledgeItem;
use App\Models\MetaCatalogProduct;
use App\Models\User;
use App\Services\Knowledge\DriveKnowledgeSyncService;
use App\Services\Knowledge\KnowledgeDriveClient;
use App\Services\Knowledge\KnowledgeRetrievalService;
use App\Services\Knowledge\KnowledgeReviewService;
use App\Services\Knowledge\WebsiteCatalogIndex;
use App\Services\MetaCatalog\MetaCatalogSyncService;
use App\Services\WebsiteCatalogDataService;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\IsolatedWave2PostgresTestCase;
use Tests\Support\Knowledge\FakeKnowledgeDriveClient;
use Tests\Support\Knowledge\N8nKnowledgeFixtures;

/**
 * PostgreSQL acceptance for the Drive knowledge / Meta Catalog layer on the
 * isolated QA database. The new tables live only in a disposable schema
 * (search_path: disposable, public); the QA public schema and its migrations
 * table are never migrated. Drive and Meta are faked; no network.
 */
class AiKnowledgeDrivePostgresTest extends IsolatedWave2PostgresTestCase
{
    use N8nKnowledgeFixtures;

    private const GOA_URL = 'https://accretionaviation.com/yacht-in-goa';

    private const GOA_TEXT = "Yacht in Goa\nSail from Panjim jetty on a private yacht. Sunset cruise lasts two hours.\n"
        ."Accretion Aviation is a private aviation and charter company.\n"
        ."Cancellation: full refund if cancelled 48 hours before departure.";

    private string $schema;

    private string $original;

    private FakeKnowledgeDriveClient $drive;

    private string $productId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->original = DB::getDefaultConnection();
        $this->schema = 'ai_kn_qa_'.substr(str_replace('-', '', (string) Str::uuid()), 0, 12);
        $base = config('database.connections.pgsql');
        config([
            'database.connections.ai_kn' => array_merge($base, ['schema' => [$this->schema, 'public']]),
            'database.connections.ai_kn_peer' => array_merge($base, ['schema' => [$this->schema, 'public']]),
        ]);
        $db = DB::connection('ai_kn');
        $identity = $db->selectOne('select current_database() db, current_user as role');
        $this->assertSame('accretion_wave1_qa', $identity->db);
        $this->assertSame('accretion_wave1_qa_role', $identity->role);
        $db->statement('CREATE SCHEMA '.$this->schema);
        DB::purge('ai_kn');
        DB::setDefaultConnection('ai_kn');
        $this->assertSame($this->schema, DB::selectOne('select current_schema() as schema')->schema);

        require_once database_path('migrations/2026_12_16_134620_create_ai_knowledge_tables.php');
        require_once database_path('migrations/2026_12_26_100000_extend_ai_knowledge_for_drive_and_meta_catalog.php');
        (new \CreateAiKnowledgeTables())->up();
        (new \ExtendAiKnowledgeForDriveAndMetaCatalog())->up();

        config()->set('ai_knowledge.drive.folder_id', 'qa-folder');
        $this->drive = new FakeKnowledgeDriveClient();
        $this->app->instance(KnowledgeDriveClient::class, $this->drive);

        $this->productId = (string) Str::uuid();
        $index = new WebsiteCatalogIndex($this->app->make(WebsiteCatalogDataService::class));
        $index->useEntries([
            ['level' => 'location', 'url' => self::GOA_URL, 'slug' => 'yacht-in-goa', 'product_ids' => [$this->productId],
                'website_service_type_id' => 41, 'website_location_id' => 7, 'website_service_product_id' => null, 'city' => 'Goa', 'name' => 'Yacht in Goa', 'price' => null],
            ['level' => 'product', 'url' => 'https://accretionaviation.com/bay-star-goa-yacht', 'slug' => 'bay-star-goa-yacht', 'product_ids' => [$this->productId],
                'website_service_type_id' => 41, 'website_location_id' => 7, 'website_service_product_id' => 501, 'city' => 'Goa', 'name' => 'Bay Star', 'price' => '₹12,000'],
        ]);
        $this->app->instance(WebsiteCatalogIndex::class, $index);
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection($this->original);

        if (!preg_match('/^ai_kn_qa_[a-f0-9]{12}$/', $this->schema)) {
            throw new \RuntimeException('Unsafe cleanup.');
        }

        foreach (['ai_kn', 'ai_kn_peer'] as $name) {
            while (DB::connection($name)->transactionLevel() > 0) {
                DB::connection($name)->rollBack();
            }
        }

        DB::connection('ai_kn_peer')->statement('DROP SCHEMA IF EXISTS '.$this->schema.' CASCADE');
        DB::purge('ai_kn');
        DB::purge('ai_kn_peer');

        parent::tearDown();
    }

    private function goaDocument(): array
    {
        return $this->knowledgeDocument(self::GOA_URL, self::GOA_TEXT, [
            $this->knowledgeItem('company', 'company', 'About Accretion Aviation', 'Accretion Aviation is a private aviation and charter company.',
                ['Accretion Aviation is a private aviation and charter company.']),
            $this->knowledgeItem('goa', 'service', 'Yacht in Goa', 'Private yacht cruises in Goa sail from Panjim jetty; the sunset cruise lasts two hours.',
                ['Sail from Panjim jetty on a private yacht.', 'Sunset cruise lasts two hours.'], ['city' => 'Goa']),
            $this->knowledgeItem('cancel', 'faq_policy', 'Cancellation policy', 'Full refund if cancelled 48 hours before departure.',
                ['Cancellation: full refund if cancelled 48 hours before departure.'], ['metadata' => ['requires_policy_review' => true]]),
        ], 'partial', now()->subDays(2)->utc()->format('Y-m-d\TH:i:s.v\Z'));
    }

    private function item(string $label): AiKnowledgeItem
    {
        return AiKnowledgeItem::query()->where('item_key', $this->itemKey($label))->sole();
    }

    public function test_migration_shape_full_text_index_and_reversal_on_postgresql(): void
    {
        $this->assertNotNull(DB::selectOne("select 1 from pg_indexes where schemaname = ? and indexname = 'ai_knowledge_items_fts_idx' and indexdef ilike '%gin%'", [$this->schema]));
        $this->assertNotNull(DB::selectOne("select 1 from pg_indexes where schemaname = ? and indexname = 'meta_catalog_products_identity_unique'", [$this->schema]));
        $this->assertStringContainsString("'website_api'", (string) DB::selectOne("select column_default from information_schema.columns where table_schema = ? and table_name = 'ai_knowledge_sources' and column_name = 'provider'", [$this->schema])->column_default, 'Existing website rows keep the website_api provider.');

        (new \ExtendAiKnowledgeForDriveAndMetaCatalog())->down();
        foreach (['ai_knowledge_sync_runs', 'meta_catalog_products', 'meta_catalog_sync_runs'] as $table) {
            $this->assertFalse(Schema::hasTable($table), $table);
        }
        $this->assertFalse(Schema::hasColumn('ai_knowledge_sources', 'provider'));
        $this->assertFalse(Schema::hasColumn('ai_knowledge_items', 'mapping_status'));
        $this->assertTrue(Schema::hasTable('ai_knowledge_items'), 'The existing knowledge tables survive the rollback.');
        $this->assertNull(DB::selectOne("select 1 from pg_indexes where schemaname = ? and indexname = 'ai_knowledge_items_fts_idx'", [$this->schema]));

        (new \ExtendAiKnowledgeForDriveAndMetaCatalog())->up();
        $this->assertTrue(Schema::hasTable('meta_catalog_products'));
        $this->assertFalse(Schema::hasTable('migrations') && DB::table('migrations')->where('migration', '2026_12_26_100000_extend_ai_knowledge_for_drive_and_meta_catalog')->exists(), 'The QA migrations table is never touched.');
    }

    public function test_sync_publish_and_full_text_retrieval_run_on_postgresql(): void
    {
        $this->drive->put(...$this->goaDocument());

        $result = $this->app->make(DriveKnowledgeSyncService::class)->run();

        $this->assertSame('success', $result['status']);
        $this->assertSame(['approved', 'mapped'], [$this->item('goa')->approval_status, $this->item('goa')->mapping_status]);
        $this->assertSame('pending_review', $this->item('cancel')->approval_status);

        app(KnowledgeReviewService::class)->decide($this->item('cancel'), 'approve', User::where('email', 'admin@wave1.invalid')->sole(), 'QA approval', 1);
        $product = new \App\Models\Product();
        $product->forceFill(['id' => $this->productId, 'website_service_type_id' => 41]);

        $retrieved = app(KnowledgeRetrievalService::class)->retrieve(collect([$product]), ['city' => 'Goa', 'current_customer_message' => 'what is the cancellation and refund policy for the yacht?']);

        $this->assertStringContainsString('48 hours', $retrieved['text']);
        $this->assertStringContainsString('Panjim jetty', $retrieved['text']);
        $this->assertSame(['41:7'], $retrieved['covered_locations']);

        // Re-running is idempotent on PostgreSQL as well.
        $again = $this->app->make(DriveKnowledgeSyncService::class)->run(true);
        $this->assertSame(0, $again['counts']['items_created'] + $again['counts']['items_changed']);
        $this->assertSame(3, DB::table('ai_knowledge_revisions')->where('change_reason', 'drive_created')->count());
    }

    public function test_drive_and_meta_sync_are_exclusive_across_database_sessions(): void
    {
        $this->drive->put(...$this->goaDocument());
        $peer = DB::connection('ai_kn_peer');

        foreach ([[SyncDriveKnowledge::LOCK_KEY, 'ai:sync-drive-knowledge', 'already running'], [SyncMetaCatalog::LOCK_KEY, 'meta:sync-catalog', 'already running']] as [$key, $command, $message]) {
            $peer->selectOne('SELECT pg_advisory_lock(CAST(? AS bigint))', [$key]);

            try {
                Artisan::call($command);
                $this->assertStringContainsString($message, Artisan::output(), $command.' must skip while another container runs it.');
            } finally {
                $peer->selectOne('SELECT pg_advisory_unlock(CAST(? AS bigint))', [$key]);
            }
        }

        $this->assertSame([], $this->drive->requestedFolders, 'A skipped run makes no Drive call.');
        $this->assertSame(0, AiKnowledgeItem::count());

        $this->assertSame(0, Artisan::call('ai:sync-drive-knowledge'));
        $this->assertSame(3, AiKnowledgeItem::count());
        $this->assertSame(1, (int) $peer->selectOne('SELECT CASE WHEN pg_try_advisory_lock(CAST(? AS bigint)) THEN 1 ELSE 0 END AS acquired', [SyncDriveKnowledge::LOCK_KEY])->acquired, 'The finished run released its lock.');
        $peer->selectOne('SELECT pg_advisory_unlock(CAST(? AS bigint))', [SyncDriveKnowledge::LOCK_KEY]);
    }

    public function test_concurrent_reviewers_are_serialized_by_the_row_lock_and_version_check(): void
    {
        $this->drive->put(...$this->goaDocument());
        $this->app->make(DriveKnowledgeSyncService::class)->run();
        $item = $this->item('cancel');
        $peer = DB::connection('ai_kn_peer');
        $reviewer = User::where('email', 'owner@wave1.invalid')->sole();

        // Reviewer B holds the row while deciding.
        $peer->beginTransaction();
        $peer->selectOne('SELECT id FROM ai_knowledge_items WHERE id = ? FOR UPDATE', [$item->id]);
        DB::statement("SET lock_timeout = '300ms'");

        try {
            app(KnowledgeReviewService::class)->decide($item, 'approve', $reviewer, null, 1);
            $this->fail('Reviewer A must wait for the row lock.');
        } catch (QueryException $exception) {
            $this->assertSame('55P03', $exception->getCode(), 'lock_not_available');
        } finally {
            DB::statement('SET lock_timeout = 0');
        }

        $peer->update('UPDATE ai_knowledge_items SET version = version + 1, approval_status = ? WHERE id = ?', ['rejected', $item->id]);
        $peer->commit();

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('changed since you opened it');

        try {
            app(KnowledgeReviewService::class)->decide($item, 'approve', $reviewer, null, 1);
        } finally {
            $this->assertSame('rejected', $this->item('cancel')->approval_status, 'The later decision did not overwrite the earlier one.');
        }
    }

    public function test_meta_catalog_upserts_are_idempotent_under_the_unique_identity(): void
    {
        config()->set('meta_catalog.access_token', 'qa-token');
        config()->set('meta_catalog.catalog_id', '1843230583459016');
        config()->set('meta_catalog.retries', 1);
        // The QA bootstrap installs a throwing Http fake first; replace it for this test only.
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(function ($request) {
            return str_contains($request->url(), '/products')
                ? Http::response(['data' => [['id' => '29315754391429414', 'retailer_id' => 'bay-star-goa-yacht', 'name' => 'Bay Star Yacht in Goa',
                    'price' => '₹12,000.00', 'currency' => 'INR', 'availability' => 'in stock', 'url' => 'https://www.accretionaviation.com/bay-star-goa-yacht']]])
                : Http::response(['id' => '1843230583459016', 'name' => 'QA', 'product_count' => 1]);
        });

        $first = $this->app->make(MetaCatalogSyncService::class)->run();
        $second = $this->app->make(MetaCatalogSyncService::class)->run();

        $this->assertSame(['complete', 1], [$first['status'], $first['counts']['created']], json_encode($first['error']));
        $this->assertSame(['complete', 1], [$second['status'], $second['counts']['unchanged']]);
        $item = MetaCatalogProduct::query()->sole();
        $this->assertSame(['mapped', 501, 1200000], [$item->mapping_status, $item->website_service_product_id, $item->price_minor]);

        $this->expectException(QueryException::class);
        DB::table('meta_catalog_products')->insert(['id' => (string) Str::uuid(), 'catalog_id' => '1843230583459016', 'retailer_id' => 'bay-star-goa-yacht',
            'content_hash' => str_repeat('0', 64), 'first_seen_at' => now(), 'last_seen_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_review_ui_is_limited_to_owner_and_admin_roles(): void
    {
        $this->drive->put(...$this->goaDocument());
        $this->app->make(DriveKnowledgeSyncService::class)->run();
        $item = $this->item('cancel');

        // Every write below (sessions, audits on public tables) is rolled back.
        DB::beginTransaction();

        foreach (['sales-executive', 'sales-manager', 'operations', 'accounts', 'hr'] as $slug) {
            $user = User::where('email', $slug.'@wave1.invalid')->sole();
            $this->actingAs($user)->get(route('admin.ai-knowledge.index'))->assertForbidden();
            $this->actingAs($user)->post(route('admin.ai-knowledge.decide', $item), ['action' => 'approve', 'version' => 1])->assertForbidden();
        }
        $this->assertSame('pending_review', $this->item('cancel')->approval_status);

        foreach (['admin', 'owner', 'super-admin'] as $slug) {
            $user = User::where('email', $slug.'@wave1.invalid')->sole();
            $index = $this->actingAs($user)->get(route('admin.ai-knowledge.index'))->assertOk();
            $this->assertStringContainsString('no-store', (string) $index->headers->get('Cache-Control'));
            $index->assertSee('data-ai-knowledge-review', false)->assertSee('Cancellation policy');
            // The direct mapping link is for the Owner and Super Admin; an Admin keeps page access.
            $slug === 'admin' ? $index->assertDontSee('AI Knowledge Mapping') : $index->assertSee('AI Knowledge Mapping');
            $this->actingAs($user)->get(route('admin.ai-knowledge.pages'))->assertOk();
            $this->actingAs($user)->get(route('admin.ai-knowledge.show', $item))->assertOk()
                ->assertSee('data-ai-knowledge-decision', false)->assertSee('Cancellation: full refund if cancelled 48 hours before departure.');
        }

        $this->actingAs(User::where('email', 'owner@wave1.invalid')->sole())
            ->post(route('admin.ai-knowledge.decide', $item), ['action' => 'approve', 'version' => 1, 'note' => 'QA'])
            ->assertRedirect();
        $this->assertSame('approved', $this->item('cancel')->approval_status);

        DB::rollBack();
    }

    public function test_catalog_url_mapping_reprocessing_and_runtime_retrieval_with_null_website_ids_on_postgresql(): void
    {
        config()->set('meta_catalog.catalog_id', 'QA-CAT');
        config()->set('ai_knowledge.retrieval.enabled', true);
        config()->set('ai_knowledge.drive.consumption_enabled', true);
        $this->app->make(WebsiteCatalogIndex::class)->useEntries([]);
        DB::beginTransaction();

        try {
            $this->drive->put(...$this->goaDocument());
            $this->app->make(DriveKnowledgeSyncService::class)->run();
            $this->assertSame(['pending_mapping', null], [$this->item('goa')->approval_status, $this->item('goa')->product_id]);

            $product = \App\Models\Product::query()->create(['id' => $this->productId, 'product' => 'QA Yacht in Goa', 'status' => 1])->refresh();
            $this->assertNull($product->website_service_type_id);
            MetaCatalogProduct::query()->create([
                'catalog_id' => 'QA-CAT', 'retailer_id' => 'yacht-in-goa', 'name' => 'Yacht in Goa', 'url' => 'https://www.accretionaviation.com/yacht-in-goa/',
                'availability' => 'in stock', 'content_hash' => hash('sha256', 'qa'), 'is_present' => true, 'first_seen_at' => now(), 'last_seen_at' => now(),
                'mapping_status' => 'mapped', 'product_id' => $this->productId, 'mapping_notes' => ['url_folder_map:qa', 'city:goa'],
            ]);

            $this->app->make(DriveKnowledgeSyncService::class)->run(true);
            $item = $this->item('goa');
            $this->assertSame(['approved', 'mapped', $this->productId, null], [$item->approval_status, $item->mapping_status, (string) $item->product_id, $item->website_service_type_id]);
            $this->assertSame('pending_review', $this->item('cancel')->approval_status);
            $this->assertSame('approved', $this->item('company')->approval_status);

            $runtime = $this->app->make(\App\Services\WhatsAppAiRuntimeDataService::class);
            $method = new \ReflectionMethod($runtime, 'websiteProductAiNotes');
            $method->setAccessible(true);
            $products = \App\Models\Product::query()->whereKey($this->productId)->get();
            $notes = $method->invoke($runtime, null, $products, ['product_id' => $this->productId, 'city' => 'Goa', 'current_customer_message' => 'Where do we board?']);
            $this->assertStringContainsString('Panjim jetty', $notes);
            $this->assertStringNotContainsString('48 hours', $notes);
            $other = $method->invoke($runtime, null, $products, ['service_family' => 'yacht', 'city' => 'Mumbai', 'current_customer_message' => 'Where do we board?']);
            $this->assertStringNotContainsString('Panjim', $other);
        } finally {
            DB::rollBack();
        }
    }

    public function test_source_pages_are_mapped_and_withdrawn_from_the_review_screen_on_postgresql(): void
    {
        config()->set('meta_catalog.catalog_id', 'QA-CAT');
        $this->app->make(WebsiteCatalogIndex::class)->useEntries([]);
        DB::beginTransaction();

        try {
            $this->drive->put(...$this->goaDocument());
            $this->app->make(DriveKnowledgeSyncService::class)->run();
            \App\Models\Product::query()->create(['id' => $this->productId, 'product' => 'QA Yacht in Goa', 'status' => 1]);
            $page = \App\Services\Knowledge\WebsiteUrl::canonical($this->item('goa')->source_url);
            $confirm = ['action' => 'confirm', 'url' => $page, 'product_id' => $this->productId, 'cities' => 'Goa, Panjim', 'version' => 0, 'note' => 'QA'];

            foreach (['sales-executive', 'sales-manager', 'operations', 'accounts', 'hr'] as $slug) {
                $user = User::where('email', $slug.'@wave1.invalid')->sole();
                $this->actingAs($user)->get(route('admin.ai-knowledge.pages'))->assertForbidden();
                $this->actingAs($user)->post(route('admin.ai-knowledge.pages.decide'), $confirm)->assertForbidden();
            }

            $owner = User::where('email', 'owner@wave1.invalid')->sole();
            $this->actingAs($owner)->get(route('admin.ai-knowledge.pages'))->assertOk()
                ->assertSee('data-ai-knowledge-pending-page', false)->assertSee($page)->assertSee('QA Yacht in Goa');
            $this->actingAs($owner)->post(route('admin.ai-knowledge.pages.decide'), $confirm)->assertSessionHas('success');
            $this->assertSame(['approved', 'mapped', $this->productId], [$this->item('goa')->approval_status, $this->item('goa')->mapping_status, (string) $this->item('goa')->product_id]);
            $this->assertSame('pending_review', $this->item('cancel')->approval_status);
            $this->actingAs($owner)->post(route('admin.ai-knowledge.pages.decide'), $confirm)->assertSessionHas('error');

            $this->actingAs($owner)->get(route('admin.ai-knowledge.pages', ['view' => 'confirmed']))->assertOk()->assertSee('goa, panjim');
            $this->actingAs($owner)->post(route('admin.ai-knowledge.pages.decide'), ['action' => 'withdraw', 'url' => $page, 'version' => 1, 'note' => 'QA end'])->assertSessionHas('success');
            $this->assertSame(['pending_mapping', false], [$this->item('goa')->approval_status, $this->item('goa')->is_active]);
        } finally {
            DB::rollBack();
        }
    }

    public function test_the_predeployment_script_runs_read_only_on_postgresql(): void
    {
        $this->app->make(WebsiteCatalogIndex::class)->useEntries([]);
        $this->drive->put(...$this->goaDocument());
        $this->app->make(DriveKnowledgeSyncService::class)->run();
        ob_start();
        include base_path('scripts/knowledge-mapping-predeploy-report.php');
        $this->assertStringContainsString('needs_owner_decision', ob_get_clean());
    }

    public function test_product_mapping_report_reads_imported_sources_on_postgresql(): void
    {
        $dir = storage_path('framework/testing/mapping-pg-'.Str::random(6));
        $snapshot = fn () => json_encode(array_map(
            fn ($table) => DB::table($table)->orderBy('id')->get()->toArray(),
            ['products', 'services', 'ai_knowledge_sources', 'ai_knowledge_items', 'meta_catalog_products']
        ));

        DB::beginTransaction();

        try {
            $this->assertSame(0, Artisan::call('ai:product-mapping-report', ['--out' => $dir.'/empty']), 'Empty knowledge tables.');

            $this->drive->put(...$this->goaDocument());
            $this->app->make(DriveKnowledgeSyncService::class)->run();
            \App\Models\AiKnowledgeSource::query()->where('source_url', self::GOA_URL)->sole()->update(['name' => 'Goa yacht page (imported)']);
            \App\Models\Product::query()->create(['id' => $this->productId, 'product' => 'Goa Yacht', 'status' => 1]);

            $before = $snapshot();
            $this->assertSame(0, Artisan::call('ai:product-mapping-report', ['--out' => $dir.'/populated']));
            $this->assertSame($before, $snapshot(), 'Read-only on PostgreSQL.');

            $row = collect(json_decode(file_get_contents($dir.'/populated/report.json'), true))->firstWhere('crm_product_id', $this->productId);
            $this->assertSame(self::GOA_URL, $row['url_candidates'][0]['url']);
            $this->assertSame('Goa yacht page (imported)', $row['url_candidates'][0]['title']);
            $this->assertStringContainsString(self::GOA_URL, file_get_contents($dir.'/populated/report.csv'));
            $this->assertStringContainsString(self::GOA_URL, file_get_contents($dir.'/populated/report.md'));
        } finally {
            DB::rollBack();
            File::deleteDirectory($dir);
        }
    }

    public function test_learning_scope_review_is_limited_to_owner_and_admin_roles(): void
    {
        $source = \App\Models\AiKnowledgeSource::query()->create([
            'source_key' => \App\Services\WhatsApp\WhatsAppAiSalesLearningService::SOURCE_KEY,
            'source_type' => 'crm_learning', 'name' => 'Weekly WhatsApp sales learning', 'is_active' => true, 'sync_status' => 'pending',
        ]);
        $content = "When: customer hesitates between two options\nDo: summarise both briefly and ask which matters more to them";
        $technique = new AiKnowledgeItem();
        $technique->forceFill([
            'source_id' => $source->id, 'item_key' => 'sales_technique:qa'.substr(hash('sha256', $content), 0, 30),
            'knowledge_type' => 'sales_technique', 'title' => 'objection_handling', 'language' => 'en', 'content' => $content,
            'metadata' => ['source' => 'weekly_learning', 'authoritative' => false, 'learning_run_id' => null, 'classification' => 'review', 'status_reason' => 'factual_or_policy_term'],
            'content_hash' => hash('sha256', $content), 'verified_at' => now(),
            'mapping_status' => AiKnowledgeItem::MAPPING_GLOBAL, 'scope_level' => 'company',
            'approval_status' => AiKnowledgeItem::STATUS_PENDING_REVIEW, 'is_active' => false, 'version' => 1,
        ])->save();

        // A Drive item must not leak into the learning scope, and vice versa.
        $this->drive->put(...$this->goaDocument());
        $this->app->make(DriveKnowledgeSyncService::class)->run();

        DB::beginTransaction();

        foreach (['sales-executive', 'sales-manager', 'operations', 'accounts', 'hr'] as $slug) {
            $user = User::where('email', $slug.'@wave1.invalid')->sole();
            $this->actingAs($user)->get(route('admin.ai-knowledge.index', ['scope' => 'learning']))->assertForbidden();
            $this->actingAs($user)->get(route('admin.ai-knowledge.show', $technique))->assertForbidden();
            $this->actingAs($user)->post(route('admin.ai-knowledge.decide', $technique), ['action' => 'approve', 'version' => 1])->assertForbidden();
        }
        $this->assertSame(AiKnowledgeItem::STATUS_PENDING_REVIEW, $technique->fresh()->approval_status);

        foreach (['admin', 'owner', 'super-admin'] as $slug) {
            $user = User::where('email', $slug.'@wave1.invalid')->sole();
            $index = $this->actingAs($user)->get(route('admin.ai-knowledge.index', ['scope' => 'learning']))->assertOk();
            $this->assertStringContainsString('no-store', (string) $index->headers->get('Cache-Control'));
            $index->assertSee('data-ai-knowledge-learning-panel', false)
                ->assertSee(route('admin.ai-knowledge.show', $technique), false)
                ->assertDontSee('Cancellation policy');
            $this->actingAs($user)->get(route('admin.ai-knowledge.index'))->assertOk()
                ->assertSee('Cancellation policy')->assertDontSee(route('admin.ai-knowledge.show', $technique), false);
            $this->actingAs($user)->get(route('admin.ai-knowledge.show', $technique))->assertOk()
                ->assertSee('data-ai-knowledge-decision', false);
        }

        $this->actingAs($user)->get(route('admin.ai-knowledge.index', ['scope' => 'not-a-scope']))->assertStatus(302);

        $this->actingAs(User::where('email', 'owner@wave1.invalid')->sole())
            ->post(route('admin.ai-knowledge.decide', $technique), ['action' => 'approve', 'version' => 1, 'note' => 'QA learning approval'])
            ->assertRedirect();
        $approved = $technique->fresh();
        $this->assertSame(AiKnowledgeItem::STATUS_APPROVED, $approved->approval_status);
        $this->assertTrue((bool) $approved->is_active);
        $this->assertSame(2, (int) $approved->version);
        $this->assertNotNull($approved->reviewed_by);

        DB::rollBack();
    }
}
