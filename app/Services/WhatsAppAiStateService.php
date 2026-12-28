<?php

namespace App\Services;

use App\Models\Product;
use App\Models\WhatsAppConversation;
use Illuminate\Support\Facades\Schema;

class WhatsAppAiStateService
{
    public function defaults(): array
    {
        return [
            'service_family' => null,
            'product_id' => null,
            'product_name' => null,
            'product_link' => null,
            'service' => null,
            'service_url' => null,
            'website_service_product_id' => null,
            'city' => null,
            'origin' => null,
            'destination' => null,
            'date' => null,
            'departure_time' => null,
            'passengers' => null,
            'occasion' => null,
            'patient_location' => null,
            'date_or_urgency' => null,
            'budget' => null,
            'preferred_option' => null,
            'price_discussed' => null,
            'price_source' => null,
            'price_fetched_at' => null,
            'main_objection' => null,
            'unresolved_question' => null,
            'language' => null,
            'customer_type' => null,
            'recommended_products' => null,
            // The customer's choice among catalog options they were shown
            // (status selected|ambiguous), resolved by the backend only.
            'catalog_selection' => null,
            'corrections' => [],
            'conversation_stage' => 'DISCOVERY',
            'initial_booking_intent' => false,
            'initial_payment_intent' => false,
            'customer_ready_to_book' => false,
            'customer_ready_to_pay' => false,
        ];
    }

    public function get(WhatsAppConversation $conversation): array
    {
        return array_merge(
            $this->defaults(),
            is_array($conversation->ai_state) ? $conversation->ai_state : []
        );
    }

    /**
     * Fields whose change is a customer correction worth remembering, so the
     * AI does not regress to the old value and the human sees the history.
     */
    private const CORRECTABLE = [
        'service_family', 'product_name', 'city', 'origin', 'destination',
        'date', 'departure_time', 'passengers', 'occasion', 'budget', 'patient_location',
    ];

    /**
     * Values that only make sense for a given service/product/route/city.
     * When the parent changes they are cleared unless the same update
     * supplies a fresh value.
     */
    private const DEPENDENTS = [
        'service_family' => [
            'product_id', 'product_name', 'product_link', 'service', 'service_url',
            'website_service_product_id', 'preferred_option', 'price_discussed',
            'price_source', 'price_fetched_at', 'origin', 'destination',
            'patient_location', 'recommended_products', 'catalog_selection',
        ],
        'product_name' => [
            'product_id', 'product_link', 'service', 'service_url', 'website_service_product_id',
            'preferred_option', 'price_discussed', 'price_source', 'price_fetched_at',
        ],
        'city' => [
            'product_id', 'product_name', 'product_link', 'service', 'service_url',
            'website_service_product_id', 'preferred_option', 'price_discussed',
            'price_source', 'price_fetched_at', 'catalog_selection',
        ],
        'origin' => ['preferred_option', 'price_discussed', 'price_source', 'price_fetched_at'],
        'destination' => ['preferred_option', 'price_discussed', 'price_source', 'price_fetched_at'],
        'passengers' => ['preferred_option', 'price_discussed', 'price_source', 'price_fetched_at'],
    ];

