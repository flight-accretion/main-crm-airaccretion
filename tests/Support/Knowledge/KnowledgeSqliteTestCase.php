<?php

namespace Tests\Support\Knowledge;

use App\Models\Product;
use App\Services\Knowledge\KnowledgeDriveClient;
use App\Services\Knowledge\WebsiteCatalogIndex;
use App\Services\WebsiteCatalogDataService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\WhatsAppAiSqliteTestCase;

/**
 * SQLite fixture for the Drive knowledge / Meta Catalog layer: the existing
 * ai_knowledge migration plus the 2026_12_26 extension, a fake Drive folder
 * and a fixed website catalog index. No network. SQLite does not prove
 * PostgreSQL locking or full-text behaviour (see the *PostgresTest suites).
 */
abstract class KnowledgeSqliteTestCase extends WhatsAppAiSqliteTestCase
{
    use N8nKnowledgeFixtures;

    protected FakeKnowledgeDriveClient $drive;

    protected WebsiteCatalogIndex $index;

    protected Product $goaYacht;

    protected Product $mumbaiHeliA;

    protected Product $mumbaiHeliB;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::table('products', function (Blueprint $table) {
            $table->unsignedBigInteger('website_service_type_id')->nullable();
            $table->boolean('is_private')->default(false);
            $table->boolean('is_airambulance')->default(false);
        });

        require_once database_path('migrations/2026_12_16_134620_create_ai_knowledge_tables.php');
        (new \CreateAiKnowledgeTables())->up();
        require_once database_path('migrations/2026_12_26_100000_extend_ai_knowledge_for_drive_and_meta_catalog.php');
        (new \ExtendAiKnowledgeForDriveAndMetaCatalog())->up();

        config()->set('ai_knowledge.drive.folder_id', 'test-folder');
        config()->set('ai_knowledge.freshness.max_age_days', 21);
        config()->set('ai_knowledge.retire_guard_percent', 50);

        $this->goaYacht = $this->product('Goa Yacht', 41);
        $this->mumbaiHeliA = $this->product('Mumbai Helicopter Shared', 42);
        $this->mumbaiHeliB = $this->product('Mumbai Helicopter Private', 42);

        $this->drive = new FakeKnowledgeDriveClient();
        $this->app->instance(KnowledgeDriveClient::class, $this->drive);

        $this->index = new WebsiteCatalogIndex($this->app->make(WebsiteCatalogDataService::class));
        $this->index->useEntries($this->catalogEntries());
        $this->app->instance(WebsiteCatalogIndex::class, $this->index);
    }

    protected function product(string $name, int $typeId): Product
    {
        $product = Product::create(['id' => (string) Str::uuid(), 'product' => $name, 'status' => 1]);
        Product::query()->whereKey($product->id)->update(['website_service_type_id' => $typeId]);

        return $product->refresh();
    }

    protected function catalogEntries(): array
    {
        return [
            [
                'level' => 'location', 'url' => 'https://accretionaviation.com/yacht-in-goa', 'slug' => 'yacht-in-goa',
                'product_ids' => [(string) $this->goaYacht->id], 'website_service_type_id' => 41,
                'website_location_id' => 7, 'website_service_product_id' => null, 'city' => 'Goa', 'name' => 'Yacht in Goa', 'price' => null,
            ],
            [
                'level' => 'product', 'url' => 'https://accretionaviation.com/bay-star-goa-yacht', 'slug' => 'bay-star-goa-yacht',
                'product_ids' => [(string) $this->goaYacht->id], 'website_service_type_id' => 41,
                'website_location_id' => 7, 'website_service_product_id' => 501, 'city' => 'Goa', 'name' => 'Bay Star Yacht', 'price' => '₹12,000',
            ],
            [
                'level' => 'location', 'url' => 'https://accretionaviation.com/yacht-in-mumbai', 'slug' => 'yacht-in-mumbai',
                'product_ids' => [(string) $this->goaYacht->id], 'website_service_type_id' => 41,
                'website_location_id' => 8, 'website_service_product_id' => null, 'city' => 'Mumbai', 'name' => 'Yacht in Mumbai', 'price' => null,
            ],
            [
                'level' => 'location', 'url' => 'https://accretionaviation.com/helicopter-ride-in-mumbai', 'slug' => 'helicopter-ride-in-mumbai',
                'product_ids' => [(string) $this->mumbaiHeliA->id, (string) $this->mumbaiHeliB->id], 'website_service_type_id' => 42,
                'website_location_id' => 9, 'website_service_product_id' => null, 'city' => 'Mumbai', 'name' => 'Helicopter ride in Mumbai', 'price' => null,
            ],
        ];
    }

    protected function putDocument(array $document): string
    {
        [$name, $body] = $document;
        $this->drive->put($name, $body);

        return $name;
    }
}
