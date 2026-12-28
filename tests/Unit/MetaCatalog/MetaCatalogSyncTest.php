<?php

namespace Tests\Unit\MetaCatalog;

use App\Models\MetaCatalogProduct;
use App\Services\MetaCatalog\CatalogEligibilityService;
use App\Services\MetaCatalog\CatalogPrice;
use App\Services\MetaCatalog\MetaCatalogException;
use App\Services\MetaCatalog\MetaCatalogSyncService;
use App\Services\MetaCatalog\MetaGraphCatalogClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\Knowledge\KnowledgeSqliteTestCase;

/**
 * Read-only Meta Catalog reference: GET-only Graph client, cursor
 * pagination, idempotent upserts, complete-run deactivation, deterministic
 * mapping, price conflicts and send eligibility. Graph is faked; no network.
 */
class MetaCatalogSyncTest extends KnowledgeSqliteTestCase
{
    private const CATALOG = '1843230583459016';

    private const TOKEN = 'EAAtest-secret-token-value';

    /** @var array<int, array> */
    private array $pages = [];

    private ?int $productCount = null;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('meta_catalog.access_token', self::TOKEN);
        config()->set('meta_catalog.catalog_id', self::CATALOG);
        config()->set('meta_catalog.graph_base_url', 'https://graph.facebook.com');
        config()->set('meta_catalog.graph_api_version', 'v27.0');
        config()->set('meta_catalog.retries', 1);
        config()->set('meta_catalog.price_max_age_hours', 24);

