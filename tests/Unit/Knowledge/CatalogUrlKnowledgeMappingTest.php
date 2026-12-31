<?php

namespace Tests\Unit\Knowledge;

use App\Models\AiKnowledgeItem;
use App\Models\AiKnowledgeRevision;
use App\Models\AiKnowledgeSource;
use App\Models\MetaCatalogProduct;
use App\Models\Product;
use App\Services\Knowledge\DriveKnowledgeSyncService;
use App\Services\Knowledge\KnowledgePageMappingService;
use App\Services\Knowledge\KnowledgeReviewService;
use App\Services\WebsiteCatalogAiNotesService;
use App\Services\WhatsAppAiRuntimeDataService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\Knowledge\KnowledgeSqliteTestCase;

/**
 * Production shape: no CRM product has a website_service_type_id, so the
 * website index is empty and the only verified link between a website page
 * and a CRM product is the exact URL of a mapped Meta Catalog item.
 */
class CatalogUrlKnowledgeMappingTest extends KnowledgeSqliteTestCase
{
    private const BAY_STAR_URL = 'https://www.accretionaviation.com/motor-yacht-goa/bay-star.php';

    private const TEXT = "Bay Star yacht in Goa\nBay Star boards at Panjim jetty. The deck hosts up to 20 guests.\n"
        ."Bay Star cruise costs Rs. 9,999 on weekdays.\nCancellation: full refund if cancelled 48 hours before departure.\n"
        .'Carry a light jacket for the evening.';

    private Product $yachtGoa;

    private Product $yachtMumbai;

    private Product $heliMumbai;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(fn () => Http::response(['error' => 'no network in this test'], 599));
        Product::query()->delete();
        $this->index->useEntries([]);

        $this->yachtGoa = $this->unmappedProduct('Yacht in Goa');
        $this->yachtMumbai = $this->unmappedProduct('Yacht in Mumbai');
        $this->heliMumbai = $this->unmappedProduct('Helicopter Tour Mumbai');

        $this->catalogItem('bay-star', self::BAY_STAR_URL, $this->yachtGoa, ['goa']);
        $this->catalogItem('sea-hawk', 'https://www.accretionaviation.com/sail-yacht-mumbai/sea-hawk.php', $this->yachtMumbai, ['mumbai']);

