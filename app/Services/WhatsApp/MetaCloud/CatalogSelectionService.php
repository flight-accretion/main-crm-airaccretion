<?php

namespace App\Services\WhatsApp\MetaCloud;

use App\Models\MetaCatalogProduct;
use App\Models\WhatsAppAiReplyBatch;
use App\Services\MetaCatalog\CatalogEligibilityService;
use Illuminate\Support\Collection;

/**
 * Turns the AI's proposed catalog references into retailer IDs that may be
 * sent, or into nothing.
 *
 * The model can only propose references (K1...) it was given for this reply.
 * Each one is reloaded and its full eligibility checked again here, the list
 * is capped, and an identical recommendation already delivered to the same
 * conversation within the cooldown is not repeated.
 */
class CatalogSelectionService
{
    private CatalogEligibilityService $eligibility;

    public function __construct(CatalogEligibilityService $eligibility)
    {
        $this->eligibility = $eligibility;
    }

    /**
     * @param string[] $selectedRefs
     * @param array<string, string> $candidateMap
     * @return array{retailer_ids: string[], items: Collection, reason: ?string}
     */
    /**
     * Explicit customer requests to see the options again (English, Hindi,
     * Hinglish). Only these relax the resend cooldown.
     */
    private const RESEND_PATTERN = '~\\bre-?send\\b|\\b(send|share|show)\\b[^.?!\\n]{0,30}\\b(again|once more|one more time)\\b|\\b(phir|fir|dobara|dubara)\\s+(se\\s+)?(bhejo|bhej\\s+do|bhejiye|dikhao|dikha\\s+do|send\\s+karo|share\\s+karo)\\b|\\b(did\\s*n.?t|not)\\s+(get|receive|see)\\b[^.?!\\n]{0,25}\\b(options?|catalog|cards?|list)\\b|फिर\\s*से\\s*भेज|दोबारा\\s*भेज~iu';

    public static function isExplicitResendRequest(?string $text): bool
    {
        return $text !== null && trim($text) !== '' && preg_match(self::RESEND_PATTERN, $text) === 1;
    }

    /**
     * @param string[] $candidateLocations the verified locations the candidates were built for
     */
    public function resolve(array $selectedRefs, array $candidateMap, array $state, string $conversationId, ?string $customerText = null, array $candidateLocations = []): array
    {
        $none = fn (string $reason) => ['retailer_ids' => [], 'items' => collect(), 'reason' => $reason];

        if ($selectedRefs === []) {
            return $none('none_selected');
        }

        if (!$this->eligibility->sendingEnabled()) {
            return $none('sending_disabled');
        }

        $ids = [];

        foreach ($selectedRefs as $ref) {
            if (!is_string($ref) || !isset($candidateMap[$ref])) {
                // A reference the model was not given: reject the whole selection.
                return $none('unknown_reference');
            }

            $ids[] = $candidateMap[$ref];
        }

        // Before the reply's own state names a location, the verified
        // locations the candidates were built for apply.
        $locations = $this->eligibility->locations($state) ?: array_values(array_filter(array_map(fn ($l) => mb_strtolower(trim((string) $l)), $candidateLocations)));
        $loaded = MetaCatalogProduct::query()->whereIn('id', array_unique($ids))->get()->keyBy('id');
        $items = collect();

        foreach (array_unique($ids) as $id) {
            $item = $loaded->get($id);

            if (!$item || !$this->eligibility->isSendable($item, $locations)) {
                continue;
            }

            if ($items->contains(fn (MetaCatalogProduct $existing) => $existing->retailer_id === $item->retailer_id)) {
                continue;
            }

            $items->push($item);
        }

        $items = $items->take(max(1, min(CatalogMessageBuilder::MAX_PRODUCTS, (int) config('meta_whatsapp.catalog.max_items', 5))))->values();

        if ($items->isEmpty()) {
            return $none('no_eligible_item');
        }

        $retailerIds = $items->pluck('retailer_id')->map(fn ($id) => (string) $id)->all();

        if (self::isExplicitResendRequest($customerText)) {
            // The customer asked for the options again: allowed, but never the
            // same set twice within the minimum gap, and only a few times a day.
            $gap = max(1, (int) config('meta_whatsapp.catalog.explicit_resend_min_minutes', 1));
            $daily = max(1, (int) config('meta_whatsapp.catalog.explicit_resend_max_per_day', 3));

            if ($this->sameSetSends($conversationId, $retailerIds, now()->subMinutes($gap)) > 0) {
                return $none('resent_too_soon');
            }

            // A send whose provider acceptance is uncertain may have reached the
            // customer: it is never retried, even on request.
            if ($this->latestSameSetStatus($conversationId, $retailerIds, now()->subDay()) === 'uncertain') {
                return $none('previous_delivery_uncertain');
            }

            if ($this->sameSetSends($conversationId, $retailerIds, now()->subDay()) >= $daily) {
                return $none('resend_limit_reached');
            }

            return ['retailer_ids' => $retailerIds, 'items' => $items, 'reason' => null, 'resend' => true];
        }

        if ($this->recentlySent($conversationId, $retailerIds)) {
            return $none('recently_sent');
        }

        return ['retailer_ids' => $retailerIds, 'items' => $items, 'reason' => null];
    }