    public function merge(
        WhatsAppConversation $conversation,
        array $updates
    ): array {
        $old = $this->get($conversation);
        $state = $old;

        // Persist only known memory fields: the raw AI result (reply text,
        // confidence, guard data, ...) is not customer memory and would be
        // re-sent to the model as context on every turn.
        $updates = array_intersect_key(
            $this->normalizeUpdates($updates),
            $this->defaults()
        );
        unset($updates['corrections']);

        $updates = array_filter(
            $updates,
            fn ($value) => $value !== null && !(is_string($value) && trim($value) === '')
        );

        $corrections = is_array($old['corrections'] ?? null) ? $old['corrections'] : [];
        $changed = [];

        foreach ($updates as $key => $value) {
            $previous = $old[$key] ?? null;

            if ($this->differs($previous, $value)) {
                $changed[$key] = true;

                if (
                    in_array($key, self::CORRECTABLE, true)
                    && $previous !== null
                    && $previous !== ''
                ) {
                    $corrections[] = [
                        'field' => $key,
                        'from' => is_scalar($previous) ? (string) $previous : null,
                        'to' => is_scalar($value) ? (string) $value : null,
                        'at' => now()->toIso8601String(),
                    ];
                }
            }

            $state[$key] = $value;
        }

        foreach (self::DEPENDENTS as $parent => $dependents) {
            if (!isset($changed[$parent])) {
                continue;
            }

            // A first value (nothing known before) is not a change of context,
            // except for passengers, whose option/price depend on the count.
            if (($old[$parent] ?? null) === null && $parent !== 'passengers') {
                continue;
            }

            foreach ($dependents as $dependent) {
                if (!array_key_exists($dependent, $updates)) {
                    $state[$dependent] = null;
                }
            }
        }

        $state['corrections'] = array_slice($corrections, -10);

        if (
            empty($state['product_id'])
            && !empty($state['product_name'])
        ) {
            $product = Product::query()
                ->where('product', $state['product_name'])
                ->first();

            if ($product) {
                $state['product_id'] = $product->id;
            }
        }

        if ($this->supportsAiState()) {
            $conversation->ai_state = $state;
            $conversation->save();
        }

        return $state;
    }

    /**
     * Fresh memory for a new enquiry (repeat customer re-entry). Nothing from
     * the previous enquiry is carried into the new one.
     */
    public function reset(WhatsAppConversation $conversation): array
    {
        $state = $this->defaults();

        if ($this->supportsAiState()) {
            $conversation->ai_state = $state;
        }

        return $state;
    }

    private function differs($previous, $value): bool
    {
        if (is_array($previous) || is_array($value)) {
            return json_encode($previous) !== json_encode($value);
        }

        return mb_strtolower(trim((string) $previous)) !== mb_strtolower(trim((string) $value));
    }

    private function normalizeUpdates(array $updates): array
    {
        $extracted = $updates['extracted_fields'] ?? [];

        if (is_array($extracted)) {
            $updates = array_merge($updates, $extracted);
        }

        // "N/A"-style placeholders mean the selection is still unresolved:
        // they never become a product name.
        foreach (['product', 'product_name'] as $key) {
            if (isset($updates[$key]) && is_string($updates[$key]) && self::isPlaceholder($updates[$key])) {
                unset($updates[$key]);
            }
        }

        if (!empty($updates['product']) && empty($updates['product_name'])) {
            $updates['product_name'] = $updates['product'];
        }

        // A product ID is never taken on trust from the model: only an
        // existing CRM product is kept.
        if (!empty($updates['product_id']) && !$this->productExists((string) $updates['product_id'])) {
            unset($updates['product_id']);
        }

        if (!empty($updates['guests']) && empty($updates['passengers'])) {
            $updates['passengers'] = $updates['guests'];
        }

        if (!empty($updates['service_date']) && empty($updates['date'])) {
            $updates['date'] = $updates['service_date'];
        }

        if (!empty($updates['route'])) {
            $parts = preg_split('/\s+(?:to|->)\s+/i', (string) $updates['route']);

            if (count($parts) === 2) {
                $updates['origin'] = $updates['origin'] ?? trim($parts[0]);
                $updates['destination'] = $updates['destination'] ?? trim($parts[1]);
            }
        }

        unset($updates['extracted_fields']);

        return $updates;
    }

    public static function isPlaceholder(?string $value): bool
    {
        return in_array(mb_strtolower(trim((string) $value)), ['', 'n/a', 'na', 'none', 'null', 'unknown', 'not provided', 'not available', '-'], true);
    }

    private function productExists(string $id): bool
    {
        // Product keys are UUIDs; anything else cannot be a CRM product and is
        // not sent to PostgreSQL as a uuid comparison.
        if (!\Illuminate\Support\Str::isUuid($id)) {
            return false;
        }

        try {
            return Product::query()->whereKey($id)->exists();
        } catch (\Throwable $exception) {
            return false;
        }
    }

    private function supportsAiState(): bool
    {
        return Schema::hasTable('whatsapp_conversations')
            && Schema::hasColumn('whatsapp_conversations', 'ai_state');
    }
}