        config()->set('meta_catalog.catalog_id', 'CAT-1');
        config()->set('ai_knowledge.retrieval.enabled', true);
        config()->set('ai_knowledge.drive.consumption_enabled', true);
    }

    private function unmappedProduct(string $name): Product
    {
        return Product::query()->create(['id' => (string) Str::uuid(), 'product' => $name, 'status' => 1])->refresh();
    }

    private function catalogItem(string $retailerId, string $url, ?Product $product, array $cities, array $overrides = []): MetaCatalogProduct
    {
        return MetaCatalogProduct::query()->create(array_merge([
            'catalog_id' => 'CAT-1', 'retailer_id' => $retailerId, 'name' => $retailerId, 'url' => $url,
            'availability' => 'in stock', 'visibility' => 'published', 'currency' => 'INR', 'price_minor' => 1200000,
            'content_hash' => hash('sha256', $retailerId.$url), 'is_present' => true, 'first_seen_at' => now(), 'last_seen_at' => now(),
            'mapping_status' => 'mapped', 'product_id' => $product ? (string) $product->id : null,
            'mapping_notes' => array_merge(['url_folder_map:test'], array_map(fn ($city) => 'city:'.$city, $cities)),
        ], $overrides));
    }

    private function boarding(array $overrides = []): array
    {
        return $this->knowledgeItem('boarding', 'product', 'Bay Star boarding', 'The Bay Star yacht boards at Panjim jetty.',
            ['Bay Star boards at Panjim jetty.'], $overrides);
    }

    private function documentItems(): array
    {
        return [
            $this->boarding(['city' => 'Goa', 'metadata' => ['service_name' => 'Yacht rental']]),
            $this->knowledgeItem('capacity', 'service', 'Bay Star capacity', 'The deck hosts up to 20 guests.', ['The deck hosts up to 20 guests.']),
            $this->knowledgeItem('cost', 'product', 'Bay Star weekday cruise', 'The Bay Star weekday cruise costs Rs. 9,999 and boards at Panjim.',
                ['Bay Star cruise costs Rs. 9,999 on weekdays.'], ['city' => 'Goa']),
            $this->knowledgeItem('cancel', 'faq_policy', 'Cancellation', 'Full refund if cancelled 48 hours before departure.',
                ['Cancellation: full refund if cancelled 48 hours before departure.'], ['metadata' => ['requires_policy_review' => true]]),
            $this->knowledgeItem('jacket', 'sales_guidance', 'What to carry', 'Guests should carry a light jacket for the evening.', ['Carry a light jacket for the evening.']),
        ];
    }

    private function putBayStar(?array $items = null, string $text = self::TEXT, string $fetchedAt = '2026-08-20T10:00:00.000Z', string $url = self::BAY_STAR_URL): void
    {
        $this->putDocument($this->knowledgeDocument($url, $text, $items ?? $this->documentItems(), 'complete', $fetchedAt));
    }

    private function sync(bool $force = false): array
    {
        return $this->app->make(DriveKnowledgeSyncService::class)->run($force);
    }

    private function item(string $label): AiKnowledgeItem
    {
        return AiKnowledgeItem::query()->where('item_key', $this->itemKey($label))->sole();
    }

    private function notes(array $state): string
    {
        $runtime = app(WhatsAppAiRuntimeDataService::class);
        $method = new \ReflectionMethod($runtime, 'websiteProductAiNotes');
        $method->setAccessible(true);

        return $method->invoke($runtime, null, Product::query()->where('status', 1)->orderBy('product')->get(), $state);
    }

    /** Tests of the exact catalog link alone; approved address rules have their own tests below. */
    private function withoutPageRules(): void
    {
        config()->set('ai_knowledge.page_rules.host', null);
    }

    // ---- Mapping ----------------------------------------------------------

    public function test_exact_catalog_url_maps_and_publishes_with_a_null_website_service_type(): void
    {
        $this->putBayStar();
        $this->sync();

        $item = $this->item('boarding');
        $this->assertSame(['approved', 'mapped', 'product', true], [$item->approval_status, $item->mapping_status, $item->scope_level, $item->is_active]);
        $this->assertSame((string) $this->yachtGoa->id, (string) $item->product_id);
        $this->assertSame([null, null, null, null], [$item->website_service_type_id, $item->website_service_product_id, $item->website_location_id, $item->website_product_slug], 'Website IDs are never invented.');
        $this->assertContains('meta_catalog_url', $item->metadata['mapping_notes']);
        $this->assertFalse($item->metadata['commercial_authority']);

        $capacity = $this->item('capacity');
        $this->assertSame(['approved', 'Goa'], [$capacity->approval_status, ucfirst((string) $capacity->city)], 'The one verified catalog city fills a missing city.');
    }

    public function test_policy_and_unscoped_guidance_stay_pending_review(): void
    {
        $this->putBayStar();
        $this->sync();

        foreach (['cancel', 'jacket'] as $label) {
            $item = $this->item($label);
            $this->assertSame(['pending_review', false], [$item->approval_status, $item->is_active], $label);
        }
    }

    /** @dataProvider rejectedCatalogRelations */
    public function test_unverified_conflicting_or_ambiguous_relations_are_not_mapped(callable $change, string $expected): void
    {
        $this->withoutPageRules();
        $change($this);
        $this->putBayStar([$this->boarding(['city' => 'Goa', 'metadata' => ['service_name' => 'Yacht rental']])]);
        $this->sync();

        $item = $this->item('boarding');
        $this->assertSame([$expected, 'pending_mapping', false], [$item->mapping_status, $item->approval_status, $item->is_active]);
        $this->assertNull($item->product_id);
    }

    public function rejectedCatalogRelations(): array
    {
        $bay = fn () => MetaCatalogProduct::query()->where('retailer_id', 'bay-star');

        return [
            'two CRM products for one URL' => [fn ($t) => $t->catalogItem('bay-star-2', 'https://accretionaviation.com/motor-yacht-goa/bay-star.php/', $t->yachtMumbai, ['goa']), 'ambiguous'],
            'conflicting catalog row beside a mapped one' => [fn ($t) => $t->catalogItem('bay-star-2', self::BAY_STAR_URL, null, [], ['mapping_status' => 'conflict']), 'conflict'],
            'catalog item not mapped' => [fn () => $bay()->update(['mapping_status' => 'unmapped']), 'unmapped'],
            'inactive CRM product' => [fn ($t) => $t->yachtGoa->update(['status' => 0]), 'unmapped'],
            'missing CRM product' => [fn () => $bay()->update(['product_id' => (string) Str::uuid()]), 'unmapped'],
            'other city' => [fn () => $bay()->update(['mapping_notes' => json_encode(['city:mumbai'])]), 'conflict'],
            'other service' => [fn ($t) => $bay()->update(['product_id' => (string) $t->unmappedProduct('Hot Air Balloon')->id]), 'conflict'],
            'only a similar URL' => [fn () => $bay()->update(['url' => 'https://www.accretionaviation.com/motor-yacht-goa/bay-star-deluxe.php']), 'unmapped'],
        ];
    }

    public function test_supplied_identifiers_must_agree_with_the_catalog(): void
    {
        $this->putBayStar([
            $this->boarding(['product_id' => (string) $this->yachtMumbai->id]),
            $this->knowledgeItem('capacity', 'service', 'Bay Star capacity', 'The deck hosts up to 20 guests.', ['The deck hosts up to 20 guests.'], ['website_service_product_id' => 999]),
            $this->knowledgeItem('agrees', 'product', 'Bay Star deck', 'The Bay Star deck hosts up to 20 guests.', ['The deck hosts up to 20 guests.'], ['product_id' => (string) $this->yachtGoa->id]),
        ]);
        $this->sync();

        $this->assertSame('conflict', $this->item('boarding')->mapping_status);
        $this->assertSame(['unmapped', ['identifier_not_verified']], [$this->item('capacity')->mapping_status, $this->item('capacity')->metadata['mapping_notes']]);
        $this->assertSame('mapped', $this->item('agrees')->mapping_status);
    }

    public function test_verified_website_mapping_keeps_priority_over_the_catalog(): void
    {
        $website = $this->product('Website Yacht', 41);
        $this->index->useEntries([[
            'level' => 'product', 'url' => 'https://accretionaviation.com/motor-yacht-goa/bay-star.php', 'slug' => 'bay-star',
            'product_ids' => [(string) $website->id], 'website_service_type_id' => 41, 'website_location_id' => 7,
            'website_service_product_id' => 501, 'city' => 'Goa', 'name' => 'Bay Star', 'price' => null,
        ]]);
        $this->putBayStar([$this->boarding()]);
        $this->sync();

        $this->assertSame([(string) $website->id, 501], [(string) $this->item('boarding')->product_id, $this->item('boarding')->website_service_product_id]);
    }

    public function test_a_reviewed_page_maps_its_stored_items_at_once_and_survives_later_syncs(): void
    {
        $page = 'https://www.accretionaviation.com/yacht-guide.php';
        $this->putBayStar(null, self::TEXT, '2026-08-20T10:00:00.000Z', $page);
        $this->sync();
        $this->assertSame('pending_mapping', $this->item('boarding')->approval_status);

        $reviewer = $this->createSalesUser('Reviewer');
        $service = app(KnowledgePageMappingService::class);
        $counts = $service->confirm($page, (string) $this->yachtGoa->id, ['Goa', ' '], $reviewer, 'Checked the page.', 0);

        $this->assertSame([0, 3], [$counts['published_product_items_before'], $counts['published_product_items_after']]);
        $item = $this->item('boarding');
        $this->assertSame(['approved', 'mapped', (string) $this->yachtGoa->id], [$item->approval_status, $item->mapping_status, (string) $item->product_id]);
        $this->assertSame(['pending_review', 'pending_review'], [$this->item('cancel')->approval_status, $this->item('jacket')->approval_status], 'A page decision approves no policy or guidance.');
        $this->assertStringContainsString('Panjim jetty', $this->notes(['current_customer_message' => 'yacht in goa']));

        $decision = AiKnowledgeItem::query()->where('knowledge_type', 'page_mapping')->sole();
        $this->assertSame([false, (string) $reviewer->id, 'Checked the page.', ['goa']], [$decision->is_active, (string) $decision->reviewed_by, $decision->review_note, $decision->metadata['cities']]);
        $this->assertSame(1, AiKnowledgeRevision::query()->where('knowledge_item_id', $decision->id)->count());

        $revisions = AiKnowledgeRevision::query()->count();
        $this->sync(true);
        $this->assertSame($revisions, AiKnowledgeRevision::query()->count(), 'The next import keeps the decision and changes nothing.');

        // Stale screen, missing note, then a withdrawal.
        foreach ([fn () => $service->confirm($page, (string) $this->yachtMumbai->id, [], $reviewer, null, 0), fn () => $service->withdraw($page, $reviewer, ' ', 1)] as $refused) {
            try {
                $refused();
                $this->fail('Refused decision was accepted.');
            } catch (\DomainException $exception) {
                $this->assertSame('approved', $this->item('boarding')->approval_status);
            }
        }

        $service->withdraw($page, $reviewer, 'Page now lists several yachts.', 1);
        $this->assertSame(['pending_mapping', false, null], [$this->item('boarding')->approval_status, $this->item('boarding')->is_active, $this->item('boarding')->product_id]);
        $this->assertNull($this->item('capacity')->city, 'A city that came from the mapping goes with it.');
        $this->assertStringNotContainsString('Panjim', $this->notes(['current_customer_message' => 'yacht in goa']));

        $service->confirm($page, (string) $this->yachtGoa->id, ['goa'], $reviewer, null, 2);
        $this->assertSame('approved', $this->item('boarding')->approval_status);
    }

    public function test_a_page_decision_cannot_contradict_the_catalog_the_page_or_the_crm(): void
    {
        $this->putBayStar();
        $this->sync();
        $reviewer = $this->createSalesUser('Reviewer');
        $service = app(KnowledgePageMappingService::class);
        $inactive = $this->unmappedProduct('Old Yacht');
        $inactive->update(['status' => 0]);

        foreach ([
            'catalog says Goa' => [self::BAY_STAR_URL, (string) $this->yachtMumbai->id],
            'page not imported' => ['https://www.accretionaviation.com/unknown.php', (string) $this->yachtGoa->id],
            'inactive product' => [self::BAY_STAR_URL, (string) $inactive->id],
            'unknown product' => [self::BAY_STAR_URL, (string) Str::uuid()],
        ] as $case => [$url, $productId]) {
            try {
                $service->confirm($url, $productId, ['goa'], $reviewer, null, 0);
                $this->fail($case);
            } catch (\DomainException $exception) {
                $this->assertSame(0, AiKnowledgeItem::query()->where('knowledge_type', 'page_mapping')->count(), $case);
            }
        }

        // The page itself states another city: that item stays unpublished.
        $page = 'https://www.accretionaviation.com/yacht-guide.php';
        $this->putDocument($this->knowledgeDocument($page, 'Boats board at Gateway.', [
            $this->knowledgeItem('mumbai-fact', 'product', 'Boarding', 'Boats board at Gateway.', ['Boats board at Gateway.'], ['city' => 'Mumbai']),
        ]));
        $this->sync();
        $service->confirm($page, (string) $this->yachtGoa->id, ['goa'], $reviewer, null, 0);
        $this->assertSame(['conflict', 'pending_mapping'], [$this->item('mumbai-fact')->mapping_status, $this->item('mumbai-fact')->approval_status]);
    }

    // ---- Reprocessing -----------------------------------------------------

    public function test_forced_reprocessing_maps_existing_items_and_keeps_newer_verification(): void
    {
        $this->withoutPageRules();
        MetaCatalogProduct::query()->update(['mapping_status' => 'unmapped']);
        $this->putBayStar();
        $this->sync();
        $this->assertSame('pending_mapping', $this->item('boarding')->approval_status);

        $verified = now()->subHours(3)->startOfSecond();
        AiKnowledgeItem::query()->update(['verified_at' => $verified]);
        MetaCatalogProduct::query()->update(['mapping_status' => 'mapped']);

        $this->assertSame(1, $this->sync()['counts']['unchanged_files'], 'An ordinary sync skips imported files.');
        $this->sync(true);

        $item = $this->item('boarding');
        $this->assertSame(['approved', 'mapped', 2], [$item->approval_status, $item->mapping_status, $item->version]);
        $this->assertTrue($item->verified_at->equalTo($verified), 'Remapping never moves freshness backwards or forwards.');
        $this->assertSame('pending_review', $this->item('cancel')->approval_status);
        $this->assertSame('pending_review', $this->item('jacket')->approval_status);

        $revisions = AiKnowledgeRevision::query()->count();
        $this->sync(true);
        $this->assertSame($revisions, AiKnowledgeRevision::query()->count(), 'Idempotent: no new revision.');
    }

    public function test_mapping_survives_a_new_file_version_and_a_temporary_catalog_absence(): void
    {
        $this->putBayStar();
        $this->sync();

        MetaCatalogProduct::query()->update(['is_present' => false]);
        $this->putBayStar(null, self::TEXT."\nNew footer line.", '2026-08-22T10:00:00.000Z');
        $this->sync();

        $item = $this->item('boarding');
        $this->assertSame(['approved', 'mapped', (string) $this->yachtGoa->id, 1], [$item->approval_status, $item->mapping_status, (string) $item->product_id, $item->version]);
        $this->assertSame('2026-08-22', $item->verified_at->utc()->toDateString());
    }

    public function test_reviewer_decisions_survive_remapping(): void
    {
        $this->withoutPageRules();
        MetaCatalogProduct::query()->update(['mapping_status' => 'unmapped']);
        $this->putBayStar();
        $this->sync();
        $reviewer = $this->createSalesUser('Reviewer');
        $review = app(KnowledgeReviewService::class);
        $review->decide($this->item('jacket'), 'approve', $reviewer, 'Company-wide.', 1);
        $review->decide($this->item('boarding'), 'reject', $reviewer, 'Wrong jetty.', 1);

        MetaCatalogProduct::query()->update(['mapping_status' => 'mapped']);
        $this->sync(true);

        $jacket = $this->item('jacket');
        $this->assertSame(['approved', 'global', true], [$jacket->approval_status, $jacket->mapping_status, $jacket->is_active], 'Approved global knowledge is not withdrawn.');
        $this->assertSame((string) $reviewer->id, (string) $jacket->reviewed_by);
        $boarding = $this->item('boarding');
        $this->assertSame(['rejected', false, (string) $reviewer->id], [$boarding->approval_status, $boarding->is_active, (string) $boarding->reviewed_by], 'A rejection is never republished by a mapping.');

        $review->decide($this->item('capacity'), 'retire', $reviewer, 'Outdated.', $this->item('capacity')->version);
        $this->sync(true);
        $this->assertSame(['retired', false], [$this->item('capacity')->approval_status, $this->item('capacity')->is_active], 'A reviewer retirement is kept on reprocessing.');
    }

    // ---- Runtime retrieval ------------------------------------------------

    public function test_runtime_retrieves_product_knowledge_without_a_website_service_type(): void
    {
        $this->mock(WebsiteCatalogAiNotesService::class)->shouldNotReceive('forProduct');
        $this->putBayStar();
        $this->sync();

        $this->unmappedProduct('Hotel');

        foreach ([
            'a one-word product in the message' => ['product_id' => (string) $this->yachtGoa->id, 'city' => 'Goa', 'current_customer_message' => 'Do you pick up from the hotel to board?'],
            'product in state' => ['product_id' => (string) $this->yachtGoa->id, 'city' => 'Goa', 'current_customer_message' => 'Where do we board?'],
            'product named' => ['current_customer_message' => 'Tell me about the yacht in Goa'],
            'family and city' => ['service_family' => 'yacht', 'city' => 'Goa', 'current_customer_message' => 'Where do we board?'],
            'Hindi' => ['current_customer_message' => 'गोवा में यॉट के बारे में बताइए'],
        ] as $case => $state) {
            $this->assertStringContainsString('boards at Panjim jetty', $this->notes($state), $case);
        }
    }

    public function test_other_services_and_cities_do_not_receive_the_product_knowledge(): void
    {
        $this->putBayStar();
        $this->sync();

        foreach ([
            'other city' => ['current_customer_message' => 'I want a yacht in Mumbai'],
            'message overrides the old product' => ['product_id' => (string) $this->yachtGoa->id, 'city' => 'Goa', 'current_customer_message' => 'Do you also have a yacht in Mumbai?'],
            'other service' => ['product_id' => (string) $this->yachtGoa->id, 'city' => 'Goa', 'current_customer_message' => 'What about a hot air balloon ride?'],
            'greeting' => ['current_customer_message' => 'hi'],
            'family without a location' => ['current_customer_message' => 'yacht?'],
        ] as $case => $state) {
            $this->assertStringNotContainsString('Panjim', $this->notes($state), $case);
        }
    }

    /** Every approved catalog folder as a product with one unique Drive fact. */
    private function wholeCatalog(): void
    {
        MetaCatalogProduct::query()->delete();
        Product::query()->delete();

        foreach (config('meta_catalog.url_folder_map') + ['dodham-yatra-in-helicopter' => config('meta_catalog.retailer_overrides.dodham-yatra-in-helicopter')] as $folder => $rule) {
            $url = 'https://www.accretionaviation.com/'.$folder.'/'.$folder.'-details.php';
            $this->catalogItem($folder, $url, $this->unmappedProduct($rule['product']), $rule['cities']);
            $fact = 'Reporting counter code '.strtoupper(substr(md5($folder), 0, 8)).'.';
            $this->putDocument($this->knowledgeDocument($url, $fact, [$this->knowledgeItem($folder, 'product', 'Reporting counter', $fact, [$fact], ['city' => $rule['cities'][0]])]));
        }

        $this->sync();
        $this->assertSame(19, AiKnowledgeItem::query()->published()->where('mapping_status', 'mapped')->count());
    }

    /** @return string[] folders whose fact reached the AI */
    private function foldersFor(array $state): array
    {
        $notes = $this->notes($state);
        $folders = array_merge(array_keys(config('meta_catalog.url_folder_map')), ['dodham-yatra-in-helicopter']);

        return array_values(array_filter($folders, fn ($folder) => str_contains($notes, strtoupper(substr(md5($folder), 0, 8)))));
    }

    public function test_every_mapped_service_and_route_receives_only_its_own_knowledge(): void
    {
        $this->wholeCatalog();
        $boat = ['speed-boat-from-mumbai'];
        $gangtok = ['helicopter-ride-in-gangtok'];
        $ujjain = ['private-helicopter-from-indore-to-ujjain'];
        $shirdi = ['shirdi-darshan-by-plane'];
        $vaishno = ['vaishno-devi-helicopter-booking'];

        foreach ([
            'speed boat to alibaug' => $boat,
            'Mumbai to Alibaug speed boat' => $boat,
            'speed boat Alibaug se Mumbai' => $boat,
            'speedboat to mandwa' => $boat,
            'speed boat for elephanta' => $boat,
            'Bagdogra to Gangtok helicopter' => $gangtok,
            'Gangtok se Bagdogra jana hai' => $gangtok,
            'gangtok helicopter' => $gangtok,
            'बागडोगरा से गंगटोक' => $gangtok,
            'Indore to Ujjain helicopter' => $ujjain,
            'Ujjain to Omkareshwar' => $ujjain,
            'Indore Ujjain Omkareshwar helicopter darshan' => $ujjain,
            'इंदौर से ओंकारेश्वर' => $ujjain,
            'Mumbai to Shirdi by plane' => $shirdi,
            'Mumbai se Shirdi darshan' => $shirdi,
            'shirdi by flight' => $shirdi,
            'plane from Rajkot to Diu' => ['plane-ride-in-mundra'],
            'plane ride in mundra' => ['plane-ride-in-mundra'],
            'vaishno devi helicopter from katra' => $vaishno,
            'Vaishno Devi yatra, coming from Surat' => $vaishno,
            'chardham yatra by helicopter' => ['chardham-yatra-by-helicopter-package'],
            'Surat se chardham yatra' => ['chardham-yatra-by-helicopter-package'],
            'do dham yatra by helicopter' => ['dodham-yatra-in-helicopter'],
            'yacht in goa' => ['motor-yacht-goa'],
            'yacht in mumbai' => ['sail-yacht-mumbai'],
            'yacht in chennai' => ['sail-yacht-chennai'],
            'helicopter tour in mumbai' => ['helicopter-joy-ride-in-mumbai'],
            'plane ride in mumbai' => ['private-plane-ride-in-mumbai'],
            'helicopter tour bengaluru' => ['bangalore-helicopter-joyride'],
            'helicopter joyride in pune' => ['helicopter-joyride-pune'],
            'helicopter ride in mussoorie' => ['helicopter-ride-in-mussoorie'],
            'private plane tour in hyderabad' => ['private-plane-joy-ride-in-hyderabad'],
            'private plane tour surat' => ['sightseeing-plane-ride-surat'],
            'hot air balloon jaipur' => ['hotairballoontour'],
        ] as $message => $expected) {
            $this->assertSame($expected, $this->foldersFor(['current_customer_message' => $message]), $message);
        }
    }

    public function test_unverified_journeys_and_other_services_receive_no_knowledge(): void
    {
        $this->wholeCatalog();
        $id = fn (string $name) => (string) Product::query()->where('product', $name)->value('id');
        $shirdi = $id('Mumbai Shirdi Mumbai');

        foreach ([
            'Mumbai to Goa private plane' => [],
            'Mumbai to Goa' => ['product_id' => $shirdi],
            'Goa to Mumbai flight' => ['product_id' => $shirdi],
            'helicopter from Mumbai to Shirdi' => [],
            'helicopter to Alibaug' => [],
            'yacht to Alibaug' => [],
            'air ambulance from Gangtok to Bagdogra' => [],
            'plane from Indore to Gangtok' => [],
            'helicopter from Pune to Goa' => ['product_id' => $id('Helicopter Joyride in Pune')],
            'how long is it?' => ['product_id' => $shirdi, 'origin' => 'Mumbai', 'destination' => 'Goa'],
        ] as $message => $state) {
            $this->assertSame([], $this->foldersFor($state + ['current_customer_message' => $message]), $message);
        }

        // The destination's own product, never the joyride of the city the customer leaves.
        $this->assertSame(['private-helicopter-from-indore-to-ujjain'], $this->foldersFor(['product_id' => $id('Helicopter Joyride in Pune'), 'current_customer_message' => 'helicopter Pune to Ujjain']));
    }

    public function test_the_ai_is_told_where_a_service_is_on_record_when_no_product_fits(): void
    {
        $this->wholeCatalog();
        $this->unmappedProduct('Helicopter Charters');

        foreach ([
            'Do you have hot air balloon rides in Mumbai?' => '- Hot Air Balloon: Jaipur',
            'helicopter joyride in Delhi' => '- Helicopter Joyride in Pune: Pune',
            'yacht to Alibaug' => '- Yacht in Goa: Goa',
        ] as $message => $expected) {
            $notes = $this->notes(['current_customer_message' => $message]);
            $this->assertStringContainsString($expected, $notes, $message);
            $this->assertStringContainsString('do not say or imply that it is offered there', $notes, $message);
        }

        $followUp = $this->notes(['service_family' => 'hot_air_balloon', 'city' => 'Mumbai', 'current_customer_message' => 'for 2 people']);
        $this->assertStringContainsString('- Hot Air Balloon: Jaipur', $followUp);

        // The product fits, the service has no fixed places, or no service was named.
        foreach (['hot air balloon jaipur', 'helicopter charter from Delhi to Agra', 'hi'] as $message) {
            $this->assertStringNotContainsString('Service locations on record', $this->notes(['current_customer_message' => $message]), $message);
        }

        config(['ai_knowledge.drive.consumption_enabled' => false]);
        $this->assertStringNotContainsString('Service locations on record', $this->notes(['current_customer_message' => 'hot air balloon in Mumbai']));
    }

    public function test_a_recorded_route_keeps_its_knowledge_on_follow_up_questions(): void
    {
        $this->wholeCatalog();
        $shirdi = ['city' => 'Mumbai', 'origin' => 'Mumbai', 'destination' => 'Shirdi'];
        $this->assertSame(['shirdi-darshan-by-plane'], $this->foldersFor($shirdi + ['current_customer_message' => 'Where do we report in Mumbai?']));
        $this->assertSame(['sail-yacht-mumbai'], $this->foldersFor($shirdi + ['current_customer_message' => 'also a yacht in Mumbai?']));
        $this->assertSame([], $this->foldersFor(['origin' => 'Mumbai', 'destination' => 'Goa', 'current_customer_message' => 'Where do we report in Mumbai?']));
        $id = fn (string $name) => (string) Product::query()->where('product', $name)->value('id');

        foreach ([
            [['origin' => 'Mumbai', 'destination' => 'Shirdi'], ['shirdi-darshan-by-plane']],
            [['origin' => 'Bagdogra', 'destination' => 'Gangtok'], ['helicopter-ride-in-gangtok']],
            [['origin' => 'Indore', 'destination' => 'Omkareshwar'], ['private-helicopter-from-indore-to-ujjain']],
            [['service_family' => 'speed_boat', 'destination' => 'Alibaug'], ['speed-boat-from-mumbai']],
            [['city' => 'Gangtok', 'origin' => 'Bagdodra', 'destination' => 'Gangtok'], ['helicopter-ride-in-gangtok']],
            [['origin' => 'Bagdogra', 'destination' => 'Darjeeling'], []],
            [['service_family' => 'yacht', 'destination' => 'Alibaug'], []],
            [['service_family' => 'air_ambulance', 'destination' => 'Gangtok'], []],
            [['service' => 'Private jet', 'destination' => 'Ujjain'], []],
            [['product_id' => $id('Vaishnodevi Yatra'), 'city' => 'Delhi', 'destination' => 'Katra'], ['vaishno-devi-helicopter-booking']],
        ] as [$state, $expected]) {
            $this->assertSame($expected, $this->foldersFor($state + ['current_customer_message' => 'what is the reporting counter?']), json_encode($state));
        }
    }

    public function test_drive_amounts_never_reach_the_model(): void
    {
        $this->putBayStar();
        $this->sync();

        $notes = $this->notes(['product_id' => (string) $this->yachtGoa->id, 'city' => 'Goa', 'current_customer_message' => 'weekday cruise cost?']);

        $this->assertStringContainsString('weekday cruise', $notes);
        $this->assertStringNotContainsString('9,999', $notes);
        $this->assertStringContainsString('9,999', $this->item('cost')->content, 'Stored knowledge is unchanged.');
    }

    public function test_pending_knowledge_is_not_retrieved(): void
    {
        $this->putBayStar();
        $this->sync();

        $notes = $this->notes(['product_id' => (string) $this->yachtGoa->id, 'city' => 'Goa', 'current_customer_message' => 'cancellation refund policy and jacket?']);
        $this->assertStringNotContainsString('48 hours', $notes);
        $this->assertStringNotContainsString('jacket', $notes);
    }

    // ---- Stored items ------------------------------------------------------

    public function test_remap_applies_new_catalog_links_to_stored_items_without_drive(): void
    {
        $this->withoutPageRules();
        MetaCatalogProduct::query()->update(['mapping_status' => 'unmapped']);
        $this->putBayStar(array_merge($this->documentItems(), [
            $this->knowledgeItem('supplied', 'service', 'Bay Star deck', 'The Bay Star deck hosts up to 20 guests.', ['The deck hosts up to 20 guests.'], ['website_service_product_id' => 999]),
            $this->knowledgeItem('about', 'company', 'About', 'Bay Star yacht in Goa', ['Bay Star yacht in Goa']),
        ]));
        $this->sync();
        $review = app(KnowledgeReviewService::class);
        $review->decide($this->item('cost'), 'reject', $this->createSalesUser('Reviewer'), 'Old price.', 1);
        MetaCatalogProduct::query()->update(['mapping_status' => 'mapped']);
        $downloads = $this->drive->downloads;
        $snapshot = fn () => json_encode([DB::table('ai_knowledge_items')->orderBy('id')->get(), DB::table('ai_knowledge_revisions')->orderBy('id')->get()]);
        $before = $snapshot();

        $this->assertSame(0, Artisan::call('ai:sync-drive-knowledge', ['--remap' => true, '--dry-run' => true]));
        $this->assertStringContainsString('"published_product_items_after":2', Artisan::output());
        $this->assertSame($before, $snapshot(), 'A dry run stores nothing.');

        $this->assertSame(0, Artisan::call('ai:sync-drive-knowledge', ['--remap' => true]));
        $this->assertStringContainsString('"needs_drive_document":1', Artisan::output());
        $this->assertSame($downloads, $this->drive->downloads);

        foreach (['boarding' => 'approved', 'capacity' => 'approved', 'cost' => 'rejected', 'cancel' => 'pending_review', 'jacket' => 'pending_review', 'supplied' => 'pending_mapping', 'about' => 'approved'] as $label => $status) {
            $this->assertSame($status, $this->item($label)->approval_status, $label);
        }

        $revisions = AiKnowledgeRevision::query()->count();
        Artisan::call('ai:sync-drive-knowledge', ['--remap' => true]);
        $this->assertSame($revisions, AiKnowledgeRevision::query()->count());
    }

    public function test_the_predeployment_script_reports_without_writing(): void
    {
        $this->withoutPageRules();
        MetaCatalogProduct::query()->update(['mapping_status' => 'unmapped']);
        $this->putBayStar();
        $this->putDocument($this->knowledgeDocument('https://www.accretionaviation.com/motor-yacht-goa/sea-breeze.php', 'Sea Breeze boards at Panjim.', [
            $this->knowledgeItem('breeze', 'product', 'Sea Breeze', 'Sea Breeze boards at Panjim.', ['Sea Breeze boards at Panjim.']),
        ]));
        $this->sync();
        MetaCatalogProduct::query()->update(['mapping_status' => 'mapped']);
        $snapshot = fn () => json_encode([DB::table('ai_knowledge_items')->orderBy('id')->get(), DB::table('ai_knowledge_sources')->orderBy('id')->get()]);
        $before = $snapshot();

        ob_start();
        include base_path('scripts/knowledge-mapping-predeploy-report.php');
        $report = ob_get_clean();

        $this->assertSame($before, $snapshot());
        $this->assertStringContainsString('| exact_catalog_match | 1 | 3 |', $report);
        $this->assertStringContainsString('| needs_owner_decision | 1 | 1 |', $report);
        $this->assertStringContainsString('Yacht in Goa [approved folder: goa]', $report);
    }

    // ---- Report -----------------------------------------------------------

    public function test_pending_pages_are_grouped_with_suggestions_and_nothing_is_written(): void
    {
        $this->withoutPageRules();
        $page = 'https://www.accretionaviation.com/motor-yacht-goa/sea-breeze.php';
        $this->putBayStar([
            $this->boarding(),
            $this->knowledgeItem('capacity', 'service', 'Capacity', 'The deck hosts up to 20 guests.', ['The deck hosts up to 20 guests.']),
        ], self::TEXT, '2026-08-20T10:00:00.000Z', $page);
        $this->sync();
        MetaCatalogProduct::query()->where('retailer_id', 'sea-hawk')->update(['mapping_status' => 'unmapped']);
        $hawk = 'https://www.accretionaviation.com/sail-yacht-mumbai/sea-hawk.php';
        $this->putDocument($this->knowledgeDocument($hawk, 'Sea Hawk boards at Gateway jetty.', [
            $this->knowledgeItem('hawk', 'product', 'Sea Hawk', 'Sea Hawk boards at Gateway jetty.', ['Sea Hawk boards at Gateway jetty.']),
        ]));
        $this->sync();
        MetaCatalogProduct::query()->where('retailer_id', 'sea-hawk')->update(['mapping_status' => 'mapped']);

        $dir = storage_path('framework/testing/pages-'.Str::random(6));
        $snapshot = fn () => json_encode([DB::table('ai_knowledge_items')->orderBy('id')->get(), DB::table('meta_catalog_products')->orderBy('id')->get(), DB::table('products')->orderBy('id')->get()]);
        $before = $snapshot();

        try {
            $this->assertSame(0, Artisan::call('ai:product-mapping-report', ['--out' => $dir]));
            $pages = collect(json_decode(file_get_contents($dir.'/knowledge-pages.json'), true))->keyBy('url');
            $markdown = file_get_contents($dir.'/knowledge-pages.md');
            $this->assertFileExists($dir.'/knowledge-pages.csv');
        } finally {
            File::deleteDirectory($dir);
        }

        $this->assertSame($before, $snapshot());
        $seaBreeze = $pages['https://accretionaviation.com/motor-yacht-goa/sea-breeze.php'];
        $this->assertSame([2, 'needs_owner_decision'], [$seaBreeze['pending_items'], $seaBreeze['status']]);
        $this->assertSame(['Yacht in Goa', 'approved_url_folder'], [$seaBreeze['suggestions'][0]['product'], $seaBreeze['suggestions'][0]['basis']]);
        $this->assertSame('ready_on_reprocess', $pages['https://accretionaviation.com/sail-yacht-mumbai/sea-hawk.php']['status']);
        $this->assertStringContainsString('Suggestions only', $markdown);
        $this->assertSame(0, AiKnowledgeItem::query()->published()->count());
        $this->assertSame(2, AiKnowledgeSource::query()->count());
    }

    // ---- Approved page rules (no exact catalog URL, no manual mapping) -----

    private const SITE = 'https://www.accretionaviation.com/';

    /** Every CRM product a rule can name, and no Meta Catalog item at all. */
    private function wholeCrm(): void
    {
        MetaCatalogProduct::query()->delete();
        Product::query()->delete();

        foreach (array_unique(array_merge(
            array_column(config('meta_catalog.url_folder_map'), 'product'),
            array_column(config('ai_knowledge.page_rules.services'), 'product'),
            ['Do Dham Yatra by Helicopter', 'Private Plane Joyride Ahmedabad', 'Helicopter Ride in Ahmedabad', 'Plane Ride in Aligarh', 'Daman Plane Ride', 'Flower Shower', 'Cab service', 'Hotel', 'Incoming Lead', 'No Requirement']
        )) as $name) {
            $this->unmappedProduct($name);
        }
    }

    private function id(string $name): string
    {
        return (string) Product::query()->where('product', $name)->value('id');
    }

    /** One page with one fact; the fact text is unique per page. */
    private function putPage(string $path, ?string $city = null, array $metadata = [], ?string $fact = null): string
    {
        $fact = $fact ?? 'Reporting desk '.strtoupper(substr(md5($path), 0, 8)).'.';
        $this->putDocument($this->knowledgeDocument(self::SITE.$path, $fact, [
            $this->knowledgeItem($path, 'service', 'Reporting desk', $fact, [$fact], ['city' => $city, 'metadata' => $metadata]),
        ]));

        return $fact;
    }

    private function mapped(string $path): array
    {
        $item = $this->item($path);

        return [$item->approval_status, $item->product_id === null ? null : Product::query()->whereKey($item->product_id)->value('product')];
    }

    public function test_city_pages_of_every_service_map_by_their_address_alone(): void
    {
        $this->wholeCrm();

        $expected = [
            'air-ambulance/air-ambulance-in-coimbatore.php' => 'Air Ambulance',
            'air-ambulance/air-ambulance-in-dehradun.php' => 'Air Ambulance',
            'air-ambulance/air-ambulance-in-gondia.php' => 'Air Ambulance',
            'air-ambulance/air-ambulance-in-mumbai.php' => 'Air Ambulance',
            'air-ambulance/air-ambulance-in-a-new-city.php' => 'Air Ambulance',
            'air-ambulance.php' => 'Air Ambulance',
            'medical-air-transport/air-ambulance-commercial-plane-in-delhi.php' => 'Commercial Plane Ambulance',
            'train-ambulance-services-india/train-ambulance-services-delhi.php' => 'Train Ambulance',
            'private-jets-in-india/privatejet-charter-in-delhi.php' => 'Private Plane Charters',
            'private-jet-charter-india/private-jet-from-mumbai-to-delhi.php' => 'Private Plane Charters',
            'private-plane-india/air-charter-service-bangalore.php' => 'Private Plane Charters',
            'private-helicopter-service-india/private-chopper-in-mumbai.php' => 'Helicopter Charters',
            'private-helicopter-charter-india/helicopter-for-rent-in-chennai.php' => 'Helicopter Charters',
            // A folder nobody configured yet.
            'new-section/air-ambulance-in-kathua.php' => 'Air Ambulance',
            'new-section/helicopter-on-rent-in-nagpur.php' => 'Helicopter Charters',
            'motor-yacht-goa/a-new-yacht-in-goa.php' => 'Yacht in Goa',
            'sail-yacht-mumbai/grand-soliel-private-yacht-in-mumnai.php' => 'Yacht in Mumbai',
            'yacht-in-chennai.php' => 'Yacht in Chennai',
            'speed-boat-from-mumbai/speed-boat-from-mumbai-to-alibaug.php' => 'Speed Boat Mumbai',
            'private-plane-ride-in-mumbai/plane-ride-in-mumbai.php' => 'Plane Ride in Mumbai',
            'sightseeing-plane-ahmedabad/private-plane-ride-in-ahmedabad.php' => 'Private Plane Joyride Ahmedabad',
            'plane-ride-in-aligarh.php' => 'Plane Ride in Aligarh',
            'helicopter-joyride-pune/helicopter-ride-in-pune.php' => 'Helicopter Joyride in Pune',
            'hotairballoontour/hot-air-balloon-rides-in-jaipur.php' => 'Hot Air Balloon',
            'chardham-yatra-by-helicopter-package/char-dham-yatra-by-helicopter.php' => 'Chardham Yatra by Helicopter',
            'chardham-yatra-by-helicopter-package/dodham-yatra-in-helicopter.php' => 'Do Dham Yatra by Helicopter',
            'chardham-yatra-by-helicopter-package/do-dham-yatra.php' => 'Do Dham Yatra by Helicopter',
            'vaishno-devi-helicopter-booking/vaishnodevi-yatra-by-helicopter.php' => 'Vaishnodevi Yatra',
            'shirdi-darshan-by-plane/mumbai-to-shirdi-by-private-plane.php' => 'Mumbai Shirdi Mumbai',
            'helicopter-ride-in-gangtok/bagdogra-to-gangtok-helicopter.php' => 'Gangtok to Bagdogra / Bagdogra to Gangtok helicopter',
            'bagdogra-to-gangtok-helicopter.php' => 'Gangtok to Bagdogra / Bagdogra to Gangtok helicopter',
            'private-helicopter-from-indore-to-ujjain/helicopter-ride-ujjain-to-indore.php' => 'Ujjain/Indore/Omkareshwar',
        ];

        foreach (array_keys($expected) as $path) {
            $this->putPage($path);
        }

        $this->sync();

        foreach ($expected as $path => $product) {
            $this->assertSame(['approved', $product], $this->mapped($path), $path);
        }

        $this->assertContains('approved_page_rule', $this->item('air-ambulance.php')->metadata['mapping_notes']);
        $this->assertSame(0, AiKnowledgeItem::query()->whereNotNull('website_service_type_id')->count(), 'Website IDs are never invented.');
    }

    public function test_conflicting_ambiguous_and_general_pages_stay_unpublished(): void
    {
        $this->wholeCrm();
        $this->unmappedProduct('Yacht in Chennai');

        $expected = [
            'motor-yacht-goa/speed-boat-in-goa.php' => 'conflict',
            'motor-yacht-goa/yacht-in-dubai.php' => 'conflict',
            'shirdi-darshan-by-plane/mumbai-to-shirdi-helicopter.php' => 'conflict',
            'air-ambulance/train-ambulance-in-delhi.php' => 'mapped',
            'sail-yacht-chennai/j80-yacht-in-chennai.php' => 'ambiguous',
            'plane-ride-rajkot-to-jaipur.php' => 'unmapped',
            'helicopter-ride-in-indore.php' => 'unmapped',
            'contact.php' => 'unmapped',
            'jet-enquiry-submit.php' => 'unmapped',
            'private-charter-plane-backup-5march.php' => 'unmapped',
            'blog/air-ambulance-in-delhi.php' => 'unmapped',
        ];

        foreach (array_keys($expected) as $path) {
            $this->putPage($path);
        }

        $this->putPage('air-ambulance/air-ambulance-in-pune.php', 'Pune', ['service_name' => 'Ground ambulance']);
        $this->putPage('private-jet-mumbai/private-jet-in-indore.php', 'Indore', ['service_name' => 'Plane joyride']);
        $this->putPage('private-helicopter-charter-india/helicopter-charter-in-pune.php', 'Pune', ['service_name' => 'Helicopter joyride']);
        $this->sync();

        foreach ($expected as $path => $status) {
            $item = $this->item($path);
            $this->assertSame([$status, $status === 'mapped'], [$item->mapping_status, $item->is_active], $path);
        }

        // The page names its own service, whatever folder it was put in.
        $this->assertSame('Train Ambulance', $this->mapped('air-ambulance/train-ambulance-in-delhi.php')[1]);

        foreach (['air-ambulance/air-ambulance-in-pune.php', 'private-jet-mumbai/private-jet-in-indore.php', 'private-helicopter-charter-india/helicopter-charter-in-pune.php'] as $path) {
            $this->assertSame(['conflict', false], [$this->item($path)->mapping_status, $this->item($path)->is_active], $path);
        }
    }

    public function test_nationwide_services_are_selected_in_any_city_with_only_that_citys_facts(): void
    {
        $this->wholeCrm();
        $facts = [];

        foreach (['air-ambulance.php', 'air-ambulance/air-ambulance-in-coimbatore.php', 'air-ambulance/air-ambulance-in-gondia.php', 'air-ambulance/air-ambulance-in-gaya.php', 'air-ambulance/air-ambulance-in-allahabad.php',
            'medical-air-transport/air-ambulance-commercial-plane-in-delhi.php', 'private-jet-charter-india/private-jet-from-mumbai-to-delhi.php', 'private-jet-mumbai/private-jet-in-delhi.php',
            'private-helicopter-charter-india/helicopter-charter-in-pune.php', 'helicopter-joyride-pune/helicopter-ride-in-pune.php', 'private-plane-ride-in-mumbai/plane-ride-in-mumbai.php', 'shirdi-darshan-by-plane/mumbai-to-shirdi-by-private-plane.php'] as $path) {
            $facts[basename($path, '.php')] = $this->putPage($path, $path === 'air-ambulance.php' ? 'India' : null);
        }

        $this->sync();
        $hub = 'air-ambulance';

        foreach ([
            ['Air ambulance in Coimbatore', [], [$hub, 'air-ambulance-in-coimbatore']],
            ['Need air ambulance from Gondia to Coimbatore', [], [$hub, 'air-ambulance-in-coimbatore', 'air-ambulance-in-gondia']],
            ['air ambulance in Kathua', [], [$hub]],
            ['air ambulance chahiye, accident ho gaya', [], [$hub]],
            ['air ambulance from Gaya to Delhi', [], [$hub, 'air-ambulance-in-gaya']],
            ['air ambulance in Prayagraj', [], [$hub, 'air-ambulance-in-allahabad']],
            ['air ambulance', [], [$hub]],
            ['where do we report?', ['service_family' => 'air_ambulance', 'city' => 'Gondia'], [$hub, 'air-ambulance-in-gondia']],
            ['commercial plane ambulance in Delhi', [], ['air-ambulance-commercial-plane-in-delhi']],
            ['private jet from Mumbai to Delhi', [], ['private-jet-from-mumbai-to-delhi', 'private-jet-in-delhi']],
            ['Where do we report in Mumbai?', ['service_family' => 'private_aircraft_charter', 'city' => 'Mumbai', 'origin' => 'Mumbai', 'destination' => 'Delhi'], ['private-jet-from-mumbai-to-delhi', 'private-jet-in-delhi']],
            ['Where do we report in Mumbai?', ['service_family' => 'private_aircraft_charter', 'city' => 'Delhi', 'origin' => 'Mumbai', 'destination' => 'Delhi'], ['private-jet-from-mumbai-to-delhi', 'private-jet-in-delhi']],
            ['where do we report?', ['city' => 'Pune', 'earlier_service_message' => 'helicopter joyride in Pune'], ['helicopter-ride-in-pune']],
            ['yacht in Goa', ['city' => 'Pune', 'earlier_service_message' => 'helicopter joyride in Pune'], []],
            ['private jet from Mumbai to Goa', [], []],
            ['private plane from Pune to Delhi', [], ['private-jet-in-delhi']],
            ['helicopter charter in Pune', [], ['helicopter-charter-in-pune']],
            ['helicopter on rent in Nagpur', [], []],
            // Joyrides and routes are not charters.
            ['helicopter joyride in Pune', [], ['helicopter-ride-in-pune']],
            ['plane ride in Mumbai', [], ['plane-ride-in-mumbai']],
            ['Mumbai to Shirdi by plane', [], ['mumbai-to-shirdi-by-private-plane']],
            ['yacht in Goa', ['service_family' => 'air_ambulance', 'city' => 'Gondia'], []],
        ] as [$message, $state, $expected]) {
            $notes = $this->notes($state + ['current_customer_message' => $message]);
            $found = array_keys(array_filter($facts, fn ($fact) => str_contains($notes, $fact)));
            sort($found);
            sort($expected);
            $this->assertSame($expected, $found, $message);
        }

        foreach (['air ambulance in Kathua', 'private jet from Mumbai to Goa', 'helicopter on rent in Nagpur'] as $message) {
            $this->assertStringContainsString('operates across India (Pan India)', $this->notes(['current_customer_message' => $message]), $message);
            $this->assertStringContainsString('No meeting or reporting point is on record for this city', $this->notes(['current_customer_message' => $message]), $message);
        }

        foreach (['air ambulance in Coimbatore', 'private jet from Mumbai to Delhi', 'helicopter charter in Pune'] as $message) {
            $this->assertStringNotContainsString('No meeting or reporting point is on record', $this->notes(['current_customer_message' => $message]), $message);
        }

        foreach (['commercial plane ambulance in Delhi', 'train ambulance in Delhi', 'yacht in Goa', 'helicopter joyride in Pune'] as $message) {
            $this->assertStringNotContainsString('Pan India', $this->notes(['current_customer_message' => $message]), $message);
        }
    }

    public function test_the_latest_earlier_customer_message_naming_a_service_is_used_for_follow_ups(): void
    {
        $message = fn (string $id, string $direction, string $body) => (new \App\Models\WhatsAppMessage())->forceFill(['id' => $id, 'direction' => $direction, 'body' => $body]);
        $current = $message('5', 'incoming', 'Where do we report for the yacht?');
        $context = collect([
            $message('1', 'incoming', 'yacht in Goa'),
            $message('2', 'incoming', 'Private plane joyride in Ahmedabad'),
            $message('3', 'outgoing', 'We also have a hot air balloon.'),
            $message('4', 'incoming', 'for 2 people'),
            $current,
        ]);
        $method = new \ReflectionMethod(WhatsAppAiRuntimeDataService::class, 'earlierServiceMessage');
        $method->setAccessible(true);
        $runtime = app(WhatsAppAiRuntimeDataService::class);

        $this->assertSame('Private plane joyride in Ahmedabad', $method->invoke($runtime, $context, collect([$current])));
        $this->assertNull($method->invoke($runtime, null, collect([$current])));
    }

    public function test_a_city_confirmed_by_hand_does_not_limit_a_nationwide_service(): void
    {
        $this->wholeCrm();
        $page = self::SITE.'air-ambulance/air-ambulance-in-coimbatore.php';
        $fact = $this->putPage('air-ambulance/air-ambulance-in-coimbatore.php');
        $this->sync();
        $reviewer = $this->createSalesUser('Reviewer');
        app(KnowledgePageMappingService::class)->confirm($page, $this->id('Air Ambulance'), ['Coimbatore', 'India'], $reviewer, null, 0);

        $this->assertSame(['approved', 'Air Ambulance'], $this->mapped('air-ambulance/air-ambulance-in-coimbatore.php'));
        $this->assertContains('reviewed_page_mapping', $this->item('air-ambulance/air-ambulance-in-coimbatore.php')->metadata['mapping_notes']);
        $this->assertStringContainsString($fact, $this->notes(['current_customer_message' => 'air ambulance in Coimbatore']));

        $elsewhere = $this->notes(['current_customer_message' => 'air ambulance in Dehradun']);
        $this->assertStringNotContainsString($fact, $elsewhere);
        $this->assertStringNotContainsString('do not say or imply', $elsewhere);
        $this->assertStringContainsString('Pan India', $elsewhere);
    }

    public function test_a_reviewed_decision_wins_over_a_page_rule_and_a_withdrawn_one_blocks_it(): void
    {
        $this->wholeCrm();
        $path = 'motor-yacht-goa/speed-boat-in-goa.php';
        $this->putPage($path);
        $this->putPage('air-ambulance/air-ambulance-in-agra.php');
        $this->sync();
        $service = app(KnowledgePageMappingService::class);
        $reviewer = $this->createSalesUser('Reviewer');
        $service->confirm(self::SITE.$path, $this->id('Yacht in Goa'), ['Goa'], $reviewer, null, 0);
        $this->assertSame(['approved', 'Yacht in Goa'], $this->mapped($path));

        $ambulance = self::SITE.'air-ambulance/air-ambulance-in-agra.php';
        $service->confirm($ambulance, $this->id('Commercial Plane Ambulance'), ['Agra'], $reviewer, null, 0);
        $this->assertSame('Commercial Plane Ambulance', $this->mapped('air-ambulance/air-ambulance-in-agra.php')[1]);

        foreach ([[self::SITE.$path, $path], [$ambulance, 'air-ambulance/air-ambulance-in-agra.php']] as [$url, $label]) {
            $service->withdraw($url, $reviewer, 'Wrong page.', 1);
            $this->sync(true);
            $this->assertSame(['pending_mapping', null], $this->mapped($label), $label);
        }
    }

    public function test_remap_applies_page_rules_once_and_keeps_every_human_decision(): void
    {
        $this->wholeCrm();
        $this->withoutPageRules();
        $host = 'accretionaviation.com';
        $text = 'Two attendants can travel. Bed to bed transfer. Full refund within 48 hours. Carry the reports.';
        $this->putDocument($this->knowledgeDocument(self::SITE.'air-ambulance/air-ambulance-in-surat.php', $text, [
            $this->knowledgeItem('attendants', 'service', 'Attendants', 'Two attendants can travel.', ['Two attendants can travel.'], ['city' => 'Delhi']),
            $this->knowledgeItem('rejected', 'service', 'Transfer', 'Bed to bed transfer.', ['Bed to bed transfer.']),
            $this->knowledgeItem('refund', 'faq_policy', 'Refund', 'Full refund within 48 hours.', ['Full refund within 48 hours.'], ['metadata' => ['requires_policy_review' => true]]),
            $this->knowledgeItem('reports', 'sales_guidance', 'Reports', 'Carry the reports.', ['Carry the reports.']),
        ]));
        $this->sync();
        $this->assertSame(0, AiKnowledgeItem::query()->published()->count());
        $reviewer = $this->createSalesUser('Reviewer');
        app(KnowledgeReviewService::class)->decide($this->item('rejected'), 'reject', $reviewer, 'No.', 1);
        app(KnowledgeReviewService::class)->decide($this->item('reports'), 'approve', $reviewer, null, 1);
        $verified = (string) $this->item('attendants')->verified_at;

        config()->set('ai_knowledge.page_rules.host', $host);
        $snapshot = fn () => json_encode([DB::table('ai_knowledge_items')->orderBy('id')->get(), DB::table('ai_knowledge_revisions')->orderBy('id')->get()]);
        $before = $snapshot();
        Artisan::call('ai:sync-drive-knowledge', ['--remap' => true, '--dry-run' => true]);
        $this->assertStringContainsString('"published_by_product":{"Air Ambulance":1}', Artisan::output());
        $this->assertSame($before, $snapshot(), 'A dry run stores nothing.');

        Artisan::call('ai:sync-drive-knowledge', ['--remap' => true]);
        $item = $this->item('attendants');
        $this->assertSame(['approved', 'Surat', $verified], [$item->approval_status, $item->city, (string) $item->verified_at], 'The page address decides the city, and freshness does not move.');
        $this->assertSame('rejected', $this->item('rejected')->approval_status);
        $this->assertSame(['pending_review', false], [$this->item('refund')->approval_status, $this->item('refund')->is_active]);
        $this->assertSame(['approved', 'global', (string) $reviewer->id], [$this->item('reports')->approval_status, $this->item('reports')->mapping_status, (string) $this->item('reports')->reviewed_by]);

        // Repeating a remap or a forced import adds nothing.
        $revisions = fn () => AiKnowledgeRevision::query()->count();
        $count = $revisions();
        Artisan::call('ai:sync-drive-knowledge', ['--remap' => true]);
        $this->assertSame($count, $revisions());
        $this->sync(true);
        $count = $revisions();
        $this->sync(true);
        Artisan::call('ai:sync-drive-knowledge', ['--remap' => true]);
        $this->assertSame($count, $revisions());
        $this->assertSame('rejected', $this->item('rejected')->approval_status);
        $this->assertSame([true, 'Surat'], [$this->item('attendants')->is_active, $this->item('attendants')->city]);

        app(KnowledgeReviewService::class)->decide($this->item('attendants'), 'retire', $reviewer, 'Outdated.', $this->item('attendants')->version);
        Artisan::call('ai:sync-drive-knowledge', ['--remap' => true]);
        $this->sync(true);
        $this->assertSame(['retired', false], [$this->item('attendants')->approval_status, $this->item('attendants')->is_active]);
    }
}