    /**
     * On an explicit resend request the AI did not answer with card
     * references: the last catalog set sent to this conversation (within a
     * day), as references for resolve(), which still applies eligibility, the
     * minimum gap, the daily cap and the uncertain-delivery block.
     *
     * @return array{refs: string[], map: array<string, string>}
     */
    public function lastSetForResend(string $conversationId): array
    {
        $batch = WhatsAppAiReplyBatch::query()
            ->where('conversation_id', $conversationId)
            ->where('delivery_channel', 'meta_catalog')
            ->whereIn('catalog_delivery_status', ['accepted', 'sent', 'delivered', 'read', 'uncertain'])
            ->where('send_started_at', '>=', now()->subDay())
            ->orderByDesc('send_started_at')
            ->first(['catalog_retailer_ids']);
        $retailerIds = array_values(array_filter((array) optional($batch)->catalog_retailer_ids, 'is_string'));

        if ($retailerIds === []) {
            return ['refs' => [], 'map' => []];
        }

        $items = MetaCatalogProduct::query()
            ->where('catalog_id', trim((string) config('meta_catalog.catalog_id')))
            ->whereIn('retailer_id', $retailerIds)
            ->get(['id', 'retailer_id'])
            ->keyBy('retailer_id');
        $refs = [];
        $map = [];

        foreach ($retailerIds as $index => $retailerId) {
            if (!$items->has($retailerId)) {
                // The set cannot be rebuilt exactly: nothing is resent.
                return ['refs' => [], 'map' => []];
            }

            $ref = 'R'.($index + 1);
            $refs[] = $ref;
            $map[$ref] = (string) $items->get($retailerId)->id;
        }

        return ['refs' => $refs, 'map' => $map];
    }

    private function recentlySent(string $conversationId, array $retailerIds): bool
    {
        $hours = max(0, (int) config('meta_whatsapp.catalog.resend_cooldown_hours', 24));

        return $hours > 0 && $this->sameSetSends($conversationId, $retailerIds, now()->subHours($hours)) > 0;
    }

    private function latestSameSetStatus(string $conversationId, array $retailerIds, $since): ?string
    {
        $wanted = $retailerIds;
        sort($wanted);

        $batch = WhatsAppAiReplyBatch::query()
            ->where('conversation_id', $conversationId)
            ->where('delivery_channel', 'meta_catalog')
            ->whereNotNull('catalog_delivery_status')
            ->where('send_started_at', '>=', $since)
            ->orderByDesc('send_started_at')
            ->get(['catalog_retailer_ids', 'catalog_delivery_status'])
            ->first(function (WhatsAppAiReplyBatch $batch) use ($wanted) {
                $sent = (array) $batch->catalog_retailer_ids;
                sort($sent);

                return $sent === $wanted;
            });

        return $batch ? (string) $batch->catalog_delivery_status : null;
    }

    /** Catalog messages with exactly this set that may have reached the customer since $since. */
    private function sameSetSends(string $conversationId, array $retailerIds, $since): int
    {
        $wanted = $retailerIds;
        sort($wanted);

        return WhatsAppAiReplyBatch::query()
            ->where('conversation_id', $conversationId)
            ->where('delivery_channel', 'meta_catalog')
            ->whereIn('catalog_delivery_status', ['accepted', 'sent', 'delivered', 'read', 'uncertain'])
            ->where('send_started_at', '>=', $since)
            ->get(['catalog_retailer_ids'])
            ->filter(function (WhatsAppAiReplyBatch $batch) use ($wanted) {
                $sent = (array) $batch->catalog_retailer_ids;
                sort($sent);

                return $sent === $wanted;
            })
            ->count();
    }
}
