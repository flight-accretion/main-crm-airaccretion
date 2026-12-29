<?php

namespace Tests\Unit\MetaCatalog;

use App\Models\AiKnowledgeSource;
use App\Models\MetaCatalogProduct;
use App\Models\Product;
use App\Models\Service;
use App\Services\Knowledge\DriveKnowledgeSyncService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\Knowledge\KnowledgeSqliteTestCase;

/**
 * ai:product-mapping-report is read-only and only suggests: candidates need a
 * distinctive (city/route) match, generic pages are ignored, ties are flagged
 * ambiguous, and no mapping is written anywhere.
 */
class ProductMappingReportTest extends KnowledgeSqliteTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(fn () => Http::response(['error' => 'no network in this test'], 599));

        $this->dir = storage_path('framework/testing/mapping-'.Str::random(6));
        File::ensureDirectoryExists($this->dir.'/knowledge');

        foreach ([
            'https://www.accretionaviation.com/sightseeing-plane-ahmedabad.php',
            'https://www.accretionaviation.com/helicopter-ride-in-indore.php',
            'https://www.accretionaviation.com/contact.php',
            'https://www.accretionaviation.com/chardham-yatra-by-helicopter-package.php',
            'https://www.accretionaviation.com/chardham-yatra-by-helicopter-package/do-dham-yatra.php',
            'https://www.accretionaviation.com/do-dham-helicopter.php',
            'https://www.accretionaviation.com/shirdi-darshan-by-plane.php',
            'https://www.accretionaviation.com/sail-yacht-mumbai.php',
        ] as $i => $url) {
            file_put_contents($this->dir.'/knowledge/wa-knowledge-'.$i.'.json', json_encode(['source_url' => $url, 'source_title' => 'Helicopter Ride Ahmedabad Plane Tour Do Dham']));
        }
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_report_suggests_without_writing_and_flags_ambiguity(): void
    {
        $plane = $this->crmProduct('Private Plane Joyride Ahmedabad');
        $heli = $this->crmProduct('Helicopter Ride in Ahmedabad');
        $dham = $this->crmProduct('Do Dham Yatra by Helicopter');
        $placeholder = $this->crmProduct('Call Not Connected');
        $shirdi = $this->crmProduct('Mumbai Shirdi Mumbai');
        Service::query()->create(['id' => (string) Str::uuid(), 'service' => 'Do Dham Yatra Same Day Return', 'product_ids' => [(string) $dham->id], 'status' => 1]);

        $before = $this->snapshot();
        $this->artisan('ai:product-mapping-report', ['--knowledge-dir' => $this->dir.'/knowledge', '--out' => $this->dir.'/out'])->assertExitCode(0);
        $this->assertSame($before, $this->snapshot(), 'Read-only: nothing written.');

        $rows = collect(json_decode(file_get_contents($this->dir.'/out/report.json'), true))->keyBy('crm_product_id');

        $this->assertSame('https://www.accretionaviation.com/sightseeing-plane-ahmedabad.php', $rows[$plane->id]['url_candidates'][0]['url']);
        $this->assertSame([], $rows[$heli->id]['url_candidates'], 'Sharing only generic words (helicopter, ride) or a site-wide title is not a candidate.');
        $this->assertSame('helicopter_joyride', $rows[$heli->id]['service_family']);
        $this->assertSame('https://www.accretionaviation.com/chardham-yatra-by-helicopter-package/do-dham-yatra.php', $rows[$dham->id]['url_candidates'][0]['url']);
        $this->assertNotContains('https://www.accretionaviation.com/chardham-yatra-by-helicopter-package.php', array_column($rows[$dham->id]['url_candidates'], 'url'), 'Chardham shares only generic words with Do Dham.');
        $this->assertContains('ambiguous URL candidates', $rows[$shirdi->id]['issues'], 'Equal scores are flagged, not picked.');
        $this->assertSame(['Do Dham Yatra Same Day Return ['.Service::query()->value('id').']'], $rows[$dham->id]['crm_services']);
        $this->assertSame('confirm_sellable', $rows[$placeholder->id]['status'], 'Flagged for a decision, never excluded.');
        $this->assertNull($rows[$plane->id]['service_family']);
        $this->assertSame('plane_joyride', $rows[$plane->id]['proposed_family']);
        $this->assertContains('Meta catalog not synced locally (retailer candidates unknown)', $rows[$plane->id]['issues']);
        $this->assertStringContainsString('Nothing has been mapped or approved', file_get_contents($this->dir.'/out/report.md'));
    }

    public function test_retailer_candidates_come_from_the_local_catalog_reference_only(): void
    {
        $plane = $this->crmProduct('Private Plane Joyride Ahmedabad');
        MetaCatalogProduct::query()->create([
            'catalog_id' => 'CAT-1', 'retailer_id' => 'ahmedabad-plane-joyride', 'name' => 'Ahmedabad Private Plane Joyride',
            'availability' => 'in stock', 'visibility' => 'published', 'currency' => 'INR', 'content_hash' => hash('sha256', 'a'),
            'is_present' => true, 'first_seen_at' => now(), 'last_seen_at' => now(), 'mapping_status' => 'unmapped',
        ]);

        $this->artisan('ai:product-mapping-report', ['--knowledge-dir' => $this->dir.'/knowledge', '--out' => $this->dir.'/out'])->assertExitCode(0);
        $row = collect(json_decode(file_get_contents($this->dir.'/out/report.json'), true))->firstWhere('crm_product_id', (string) $plane->id);

        $this->assertSame([['retailer_id' => 'ahmedabad-plane-joyride', 'name' => 'Ahmedabad Private Plane Joyride', 'mapping_status' => 'unmapped', 'basis' => 'name_match']], $row['retailer_candidates']);
        $this->assertNull(MetaCatalogProduct::query()->value('product_id'), 'Never auto-mapped.');
        Http::assertNothingSent();
    }

    /**
     * ai_knowledge_sources has "name", not "title". PostgreSQL rejects an
     * unknown column, but SQLite reads a double-quoted unknown name as a
     * string, so the title value itself is asserted here (the PostgreSQL run
     * is covered in AiKnowledgeDrivePostgresTest).
     */
    public function test_imported_drive_sources_are_url_candidates_titled_by_their_name(): void
    {
        $url = 'https://accretionaviation.com/yacht-in-goa';
        $text = 'Sail from Panjim jetty on a private yacht.';
        $this->putDocument($this->knowledgeDocument($url, $text, [
            $this->knowledgeItem('goa', 'service', 'Yacht in Goa', $text, [$text], ['city' => 'Goa']),
        ]));
        $this->app->make(DriveKnowledgeSyncService::class)->run();

        $source = AiKnowledgeSource::query()->where('source_url', $url)->sole();
        $source->update(['name' => 'Goa yacht page (imported)']);
        $this->assertSame(AiKnowledgeSource::PROVIDER_GOOGLE_DRIVE, $source->provider);
        $this->assertFalse(Schema::hasColumn('ai_knowledge_sources', 'title'));

        $plane = $this->crmProduct('Private Plane Joyride Ahmedabad');
        $placeholder = $this->crmProduct('Call Not Connected');

        $before = $this->snapshot();
        $this->artisan('ai:product-mapping-report', ['--knowledge-dir' => $this->dir.'/knowledge', '--out' => $this->dir.'/out'])->assertExitCode(0);
        $this->assertSame($before, $this->snapshot(), 'Read-only: products, services, knowledge and catalog are unchanged.');

        $rows = collect(json_decode(file_get_contents($this->dir.'/out/report.json'), true))->keyBy('crm_product_id');

        $this->assertSame(['url' => $url, 'title' => 'Goa yacht page (imported)'], array_intersect_key($rows[$this->goaYacht->id]['url_candidates'][0], ['url' => 1, 'title' => 1]));
        $this->assertSame('https://www.accretionaviation.com/sightseeing-plane-ahmedabad.php', $rows[$plane->id]['url_candidates'][0]['url'], 'File-based candidates still work next to imported sources.');
        $this->assertSame('confirm_sellable', $rows[$placeholder->id]['status']);
        $this->assertSame(1, (int) $placeholder->fresh()->status, 'Never disabled.');
        $this->assertStringContainsString($url, file_get_contents($this->dir.'/out/report.md'));
        $this->assertStringContainsString($url, file_get_contents($this->dir.'/out/report.csv'));
    }

    private function crmProduct(string $name): Product
    {
        return Product::query()->create(['id' => (string) Str::uuid(), 'product' => $name, 'status' => 1]);
    }

    private function snapshot(): string
    {
        return json_encode([
            DB::table('products')->orderBy('id')->get()->toArray(),
            DB::table('services')->orderBy('id')->get()->toArray(),
            DB::table('meta_catalog_products')->orderBy('id')->get()->toArray(),
            DB::table('ai_knowledge_sources')->orderBy('id')->get()->toArray(),
            DB::table('ai_knowledge_items')->orderBy('id')->get()->toArray(),
        ]);
    }
}
