<?php

namespace Tests\Feature;

use App\Models\{User, UserType, Vendor};
use App\Services\VendorPricingService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB, Schema, Storage};
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Vendor Master purchase pricing (vendors.service_amounts / extra_service_amounts).
 * Isolated in-memory SQLite, like VendorsDesignTest; no working CRM database is touched.
 */
class VendorMasterPricingTest extends TestCase
{
    private string $serviceA;
    private string $serviceB;
    private string $extraA;
    private string $vendorOnlyExtra;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'vendor_pricing_test', 'database.connections.vendor_pricing_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'cache.default' => 'array']);
        DB::purge('vendor_pricing_test');
        foreach (['vendors', 'countries', 'states', 'cities', 'products', 'services', 'extra_services', 'users', 'user_types'] as $table) {
            Schema::create($table, function (Blueprint $t) use ($table) {
                $t->uuid('id')->primary(); $t->integer('status')->default(1); $t->timestamps();
                if (in_array($table, ['countries', 'states', 'cities', 'users', 'vendors'])) $t->string('name');
                if ($table === 'states') $t->uuid('country_id');
                if ($table === 'cities') $t->uuid('state_id');
                if ($table === 'countries') { $t->string('phonecode')->default('91'); $t->string('isd_code')->default('91'); }
                if ($table === 'products') $t->string('product');
                if ($table === 'services') { $t->string('service'); $t->text('product_ids')->nullable(); $t->decimal('service_amount', 15, 2)->nullable(); }
                if ($table === 'extra_services') { $t->string('extra_service'); $t->text('description')->nullable(); $t->integer('extra_service_amount')->default(0); $t->string('usage_scope')->default('customer'); }
                if (in_array($table, ['users', 'vendors'])) $t->string('email')->nullable();
                if ($table === 'user_types') $t->string('user_type');
                if ($table === 'users') $t->uuid('user_type_id');
                if ($table === 'vendors') {
                    $t->uuid('city_id')->nullable(); $t->string('contact_number'); $t->text('address')->nullable(); $t->text('map_link')->nullable(); $t->text('bank_details')->nullable(); $t->string('profile_image')->nullable();
                    foreach (['product_ids', 'service_ids', 'extra_service_ids', 'service_amounts', 'extra_service_amounts'] as $column) $t->text($column)->nullable();
                }
            });
        }
        view()->getFinder()->prependLocation(base_path('tests/Fixtures/kpi-tools/views'));