        Http::fake(function (Request $request) {
            if (str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/'.self::CATALOG)) {
                return Http::response(['id' => self::CATALOG, 'name' => 'Accretion catalog', 'product_count' => $this->productCount ?? $this->totalProducts()]);
            }

            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $index = isset($query['after']) ? (int) substr($query['after'], 4) : 0;
            $page = $this->pages[$index];

            if (isset($page['http_status'])) {
                return Http::response($page['body'], $page['http_status']);
            }

            $hasNext = isset($this->pages[$index + 1]);

            return Http::response(['data' => $page, 'paging' => array_filter([
                'cursors' => ['before' => 'cur-'.$index, 'after' => 'cur-'.($index + 1)],
                'next' => $hasNext ? 'https://graph.facebook.com/v27.0/'.self::CATALOG.'/products?access_token='.self::TOKEN.'&after=cur-'.($index + 1) : null,
            ])]);
        });
    }

    private function totalProducts(): int
    {
        return array_sum(array_map(fn ($page) => isset($page['http_status']) ? 0 : count($page), $this->pages));
    }

    private function catalogItem(string $retailerId, array $overrides = []): array
    {
        return array_merge([
            'id' => (string) (10 ** 15 + crc32($retailerId)),
            'retailer_id' => $retailerId,
            'name' => 'Item '.$retailerId,
            'description' => 'Catalog item',
            'price' => '₹12,000.00',
            'currency' => 'INR',
            'availability' => 'in stock',
            'url' => 'https://www.accretionaviation.com/'.$retailerId,
            'image_url' => 'https://www.accretionaviation.com/img/'.$retailerId.'.jpg',
            'visibility' => 'published',
            'review_status' => 'approved',
        ], $overrides);
    }

    private function sync(): array
    {
        return $this->app->make(MetaCatalogSyncService::class)->run();
    }

    private function item(string $retailerId): MetaCatalogProduct
    {
        return MetaCatalogProduct::query()->where('retailer_id', $retailerId)->sole();
    }

    public function test_prices_are_parsed_to_integer_minor_units_without_guessing(): void
    {
        $this->assertSame(['minor' => 1200000, 'currency' => 'INR'], CatalogPrice::parse('₹12,000.00', 'INR'));
        $this->assertSame(['minor' => 1200000, 'currency' => 'INR'], CatalogPrice::parse('INR12,000.00', 'INR'));
        $this->assertSame(['minor' => 15000000, 'currency' => 'INR'], CatalogPrice::parse('INR 1,50,000'));
        $this->assertSame(['minor' => 499950, 'currency' => 'INR'], CatalogPrice::parse('Rs. 4,999.5'));
        $this->assertNull(CatalogPrice::parse('$10 and ₹5'));
        $this->assertNull(CatalogPrice::parse('From 2,000 to 3,000', 'INR'));
        $this->assertNull(CatalogPrice::parse('$120', 'INR'), 'Text currency contradicting the currency field is unusable.');
        $this->assertNull(CatalogPrice::parse('Call for price'));
        $this->assertNull(CatalogPrice::parse('12.345'));
    }

    public function test_complete_paginated_sync_is_get_only_and_never_exposes_the_token(): void
    {
        Log::spy();
        $this->pages = [
            [$this->catalogItem('bay-star-goa-yacht'), $this->catalogItem('yacht-in-mumbai-deluxe')],
            [$this->catalogItem('unknown-item', ['price' => 'Call us'])],
        ];

        $result = $this->sync();

        $this->assertSame('complete', $result['status']);
        $this->assertSame(['expected' => 3, 'fetched' => 3, 'unique' => 3, 'pages' => 2, 'created' => 3], array_intersect_key($result['counts'], array_flip(['expected', 'fetched', 'unique', 'pages', 'created'])));
        Http::assertSentCount(3);
        Http::assertSent(function (Request $request) {
            $this->assertSame('GET', $request->method());
            $this->assertStringNotContainsString(self::TOKEN, $request->url(), 'The token is never in a URL.');
            $this->assertSame(['Bearer '.self::TOKEN], $request->header('Authorization'));

            return true;
        });
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'after=cur-1') && str_contains($request->url(), 'retailer_id'));

        $item = $this->item('bay-star-goa-yacht');
        $this->assertSame([1200000, 'INR', true], [$item->price_minor, $item->currency, $item->is_present]);
        $this->assertNull($this->item('unknown-item')->price_minor);
        $this->assertSame('Call us', $this->item('unknown-item')->price_raw);

        $run = DB::table('meta_catalog_sync_runs')->sole();
        $this->assertSame('complete', $run->status);
        $this->assertStringNotContainsString(self::TOKEN, json_encode($run));
        Log::shouldNotHaveReceived('info', [\Mockery::on(fn ($message) => str_contains((string) $message, self::TOKEN))]);
    }

    public function test_mapping_is_deterministic_and_reports_unmatched_ambiguous_and_conflicting_items(): void
    {
        $this->pages = [[
            $this->catalogItem('bay-star-goa-yacht'),
            $this->catalogItem('bay-star-goa-yacht-copy', ['url' => 'https://accretionaviation.com/bay-star-goa-yacht']),
            $this->catalogItem('yacht-in-goa', ['url' => 'https://accretionaviation.com/yacht-in-goa']),
            $this->catalogItem('bay-star-goa-yacht-2', ['url' => 'https://accretionaviation.com/somewhere-else']),
        ]];
        // A product entry whose slug equals another item's retailer_id but whose URL differs.
        $entries = $this->catalogEntries();
        $entries[] = ['level' => 'product', 'url' => 'https://accretionaviation.com/bay-star-2', 'slug' => 'bay-star-goa-yacht-2',
            'product_ids' => [(string) $this->goaYacht->id], 'website_service_type_id' => 41, 'website_location_id' => 7,
            'website_service_product_id' => 502, 'city' => 'Goa', 'name' => 'Bay Star 2', 'price' => '₹12,000'];
        $entries[] = ['level' => 'product', 'url' => 'https://accretionaviation.com/somewhere-else', 'slug' => 'somewhere-else',
            'product_ids' => [(string) $this->goaYacht->id], 'website_service_type_id' => 41, 'website_location_id' => 7,
            'website_service_product_id' => 503, 'city' => 'Goa', 'name' => 'Other', 'price' => '₹9,000'];
        $this->index->useEntries($entries);

        $result = $this->sync();

        $mapped = $this->item('bay-star-goa-yacht');
        $this->assertSame(['mapped', 501, (string) $this->goaYacht->id], [$mapped->mapping_status, $mapped->website_service_product_id, (string) $mapped->product_id]);
        $this->assertContains('retailer_id_and_url_agree', $mapped->mapping_notes);
        $this->assertContains('city:goa', $mapped->mapping_notes);
        $this->assertFalse($mapped->price_conflict);

        $this->assertSame('mapped', $this->item('bay-star-goa-yacht-copy')->mapping_status, 'Exact canonical URL match.');
        $this->assertSame('unmapped', $this->item('yacht-in-goa')->mapping_status, 'A location page is not a catalog product.');
        $this->assertSame('conflict', $this->item('bay-star-goa-yacht-2')->mapping_status, 'Retailer ID and URL point to different products.');
        $this->assertNull($this->item('bay-star-goa-yacht-2')->product_id);
        $this->assertEquals(['mapped' => 2, 'unmapped' => 1, 'conflict' => 1], $result['mapping']['counts']);

        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('meta:catalog-mapping-report'));
        $report = \Illuminate\Support\Facades\Artisan::output();
        $this->assertStringContainsString('bay-star-goa-yacht-2', $report, 'Conflicts appear in the report.');
        $this->assertStringContainsString('yacht-in-goa', $report, 'Unmapped items appear in the report.');
        $this->assertStringNotContainsString(self::TOKEN, $report);
    }

    public function test_url_folder_map_links_items_only_without_a_website_entry_and_only_to_one_exact_crm_product(): void
    {
        $yachtGoa = $this->product('Yacht in Goa', 99);
        $doDham = $this->product('Do Dham Yatra by Helicopter', 98);
        $chardham = $this->product('Chardham Yatra by Helicopter', 97);
        $this->product('Yacht in Mumbai', 96);
        $this->product('Yacht in Mumbai', 95);
        $this->index->useEntries([]);
        $this->pages = [[
            $this->catalogItem('amzonite-yacht-in-goa', ['url' => 'https://www.accretionaviation.com/motor-yacht-goa/amzonite-yacht-in-goa.php']),
            $this->catalogItem('dodham-yatra-in-helicopter', ['url' => 'https://www.accretionaviation.com/chardham-yatra-by-helicopter-package/dodham-yatra-in-helicopter.php']),
            $this->catalogItem('char-dham-yatra-by-helicopter', ['url' => 'https://www.accretionaviation.com/chardham-yatra-by-helicopter-package/char-dham-yatra-by-helicopter.php']),
            $this->catalogItem('azimut-38-yacht-in-mumbai', ['url' => 'https://www.accretionaviation.com/sail-yacht-mumbai/azimut-38-yacht-in-mumbai.php']),
            $this->catalogItem('renamed-goa-yacht', ['url' => 'https://www.accretionaviation.com/motor-yacht-goa/some-other-file.php']),
            $this->catalogItem('fake-host-goa-yacht', ['url' => 'https://accretionaviation.com.evil.example/motor-yacht-goa/fake-host-goa-yacht.php']),
            $this->catalogItem('private-jet-charter-india', ['url' => 'https://www.accretionaviation.com/private-jet-charter-india.php']),
            $this->catalogItem('unknown-folder-item', ['url' => 'https://www.accretionaviation.com/new-service/unknown-folder-item.php']),
        ]];

        $this->sync();

        $goa = $this->item('amzonite-yacht-in-goa');
        $this->assertSame(['mapped', (string) $yachtGoa->id], [$goa->mapping_status, (string) $goa->product_id]);
        $this->assertContains('url_folder_map:motor-yacht-goa', $goa->mapping_notes);
        $this->assertContains('city:goa', $goa->mapping_notes);
        $this->assertFalse($goa->price_conflict);
        $this->assertSame((string) $doDham->id, (string) $this->item('dodham-yatra-in-helicopter')->product_id, 'Retailer override wins inside a shared folder.');
        $this->assertContains('city:do dham', $this->item('dodham-yatra-in-helicopter')->mapping_notes);
        $this->assertSame((string) $chardham->id, (string) $this->item('char-dham-yatra-by-helicopter')->product_id);
        $this->assertSame('ambiguous', $this->item('azimut-38-yacht-in-mumbai')->mapping_status, 'Two CRM products with that name: never guessed.');
        $this->assertNull($this->item('azimut-38-yacht-in-mumbai')->product_id);
        foreach (['renamed-goa-yacht', 'fake-host-goa-yacht', 'private-jet-charter-india', 'unknown-folder-item'] as $retailerId) {
            $this->assertSame('unmapped', $this->item($retailerId)->mapping_status, $retailerId);
            $this->assertNull($this->item($retailerId)->product_id, $retailerId);
        }
    }

    public function test_a_website_entry_always_takes_precedence_over_the_url_folder_map(): void
    {
        $this->product('Yacht in Goa', 99);
        $entries = $this->catalogEntries();
        $entries[] = ['level' => 'product', 'url' => 'https://www.accretionaviation.com/motor-yacht-goa/amzonite-yacht-in-goa.php', 'slug' => 'amzonite-yacht-in-goa',
            'product_ids' => [(string) $this->goaYacht->id], 'website_service_type_id' => 41, 'website_location_id' => 7,
            'website_service_product_id' => 777, 'city' => 'Goa', 'name' => 'Amzonite', 'price' => '₹12,000'];
        $this->index->useEntries($entries);
        $this->pages = [[$this->catalogItem('amzonite-yacht-in-goa', ['url' => 'https://www.accretionaviation.com/motor-yacht-goa/amzonite-yacht-in-goa.php'])]];

        $this->sync();

        $item = $this->item('amzonite-yacht-in-goa');
        $this->assertSame([(string) $this->goaYacht->id, 777], [(string) $item->product_id, $item->website_service_product_id]);
        $this->assertNotContains('url_folder_map:motor-yacht-goa', $item->mapping_notes);
    }

    public function test_multiple_crm_products_and_price_disagreement_are_never_resolved_by_guessing(): void
    {
        $entries = $this->catalogEntries();
        $entries[] = ['level' => 'product', 'url' => 'https://accretionaviation.com/mumbai-heli-15', 'slug' => 'mumbai-heli-15',
            'product_ids' => [(string) $this->mumbaiHeliA->id, (string) $this->mumbaiHeliB->id], 'website_service_type_id' => 42,
            'website_location_id' => 9, 'website_service_product_id' => 601, 'city' => 'Mumbai', 'name' => 'Heli 15', 'price' => '₹8,000'];
        $this->index->useEntries($entries);
        $this->pages = [[
            $this->catalogItem('mumbai-heli-15', ['price' => '₹8,000.00']),
            $this->catalogItem('bay-star-goa-yacht', ['price' => '₹15,000.00']),
        ]];

        $this->sync();

        $heli = $this->item('mumbai-heli-15');
        $this->assertSame('ambiguous', $heli->mapping_status);
        $this->assertNull($heli->product_id);
        $this->assertContains('multiple_crm_products_for_service_type', $heli->mapping_notes);

        $yacht = $this->item('bay-star-goa-yacht');
        $this->assertSame('mapped', $yacht->mapping_status);
        $this->assertTrue($yacht->price_conflict, 'Website ₹12,000 vs catalog ₹15,000.');
    }

    public function test_incomplete_or_failed_runs_never_deactivate_items_and_complete_runs_do(): void
    {
        $this->pages = [[$this->catalogItem('bay-star-goa-yacht'), $this->catalogItem('old-item')]];
        $this->sync();

        // Meta reports more products than were returned: incomplete.
        $this->pages = [[$this->catalogItem('bay-star-goa-yacht')]];
        $this->productCount = 2;
        $this->assertSame('incomplete', $this->sync()['status']);
        $this->assertTrue($this->item('old-item')->is_present);

        // A page fails mid-run.
        $this->pages = [[$this->catalogItem('bay-star-goa-yacht')], ['http_status' => 500, 'body' => ['error' => ['code' => 1, 'message' => 'oops']]]];
        $this->productCount = null;
        $failed = $this->sync();
        $this->assertSame(['failed', 'graph_error'], [$failed['status'], $failed['error']]);
        $this->assertTrue($this->item('old-item')->is_present);

        // Complete run without the item.
        $this->pages = [[$this->catalogItem('bay-star-goa-yacht')]];
        $complete = $this->sync();
        $this->assertSame(['complete', 1], [$complete['status'], $complete['counts']['marked_absent']]);
        $this->assertFalse($this->item('old-item')->is_present);
        $this->assertSame(1, $complete['counts']['unchanged']);
    }

    public function test_duplicate_retailer_ids_make_the_run_incomplete(): void
    {
        $this->pages = [[$this->catalogItem('bay-star-goa-yacht'), $this->catalogItem('bay-star-goa-yacht', ['name' => 'Other'])]];

        $result = $this->sync();

        $this->assertSame('incomplete', $result['status']);
        $this->assertSame(1, $result['counts']['duplicate_retailer_ids']);
        $this->assertSame('Item bay-star-goa-yacht', $this->item('bay-star-goa-yacht')->name, 'The first occurrence is kept.');
    }

    public function test_graph_errors_are_sanitized_and_mapped_to_codes(): void
    {
        $client = new MetaGraphCatalogClient();

        foreach ([
            [401, ['error' => ['code' => 190, 'message' => 'Invalid OAuth '.self::TOKEN]], 'token_invalid'],
            [403, ['error' => ['code' => 10, 'message' => 'no permission']], 'permission_denied'],
            [400, ['error' => ['code' => 4, 'message' => 'rate']], 'rate_limited'],
        ] as [$status, $body, $code]) {
            Http::swap(new \Illuminate\Http\Client\Factory());
            Http::fake(['*' => Http::response($body, $status)]);

            try {
                $client->catalogInfo(self::CATALOG);
                $this->fail('Expected '.$code);
            } catch (MetaCatalogException $exception) {
                $this->assertSame($code, $exception->errorCode());
                $this->assertStringNotContainsString(self::TOKEN, $exception->getMessage());
            }
        }

        config()->set('meta_catalog.access_token', '');
        try {
            $client->catalogInfo(self::CATALOG);
            $this->fail('Expected credentials_missing');
        } catch (MetaCatalogException $exception) {
            $this->assertSame('credentials_missing', $exception->errorCode());
        }

        config()->set('meta_catalog.access_token', self::TOKEN);
        $this->expectException(MetaCatalogException::class);
        $client->catalogInfo('1843230583459016/products?fields=id');
    }

    public function test_missing_index_keeps_the_previous_mapping(): void
    {
        $this->pages = [[$this->catalogItem('bay-star-goa-yacht')]];
        $this->sync();
        $this->assertSame('mapped', $this->item('bay-star-goa-yacht')->mapping_status);

        $this->index->useEntries([]);
        $result = $this->sync();

        $this->assertSame('index_unavailable', $result['mapping']['status']);
        $this->assertSame('mapped', $this->item('bay-star-goa-yacht')->mapping_status);
    }

    public function test_eligibility_requires_mapping_freshness_stock_city_and_no_conflict(): void
    {
        $this->pages = [[
            $this->catalogItem('bay-star-goa-yacht'),
            $this->catalogItem('bay-star-out', ['url' => 'https://accretionaviation.com/bay-star-goa-yacht-out', 'availability' => 'out of stock']),
        ]];
        $entries = $this->catalogEntries();
        $entries[] = ['level' => 'product', 'url' => 'https://accretionaviation.com/bay-star-goa-yacht-out', 'slug' => 'bay-star-out',
            'product_ids' => [(string) $this->goaYacht->id], 'website_service_type_id' => 41, 'website_location_id' => 7,
            'website_service_product_id' => 504, 'city' => 'Goa', 'name' => 'Out', 'price' => null];
        $this->index->useEntries($entries);
        $this->sync();
        $eligibility = app(CatalogEligibilityService::class);
        $products = collect([$this->goaYacht]);

        $this->assertSame(['bay-star-goa-yacht'], $eligibility->eligible($products, ['city' => 'Goa'], 5)->pluck('retailer_id')->all());
        $this->assertCount(0, $eligibility->eligible($products, ['city' => 'Mumbai']), 'Another city is never offered.');
        $this->assertCount(0, $eligibility->eligible($products, []), 'Unknown city: no catalog item is chosen.');
        $this->assertCount(0, $eligibility->eligible(collect([$this->mumbaiHeliA]), ['city' => 'Goa']));

        $this->item('bay-star-goa-yacht')->forceFill(['price_conflict' => true])->save();
        $this->assertCount(0, $eligibility->eligible($products, ['city' => 'Goa']));
        $this->item('bay-star-goa-yacht')->forceFill(['price_conflict' => false, 'last_seen_at' => now()->subHours(25)])->save();
        $this->assertCount(0, $eligibility->eligible($products, ['city' => 'Goa']), 'Stale catalog data is not used.');

        $this->assertFalse($eligibility->sendingEnabled(), 'Native catalog sending stays disabled by default.');
    }

    public function test_command_requires_configuration_and_never_runs_twice_concurrently(): void
    {
        config()->set('meta_catalog.catalog_id', '');
        $this->artisan('meta:sync-catalog')->assertExitCode(1);
        Http::assertNothingSent();

        config()->set('meta_catalog.catalog_id', self::CATALOG);
        $lock = \Illuminate\Support\Facades\Cache::lock('meta:sync-catalog', 60);
        $this->assertTrue($lock->get());
        $this->artisan('meta:sync-catalog')->expectsOutput('Meta Catalog synchronization already running.')->assertExitCode(0);
        Http::assertNothingSent();
        $lock->release();
    }
}
