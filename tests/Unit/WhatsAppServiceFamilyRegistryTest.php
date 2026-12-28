<?php

namespace Tests\Unit;

use App\Models\Product;
use App\Services\WebsiteCatalogProductSyncService;
use App\Services\WhatsApp\ProductServiceFamilyService;
use App\Services\WhatsAppDeterministicRouterService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\WhatsAppAiSqliteTestCase;

/**
 * Database/config-driven service families: registered families stay inert
 * until enabled (owner confirmation), add-ons are never discovered alone,
 * medical transport hands over urgently, and website name mismatches cannot
 * create duplicate CRM products.
 */
class WhatsAppServiceFamilyRegistryTest extends WhatsAppAiSqliteTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::table('products', function (Blueprint $table) {
            if (!Schema::hasColumn('products', 'website_service_type_id')) {
                $table->unsignedBigInteger('website_service_type_id')->nullable();
            }
            $table->string('ai_service_family', 60)->nullable();
            $table->boolean('ai_discoverable')->nullable();
            $table->string('ai_family_updated_by', 100)->nullable();
            $table->timestamp('ai_family_updated_at')->nullable();
        });
    }

    public function test_registered_families_are_inert_until_enabled(): void
    {
        $router = app(WhatsAppDeterministicRouterService::class);

        foreach (['helicopter_transfer', 'flower_shower', 'ground_ambulance', 'train_ambulance', 'cab_addon', 'hotel_addon'] as $family) {
            $this->assertTrue(ProductServiceFamilyService::isKnown($family));
            $this->assertFalse(ProductServiceFamilyService::isEnabled($family), $family.' is disabled by default');
        }

        $this->assertNull($router->serviceFamilyOf('Helicopter transfer from Bagdogra to Gangtok'));
        $this->assertNull($router->serviceFamilyOf('We want a flower shower for the wedding'));
        // Existing behaviour is unchanged while disabled.
        $this->assertSame('air_ambulance', $router->serviceFamilyOf('train ambulance for patient transfer'));
        $this->assertSame('yacht', $router->serviceFamilyOf('yacht in goa'));

        config(['whatsapp_service_families.families.helicopter_transfer.enabled' => true]);
        config(['whatsapp_service_families.families.flower_shower.enabled' => true]);
        config(['whatsapp_service_families.families.train_ambulance.enabled' => true]);

        $this->assertSame('helicopter_transfer', $router->serviceFamilyOf('Helicopter transfer from Bagdogra to Gangtok'));
        $this->assertSame('flower_shower', $router->serviceFamilyOf('We want a flower shower for the wedding'));
        $this->assertSame('train_ambulance', $router->serviceFamilyOf('train ambulance for patient transfer'), 'Specific medical wording is checked first.');
        $this->assertSame('air_ambulance', $router->serviceFamilyOf('air ambulance for patient transfer'));
    }

    public function test_urgent_medical_transport_hands_over_immediately_once_enabled(): void
    {
        $router = app(WhatsAppDeterministicRouterService::class);
        $this->assertNotSame('urgent_medical_transport', $router->route('Urgent ground ambulance needed now')['reason']);

        config(['whatsapp_service_families.families.ground_ambulance.enabled' => true]);
        $route = $router->route('Urgent ground ambulance needed now');

        $this->assertTrue($route['handoff']);
        $this->assertSame('urgent_medical_transport', $route['reason']);
        $this->assertSame('P1', $route['priority']);
        $this->assertSame('urgent', \App\Services\WhatsApp\WhatsAppSafeReplies::handoffCategory('urgent_medical_transport'));
        $this->assertSame('urgent_air_ambulance', $router->route('urgent air ambulance needed')['reason'], 'Air ambulance keeps its reason.');
    }

    public function test_stored_family_takes_effect_only_when_enabled_and_addons_are_never_discovered(): void
    {
        $families = app(ProductServiceFamilyService::class);
        $gangtok = $this->product('Gangtok to Bagdogra Helicopter');
        $cab = $this->product('Cab service');

        $families->set($gangtok, 'helicopter_transfer', null, 'qa');
        $families->set($cab, 'cab_addon', null, 'qa');

        $this->assertSame(['family' => null, 'source' => 'none'], $families->resolve($gangtok->fresh()), 'Disabled family: name rule applies.');

        config(['whatsapp_service_families.families.helicopter_transfer.enabled' => true]);
        config(['whatsapp_service_families.families.cab_addon.enabled' => true]);

        $this->assertSame(['family' => 'helicopter_transfer', 'source' => 'data'], $families->resolve($gangtok->fresh()));
        $this->assertSame(['family' => null, 'source' => 'addon'], $families->resolve($cab->fresh()));
        $this->assertSame(['route', 'date', 'guests', 'luggage'], ProductServiceFamilyService::requirements('helicopter_transfer'));
        $this->assertTrue(ProductServiceFamilyService::requiresCustomQuote('cab_addon'));

        $this->expectException(\InvalidArgumentException::class);
        $families->set($gangtok, 'invented_family', null, 'qa');
    }

    public function test_website_name_mismatch_never_creates_a_duplicate_product(): void
    {
        $existing = $this->product('Yacht in Goa');
        $sync = app(WebsiteCatalogProductSyncService::class);

        foreach (['Yacht Goa', 'goa yacht', 'Yacht in Goa!', 'YACHT  IN  GOA'] as $name) {
            $this->assertSame((string) $existing->id, (string) optional($sync->nearDuplicateProduct($name))->id, $name);
        }
        $this->assertNull($sync->nearDuplicateProduct('Yacht in Mumbai'));
        $this->assertNull($sync->nearDuplicateProduct('Speed Boat Goa'));

        config(['crm.website_product_near_duplicate_guard' => false]);
        $this->assertNull($sync->nearDuplicateProduct('Yacht Goa'));
    }

    private function product(string $name): Product
    {
        return Product::create(['id' => (string) Str::uuid(), 'product' => $name, 'status' => 1])->refresh();
    }
}