        $this->serviceA = $this->row('services', ['service' => 'Helicopter Ride', 'service_amount' => 40000]);
        $this->serviceB = $this->row('services', ['service' => 'Airport Transfer', 'service_amount' => 5000]);
        $this->extraA = $this->row('extra_services', ['extra_service' => 'Photography']);
        $this->vendorOnlyExtra = $this->row('extra_services', ['extra_service' => 'Pilot Night Halt', 'usage_scope' => 'vendor']);
        $this->actor(UserType::SUPER_ADMIN);
    }

    private function row(string $table, array $values): string
    {
        $id = (string) Str::uuid();
        DB::table($table)->insert(array_merge(['id' => $id], $values));
        return $id;
    }

    private function actor(string $role): void
    {
        $id = $this->row('user_types', ['user_type' => $role]);
        $this->actingAs(User::forceCreate(['id' => (string) Str::uuid(), 'name' => 'Pricing user', 'email' => Str::uuid().'@example.test', 'user_type_id' => $id, 'status' => 1]));
    }

    private function vendor(array $values = []): Vendor
    {
        return Vendor::create(array_merge([
            'id' => (string) Str::uuid(), 'name' => 'Sky Partner', 'email' => 'sky@example.test',
            'contact_number' => '+91-9'.random_int(100000000, 999999999),
            'product_ids' => [], 'service_ids' => [], 'extra_service_ids' => [],
        ], $values));
    }

    private function updatePayload(array $values = []): array
    {
        return array_merge([
            'name' => 'Sky Partner', 'email' => 'sky@example.test',
            'country_code' => '+91', 'contact_number' => '9123456789',
        ], $values);
    }

    /* ---------------------------------------------------------------
     | Creation and update
     * --------------------------------------------------------------- */

    public function test_store_saves_service_and_extra_amounts_with_zero_valid_and_blank_unconfigured(): void
    {
        $this->post(route('admin.vendors.store'), [
            'name' => 'Sky Partner', 'email' => 'new@example.test', 'country_code' => '+91', 'contact_number' => '9000000001',
            'service_ids' => [$this->serviceA, $this->serviceB],
            'extra_service_ids' => [$this->extraA, $this->vendorOnlyExtra],
            'service_amounts' => [$this->serviceA => '25000', $this->serviceB => ''],
            'extra_service_amounts' => [$this->extraA => '0', $this->vendorOnlyExtra => '1500.5'],
        ])->assertRedirect(route('admin.vendors.index'))->assertSessionHasNoErrors();

        $vendor = Vendor::where('email', 'new@example.test')->firstOrFail();
        $this->assertSame([$this->serviceA => '25000.00'], $vendor->service_amounts);
        $this->assertSame([$this->extraA => '0.00', $this->vendorOnlyExtra => '1500.50'], $vendor->extra_service_amounts);
        $this->assertSame('25000.00', $vendor->configuredServiceCost($this->serviceA));
        $this->assertNull($vendor->configuredServiceCost($this->serviceB), 'blank means not configured');
        $this->assertSame('0.00', $vendor->configuredExtraServiceCost($this->extraA), 'zero stays configured');
    }

    public function test_update_changes_amounts_clears_blank_and_drops_deselected_items(): void
    {
        $vendor = $this->vendor([
            'service_ids' => [$this->serviceA, $this->serviceB], 'extra_service_ids' => [$this->extraA],
            'service_amounts' => [$this->serviceA => '25000.00', $this->serviceB => '3000.00'],
            'extra_service_amounts' => [$this->extraA => '2000.00'],
        ]);

        $this->putJson(route('admin.vendors.update', $vendor), $this->updatePayload([
            'service_ids' => [$this->serviceA],
            'extra_service_ids' => [$this->extraA],
            'service_amounts' => [$this->serviceA => '26000.25'],
            'extra_service_amounts' => [$this->extraA => ''],
        ]))->assertOk()->assertJsonPath('success', true);

        $vendor->refresh();
        $this->assertSame([$this->serviceA => '26000.25'], $vendor->service_amounts, 'deselected service B loses its amount');
        $this->assertSame([], $vendor->extra_service_amounts, 'explicit blank clears the configuration');
    }

    public function test_legacy_update_without_pricing_fields_preserves_amounts_of_still_selected_items(): void
    {
        $vendor = $this->vendor([
            'service_ids' => [$this->serviceA, $this->serviceB], 'extra_service_ids' => [$this->extraA],
            'service_amounts' => [$this->serviceA => '25000.00', $this->serviceB => '3000.00'],
            'extra_service_amounts' => [$this->extraA => '0.00'],
        ]);

        $this->putJson(route('admin.vendors.update', $vendor), $this->updatePayload([
            'service_ids' => [$this->serviceA], 'extra_service_ids' => [$this->extraA],
        ]))->assertOk();

        $vendor->refresh();
        $this->assertSame([$this->serviceA => '25000.00'], $vendor->service_amounts);
        $this->assertSame([$this->extraA => '0.00'], $vendor->extra_service_amounts);
    }

    /* ---------------------------------------------------------------
     | Validation
     * --------------------------------------------------------------- */

    public function invalidAmounts(): array
    {
        return [
            'negative' => ['-1'],
            'three decimals' => ['10.123'],
            'fourteen digits' => ['12345678901234'],
            'text' => ['abc'],
            'nested array' => [['1000']],
            'exponent' => ['1e5'],
        ];
    }

    /** @dataProvider invalidAmounts */
    public function test_invalid_amounts_are_rejected_on_update_and_store($amount): void
    {
        $vendor = $this->vendor(['service_ids' => [$this->serviceA], 'service_amounts' => [$this->serviceA => '25000.00']]);

        $this->putJson(route('admin.vendors.update', $vendor), $this->updatePayload([
            'service_ids' => [$this->serviceA], 'service_amounts' => [$this->serviceA => $amount],
        ]))->assertStatus(422)->assertJsonValidationErrors(['service_amounts.'.$this->serviceA], 'errors');
        $this->assertSame([$this->serviceA => '25000.00'], $vendor->fresh()->service_amounts);

        $this->post(route('admin.vendors.store'), [
            'name' => 'Other Partner', 'country_code' => '+91', 'contact_number' => '9000000002',
            'service_ids' => [$this->serviceA], 'service_amounts' => [$this->serviceA => $amount],
        ])->assertSessionHasErrors('service_amounts.'.$this->serviceA);
        $this->assertSame(1, Vendor::count());
    }

    public function test_add_form_pricing_error_is_readable_shown_once_and_input_restored(): void
    {
        $this->from(route('admin.vendors.index'))->post(route('admin.vendors.store'), [
            'name' => 'Other Partner', 'country_code' => '+91', 'contact_number' => '9000000005',
            'service_ids' => [$this->serviceA], 'service_amounts' => [$this->serviceA => '12.345'],
        ])->assertRedirect(route('admin.vendors.index'));

        $html = $this->get(route('admin.vendors.index'))->assertOk()->getContent();
        $message = 'Vendor amount must be 0 or more, with up to 13 digits and 2 decimal places.';
        $this->assertSame(1, substr_count($html, $message), 'error shown once (Add form only, not repeated in Edit)');
        $this->assertStringContainsString('"'.$this->serviceA.'":"12.345"', $html, 'entered amount restored for the pricing table');
    }

    public function test_maximum_amount_and_two_decimals_are_accepted(): void
    {
        $vendor = $this->vendor(['service_ids' => [$this->serviceA]]);
        $this->putJson(route('admin.vendors.update', $vendor), $this->updatePayload([
            'service_ids' => [$this->serviceA], 'service_amounts' => [$this->serviceA => '9999999999999.99'],
        ]))->assertOk();
        $this->assertSame('9999999999999.99', $vendor->fresh()->configuredServiceCost($this->serviceA));
    }

    public function test_amounts_for_unselected_or_unknown_items_are_rejected(): void
    {
        $vendor = $this->vendor(['service_ids' => [$this->serviceA], 'extra_service_ids' => [$this->extraA]]);

        // Amount for a service the vendor does not offer.
        $this->putJson(route('admin.vendors.update', $vendor), $this->updatePayload([
            'service_ids' => [$this->serviceA], 'extra_service_ids' => [$this->extraA],
            'service_amounts' => [$this->serviceB => '100'],
        ]))->assertStatus(422)->assertJsonValidationErrors(['service_amounts.'.$this->serviceB], 'errors');

        // Non-UUID key.
        $this->putJson(route('admin.vendors.update', $vendor), $this->updatePayload([
            'service_ids' => [$this->serviceA], 'service_amounts' => ['not-a-uuid' => '100'],
        ]))->assertStatus(422)->assertJsonValidationErrors(['service_amounts.not-a-uuid'], 'errors');

        // Explicit null selected-ID array must not bypass the key check.
        $this->putJson(route('admin.vendors.update', $vendor), $this->updatePayload([
            'service_ids' => null, 'extra_service_ids' => [$this->extraA],
            'service_amounts' => [$this->serviceA => '100'],
        ]))->assertStatus(422)->assertJsonValidationErrors(['service_amounts.'.$this->serviceA], 'errors');

        // Same on create.
        $this->post(route('admin.vendors.store'), [
            'name' => 'Other Partner', 'country_code' => '+91', 'contact_number' => '9000000003',
            'service_ids' => null, 'extra_service_ids' => [$this->extraA],
            'service_amounts' => [$this->serviceA => '100'],
        ])->assertSessionHasErrors('service_amounts.'.$this->serviceA);

        // Non-array amount map.
        $this->putJson(route('admin.vendors.update', $vendor), $this->updatePayload([
            'service_ids' => [$this->serviceA], 'service_amounts' => '100',
        ]))->assertStatus(422)->assertJsonValidationErrors(['service_amounts'], 'errors');

        $this->assertNull($vendor->fresh()->service_amounts);
    }

    public function test_sales_user_cannot_create_or_change_vendor_pricing(): void
    {
        $vendor = $this->vendor(['service_ids' => [$this->serviceA], 'service_amounts' => [$this->serviceA => '25000.00']]);
        $this->actor(UserType::SALES_EXECUTIVE);

        $this->putJson(route('admin.vendors.update', $vendor), $this->updatePayload([
            'service_ids' => [$this->serviceA], 'service_amounts' => [$this->serviceA => '1'],
        ]))->assertForbidden();
        $this->post(route('admin.vendors.store'), [
            'name' => 'Other Partner', 'country_code' => '+91', 'contact_number' => '9000000004',
            'service_ids' => [$this->serviceA], 'service_amounts' => [$this->serviceA => '1'],
        ])->assertForbidden();
        $this->getJson(route('admin.vendors.view-modal', $vendor))->assertForbidden();

        $this->assertSame([$this->serviceA => '25000.00'], $vendor->fresh()->service_amounts);
    }

    /* ---------------------------------------------------------------
     | Image replacement safety
     * --------------------------------------------------------------- */

    public function test_failed_update_keeps_old_image_and_discards_new_upload(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('vendor_images/old.png', 'old');
        $vendor = $this->vendor(['service_ids' => [$this->serviceA], 'profile_image' => 'vendor_images/old.png']);

        // Force the vendor UPDATE to fail after the image was stored.
        Schema::table('vendors', fn (Blueprint $t) => $t->dropColumn('map_link'));
        $this->putJson(route('admin.vendors.update', $vendor), $this->updatePayload([
            'service_ids' => [$this->serviceA], 'profile_image' => UploadedFile::fake()->image('new.png'),
        ]))->assertStatus(500);

        Storage::disk('public')->assertExists('vendor_images/old.png');
        $this->assertSame(['vendor_images/old.png'], Storage::disk('public')->allFiles('vendor_images'));
    }

    public function test_successful_update_replaces_image_after_commit(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('vendor_images/old.png', 'old');
        $vendor = $this->vendor(['service_ids' => [$this->serviceA], 'profile_image' => 'vendor_images/old.png']);

        $this->putJson(route('admin.vendors.update', $vendor), $this->updatePayload([
            'service_ids' => [$this->serviceA], 'profile_image' => UploadedFile::fake()->image('new.png'),
        ]))->assertOk();

        $new = $vendor->fresh()->profile_image;
        $this->assertNotSame('vendor_images/old.png', $new);
        Storage::disk('public')->assertExists($new);
        Storage::disk('public')->assertMissing('vendor_images/old.png');
    }

    /* ---------------------------------------------------------------
     | Auto-fill source (VendorPricingService)
     * --------------------------------------------------------------- */

    public function test_pricing_matrix_is_vendor_and_service_specific(): void
    {
        $vendorOne = $this->vendor([
            'service_ids' => [$this->serviceA, $this->serviceB], 'extra_service_ids' => [$this->extraA, $this->vendorOnlyExtra],
            'service_amounts' => [$this->serviceA => '25000.00', $this->serviceB => '3000.00'],
            'extra_service_amounts' => [$this->extraA => '2000.00', $this->vendorOnlyExtra => '0.00'],
        ]);
        $vendorTwo = $this->vendor([
            'service_ids' => [$this->serviceA, $this->serviceB],
            // B not configured; a stale amount for an unoffered extra must be ignored.
            'service_amounts' => [$this->serviceA => '27500.00'],
            'extra_service_amounts' => [$this->extraA => '999.00'],
        ]);

        $matrix = app(VendorPricingService::class)->matrix([$vendorOne, $vendorTwo]);

        $this->assertSame('25000.00', $matrix['services'][$this->serviceA][$vendorOne->id]);
        $this->assertSame('27500.00', $matrix['services'][$this->serviceA][$vendorTwo->id]);
        $this->assertSame('3000.00', $matrix['services'][$this->serviceB][$vendorOne->id]);
        $this->assertArrayNotHasKey($vendorTwo->id, $matrix['services'][$this->serviceB], 'unconfigured stays absent');
        $this->assertSame('2000.00', $matrix['extra_services'][$this->extraA][$vendorOne->id]);
        $this->assertArrayNotHasKey($vendorTwo->id, $matrix['extra_services'][$this->extraA], 'stale amount for an unoffered extra');
        $this->assertSame('0.00', $matrix['extra_services'][$this->vendorOnlyExtra][$vendorOne->id], 'vendor-only extra, configured zero');
    }

    public function test_view_modal_returns_saved_pricing(): void
    {
        $vendor = $this->vendor(['service_ids' => [$this->serviceA], 'service_amounts' => [$this->serviceA => '25000.00']]);
        $this->getJson(route('admin.vendors.view-modal', $vendor))->assertOk()
            ->assertJsonPath('vendor.service_amounts.'.$this->serviceA, '25000.00')
            ->assertJsonPath('relatedServices.0.id', $this->serviceA);
    }
}
