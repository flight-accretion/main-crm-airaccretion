<?php

namespace Tests\Unit\MetaCatalog;

use App\Models\MetaCatalogProduct;
use App\Services\WhatsApp\CustomerLinkResolver;
use App\Services\WhatsApp\WhatsAppAiSalesPrompt;
use App\Services\WhatsAppOpenAiClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\Support\Knowledge\KnowledgeSqliteTestCase;

/**
 * Supporting pieces of the direct Meta catalog path: read-only setup
 * verification, customer link understanding without fetching, the versioned
 * prompt switch, catalog reference parsing and the mapping coverage report.
 */
class MetaWhatsAppAssistantSupportTest extends KnowledgeSqliteTestCase
{
    private const TOKEN = 'test-verify-token-never-printed';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('meta_whatsapp.waba_id', '200000000000001');
        config()->set('meta_whatsapp.sales_phone_number_id', '109876543210987');
        config()->set('meta_whatsapp.access_token', self::TOKEN);
        config()->set('meta_catalog.catalog_id', '1843230583459016');
    }

    // ---- meta:whatsapp-verify ------------------------------------------

    public function test_verify_command_passes_only_with_cloud_api_number_and_connected_catalog(): void
    {
        $this->fakeGraph('CLOUD_API', ['1843230583459016']);

        $exit = Artisan::call('meta:whatsapp-verify');
        $output = Artisan::output();

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('controlled test send', $output);
        $this->assertStringNotContainsString(self::TOKEN, $output);
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer '.self::TOKEN));
        Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET' || str_contains($request->url(), self::TOKEN));
    }

    public function test_verify_command_holds_when_number_is_not_on_cloud_api_or_catalog_not_connected(): void
    {
        $this->fakeGraph('ON_PREMISE', ['999']);

        $exit = Artisan::call('meta:whatsapp-verify');
        $output = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('HOLD', $output);
        $this->assertStringContainsString('not on the Cloud API platform', $output);
        $this->assertStringContainsString('not confirmed as connected', $output);
        $this->assertStringNotContainsString(self::TOKEN, $output);
    }

    public function test_verify_command_holds_on_permission_errors_and_missing_configuration(): void
    {
        Http::fake(fn () => Http::response(['error' => ['code' => 10, 'message' => 'no permission', 'type' => 'OAuthException']], 403));
        $this->assertSame(1, Artisan::call('meta:whatsapp-verify'));
        $this->assertStringContainsString('permission_denied', Artisan::output());

        config()->set('meta_whatsapp.access_token', '');
        $this->assertSame(1, Artisan::call('meta:whatsapp-verify'));
        $this->assertStringContainsString('configuration is incomplete', Artisan::output());
    }

    // ---- links -----------------------------------------------------------

    public function test_own_website_links_are_matched_and_external_links_are_never_opened(): void
    {
        Http::fake(fn () => Http::response('should never be fetched', 500));
        $index = ['services' => [
            41 => ['name' => 'Bay Star Yacht', 'city' => 'Goa', 'urls' => ['https://accretionaviation.com/bay-star-goa-yacht']],
            42 => ['name' => 'Heli Ride A', 'city' => 'Mumbai', 'urls' => ['https://accretionaviation.com/mumbai/heli-ride']],
            43 => ['name' => 'Heli Ride B', 'city' => 'Pune', 'urls' => ['https://accretionaviation.com/pune/heli-ride']],
        ]];
        $messages = collect([(object) ['body' => 'Is this free? https://www.accretionaviation.com/bay-star-goa-yacht?utm_source=ig. Also http://169.254.169.254/latest/meta-data and https://accretionaviation.com/delhi/heli-ride']]);

        $lines = app(CustomerLinkResolver::class)->describe($messages, $index);

        $this->assertCount(3, $lines);
        $this->assertStringContainsString('"Bay Star Yacht" in Goa (website_service_product_id 41)', $lines[0]);
        $this->assertStringContainsString('External link (not opened by the CRM)', $lines[1]);
        $this->assertStringContainsString('not in the current catalog data', $lines[2], 'A slug shared by two products is never guessed.');
        $this->assertSame([], app(CustomerLinkResolver::class)->describe(collect([(object) ['body' => 'No link here']]), $index));
        Http::assertNothingSent();
    }

    public function test_at_most_three_links_are_described(): void
    {
        $body = implode(' ', array_map(fn ($i) => "https://example.com/{$i}", range(1, 6)));

        $this->assertCount(3, app(CustomerLinkResolver::class)->describe(collect([(object) ['body' => $body]]), []));
    }

    // ---- prompt and parsing ----------------------------------------------

    public function test_versioned_prompt_is_inactive_until_selected(): void
    {
        config()->set('whatcrm.ai_sales_prompt_version', null);
        $this->assertFalse(WhatsAppAiSalesPrompt::selected());

        config()->set('whatcrm.ai_sales_prompt_version', 'sales-assistant-older');
        $this->assertFalse(WhatsAppAiSalesPrompt::selected());

        config()->set('whatcrm.ai_sales_prompt_version', WhatsAppAiSalesPrompt::VERSION);
        $this->assertTrue(WhatsAppAiSalesPrompt::selected());

        $text = WhatsAppAiSalesPrompt::text();
        foreach (['IDENTITY', 'KNOWLEDGE', 'SERVICES', 'QUALIFICATION', 'SALES BEHAVIOUR', 'PRICING', 'CATALOG', 'HANDOFF', 'OUTPUT'] as $section) {
            $this->assertMatchesRegularExpression('/^'.$section.'$/m', $text, $section.' section missing');
        }
        $this->assertMatchesRegularExpression('/air ambulance/i', $text);
    }

    public function test_catalog_references_accept_only_candidate_shaped_refs(): void
    {
        $client = app(WhatsAppOpenAiClient::class);
        $method = new \ReflectionMethod($client, 'catalogReferences');
        $method->setAccessible(true);

        $this->assertSame(['K1', 'K12'], $method->invoke($client, ['K1', ' K12 ', 'K1', 'K0', 'K100', 'bay-star-goa-yacht', 29315754391429414, ['K2']]));
        $this->assertSame([], $method->invoke($client, 'K1'));
        $this->assertCount(30, $method->invoke($client, array_map(fn ($i) => "K{$i}", range(1, 99))));
    }

    // ---- mapping report --------------------------------------------------

    public function test_mapping_report_counts_duplicates_unavailable_and_conflicts(): void
    {
        $this->catalogItem('a', ['website_service_product_id' => 41, 'website_location_id' => 7]);
        $this->catalogItem('b', ['website_service_product_id' => 41, 'website_location_id' => 7]);
        $this->catalogItem('c', ['website_service_product_id' => 41, 'website_location_id' => 8]);
        $this->catalogItem('d', ['availability' => 'out of stock']);
        $this->catalogItem('e', ['visibility' => 'hidden', 'price_conflict' => true]);
        $this->catalogItem('f', ['mapping_status' => 'ambiguous', 'is_present' => false]);
        $this->catalogItem('g', ['mapping_status' => 'unmapped']);

        $this->assertSame(0, Artisan::call('meta:catalog-mapping-report'));
        $summary = $this->summary(Artisan::output());

        $this->assertSame('7', $summary['total_catalog_products']);
        $this->assertSame('5', $summary['mapped']);
        $this->assertSame('1', $summary['ambiguous']);
        $this->assertSame('1', $summary['unmapped']);
        $this->assertSame('2', $summary['duplicate_mappings']);
        $this->assertSame('3', $summary['disabled_or_unavailable']);
        $this->assertSame('1', $summary['price_conflict']);
        $this->assertSame('1', $summary['not_present']);
        $this->assertSame(1, MetaCatalogProduct::query()->where('retailer_id', 'a')->count(), 'The report is read-only.');
    }

    // ------------------------------------------------------------------

    private function fakeGraph(string $platform, array $catalogIds): void
    {
        Http::fake(function (Request $request) use ($platform, $catalogIds) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            return match (true) {
                str_ends_with($path, '/109876543210987') => Http::response(['id' => '109876543210987', 'display_phone_number' => '+91 90000 00000', 'verified_name' => 'Sales', 'platform_type' => $platform, 'status' => 'CONNECTED', 'quality_rating' => 'GREEN']),
                str_ends_with($path, '/phone_numbers') => Http::response(['data' => [['id' => '109876543210987', 'display_phone_number' => '+91 90000 00000']]]),
                str_ends_with($path, '/product_catalogs') => Http::response(['data' => array_map(fn ($id) => ['id' => $id, 'name' => 'Catalog'], $catalogIds)]),
                str_ends_with($path, '/subscribed_apps') => Http::response(['data' => [['whatsapp_business_api_data' => ['name' => 'WhatCRM']]]]),
                str_ends_with($path, '/whatsapp_commerce_settings') => Http::response(['data' => [['is_catalog_visible' => true, 'is_cart_enabled' => true]]]),
                default => Http::response(['error' => ['code' => 100, 'message' => 'unexpected']], 400),
            };
        });
    }

    private function catalogItem(string $retailerId, array $overrides = []): MetaCatalogProduct
    {
        return MetaCatalogProduct::query()->create(array_merge([
            'catalog_id' => '1843230583459016', 'retailer_id' => $retailerId, 'name' => 'Item '.$retailerId,
            'content_hash' => hash('sha256', $retailerId), 'first_seen_at' => now(), 'last_seen_at' => now(),
            'mapping_status' => 'mapped', 'is_present' => true, 'availability' => 'in stock', 'visibility' => 'published',
        ], $overrides));
    }

    private function summary(string $output): array
    {
        preg_match_all("/^\\|\\s*([a-z_]+)\\s*\\|\\s*([^|]*?)\\s*\\|\\s*\\r?$/m", $output, $matches, PREG_SET_ORDER);

        return collect($matches)->mapWithKeys(fn ($m) => [$m[1] => $m[2]])->all();
    }
}
