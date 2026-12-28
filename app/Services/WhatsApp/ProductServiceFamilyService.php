<?php

namespace App\Services\WhatsApp;

use App\Models\Product;
use App\Services\WhatsAppDeterministicRouterService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * The Sales AI service family of a CRM product, for service discovery.
 *
 * products.ai_service_family (set by an Owner or Admin through
 * `ai:product-family`) wins when it names a known family; otherwise the
 * family comes from the product name through the deterministic router,
 * exactly as before. products.ai_discoverable = false keeps a product out of
 * discovery (placeholders, add-ons); null leaves it to the family.
 *
 * Families are the router's vocabulary, because the customer's own words are
 * classified by the router. FAMILIES are the built-in ones; further families
 * (with phrases, requirements, add-on type and medical urgency) are registered
 * in config/whatsapp_service_families.php. A registered family may be stored
 * on a product before the owner enables it; it takes effect only once enabled.
 * Add-on families (cab, hotel) are never discovered as a trip by themselves.
 */
class ProductServiceFamilyService
{
    public const FAMILIES = [
        'air_ambulance',
        'yacht',
        'speed_boat',
        'hot_air_balloon',
        'pilgrimage',
        'private_aircraft_charter',
        'private_helicopter_charter',
        'plane_joyride',
        'helicopter_joyride',
    ];

    private ?bool $columns = null;

    private WhatsAppDeterministicRouterService $router;

    public function __construct(WhatsAppDeterministicRouterService $router)
    {
        $this->router = $router;
    }

    /** Built-in plus registered families (enabled or awaiting confirmation). */
    public static function knownFamilies(): array
    {
        return array_values(array_unique(array_merge(
            self::FAMILIES,
            array_keys((array) config('whatsapp_service_families.families', []))
        )));
    }

    public static function isKnown(string $family): bool
    {
        return in_array($family, self::knownFamilies(), true);
    }

    public static function definition(string $family): array
    {
        return (array) config('whatsapp_service_families.families.'.$family, []);
    }

    /** Built-in families are always enabled; registered ones need their flag. */
    public static function isEnabled(string $family): bool
    {
        if (in_array($family, self::FAMILIES, true)) {
            return filter_var(self::definition($family)['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN);
        }

        return self::isKnown($family) && filter_var(self::definition($family)['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    public static function isAddon(string $family): bool
    {
        return (self::definition($family)['type'] ?? 'standalone') === 'addon';
    }

    public static function requiresCustomQuote(string $family): bool
    {
        return (bool) (self::definition($family)['custom_quote'] ?? false);
    }

    /** @return string[] fields the AI collects for this family, in order */
    public static function requirements(string $family): array
    {
        return array_values((array) (self::definition($family)['requirements'] ?? []));
    }

    public function columnsAvailable(): bool
    {
        if ($this->columns === null) {
            try {
                $this->columns = Schema::hasColumn('products', 'ai_service_family')
                    && Schema::hasColumn('products', 'ai_discoverable');
            } catch (\Throwable $exception) {
                $this->columns = false;
            }
        }

        return $this->columns;
    }

    /** The columns to select with a product list used for discovery. */
    public function selectColumns(): array
    {
        return $this->columnsAvailable() ? ['ai_service_family', 'ai_discoverable'] : [];
    }

    /**
     * @param Product|object $product
     */
    public function familyOf($product): ?string
    {
        return $this->resolve($product)['family'];
    }

    /**
     * @param Product|object $product
     * @return array{family: ?string, source: string}
     *               source: excluded | data | name | none
     */
    public function resolve($product): array
    {
        $attributes = $product instanceof Product ? $product->getAttributes() : (array) $product;

        if (array_key_exists('ai_discoverable', $attributes) && $attributes['ai_discoverable'] !== null && !filter_var($attributes['ai_discoverable'], FILTER_VALIDATE_BOOLEAN)) {
            return ['family' => null, 'source' => 'excluded'];
        }

        $stored = trim((string) ($attributes['ai_service_family'] ?? ''));

        if ($stored !== '' && $this->isEnabled($stored)) {
            if ($this->isAddon($stored)) {
                return ['family' => null, 'source' => 'addon'];
            }

            return ['family' => $stored, 'source' => 'data'];
        }

        $family = $this->router->serviceFamilyOf((string) ($attributes['product'] ?? ''));

        return ['family' => $family, 'source' => $family === null ? 'none' : 'name'];
    }

    /**
     * Record a reviewed family decision. $family null clears it (back to the
     * name); $discoverable null clears the exclusion.
     */
    public function set(Product $product, ?string $family, ?bool $discoverable, string $by): Product
    {
        if (!$this->columnsAvailable()) {
            throw new \RuntimeException('The ai_service_family migration has not been applied.');
        }

        if ($family !== null && !self::isKnown($family)) {
            throw new \InvalidArgumentException('Unknown service family: '.$family);
        }

        $before = ['family' => $product->getAttribute('ai_service_family'), 'discoverable' => $product->getAttribute('ai_discoverable')];

        $product->forceFill([
            'ai_service_family' => $family,
            'ai_discoverable' => $discoverable,
            'ai_family_updated_by' => mb_substr($by, 0, 100),
            'ai_family_updated_at' => now(),
        ])->save();

        Log::info('crm.ai.product_family_set', [
            'product_id' => (string) $product->id,
            'before' => $before,
            'after' => ['family' => $family, 'discoverable' => $discoverable],
            'by' => mb_substr($by, 0, 100),
        ]);

        return $product;
    }
}
