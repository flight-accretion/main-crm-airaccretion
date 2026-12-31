<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\LeadFollowup;
use App\Models\LeadRide;
use App\Models\Product;
use App\Models\User;
use App\Models\WhatsAppConversation;
use App\Models\WhatsAppMessage;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

class WhatsAppAiRuntimeDataService
{
    private const NOT_PROVIDED = 'Not provided by CRM';

    private const STATUS_LABELS = [
        0 => 'Initiated',
        1 => 'Active',
        2 => 'Cancelled',
        3 => 'Full Payment Received',
        4 => 'Partial Payment Received',
        5 => 'Confirm/Complete',
        6 => 'Pending',
        7 => 'Reschedule',
        8 => 'Approved',
        9 => 'Rejected',
    ];

  public function __construct(
    private WhatsAppAiPricingSheetService $pricingSheet,

    private WebsiteCatalogAiNotesService $websiteAiNotes,
    private WebsiteCatalogDataService $websiteCatalog,
    private WhatsAppAiStateService $aiState,
    private WhatsAppRequiredFieldsService $requiredFields,
    private WhatsAppCrossSellService $crossSell
) {
}

    /** Structured Website Catalog response of the last build() (guard grounding). */
    private array $lastWebsiteCatalogData = ['status' => 'not_built', 'catalog' => [], 'similar_services' => []];

    public function lastWebsiteCatalogData(): array
    {
        return $this->lastWebsiteCatalogData;
    }

    public function build(
        WhatsAppConversation $conversation,
        Collection $messages,
        Collection $products,
        ?Collection $contextMessages = null
    ): array {
        $currentIst = now('Asia/Kolkata');
        $contact = $this->loadedRelation($conversation, 'contact');
        $lead = $this->loadedRelation($conversation, 'lead');
        $assignedUser =
            $this->loadedRelation($conversation, 'assignedUser')
            ?: $this->loadedRelation($lead, 'representative');
        $client = $this->loadedRelation($lead, 'client');
        $followup = $this->latestFollowup($lead);
        $ride = $this->latestRide($lead);
        $customerName = $this->firstNonEmpty([
            optional($contact)->name,
            optional($client)->name,
        ]);
        $customerNumber = $this->firstNonEmpty([
            optional($contact)->normalized_phone,
            optional($contact)->raw_phone,
            optional($client)->contact_number,
        ]);
        $previousService = $this->previousService($lead, $products);
        $cityOrRoute = $this->cityOrRoute($ride);
    //     $websiteProductAiNotes =
    // $this->websiteProductAiNotes(
    //     $lead,
    //     $products
    // );
        $lastBookingDate = $this->lastBookingDate(
            $lead,
            $followup,
            $ride
        );
        $leadState = $this->leadState(
            $customerName,
            $customerNumber,
            $previousService,
            $cityOrRoute,
            $lastBookingDate,
            $lead,
            $followup
        );
        
        $state = $this->aiState->get($conversation);

        $currentCustomerMessage =
            $this->currentCustomerMessage($messages);

        $knowledgeState = array_merge(
            $state,
            [
                'current_customer_message' =>
                    $currentCustomerMessage !== self::NOT_PROVIDED
                        ? $currentCustomerMessage
                        : null,
            ]
        );

        $websiteProductAiNotes =
            $this->websiteProductAiNotes(
                $lead,
                $products,
                $knowledgeState + ['earlier_service_message' => $this->earlierServiceMessage($contextMessages, $messages)]
            );

        $websiteCatalogData =
            $this->websiteCatalog->forProducts(
                $products,
                $knowledgeState
            );
        $this->lastWebsiteCatalogData = is_array($websiteCatalogData)
            ? $websiteCatalogData
            : ['status' => 'unavailable', 'catalog' => [], 'similar_services' => []];

        $aiMissingFields =
            $this->requiredFields->missing($state);
        $missingFields =
            !empty($state['service_family'])
                ? json_encode(
                    $aiMissingFields,
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                )
                : $this->missingFields($leadState);
        $recommendedAlternatives =
            $this->crossSell->recommendations($state);
        $valueComparison =
            data_get($recommendedAlternatives, '0.comparison')
            ?: [
                'comparison_available' => false,
            ];

        $runtime = [
            'CRM_CONVERSATION_OWNER' =>
                $conversation->conversation_owner ?: 'AI',
            'CRM_CURRENT_DATETIME_IST' =>
                $currentIst->format('d-M-Y h:i A') . ' IST',
            'CRM_CURRENT_DATE_IST' =>
                $currentIst->format('d-M-Y'),
            'CRM_CURRENT_TIME_IST' =>
                $currentIst->format('h:i A') . ' IST',
            // Data minimisation: the phone number is not needed for selling.
            'CRM_CUSTOMER_NUMBER' =>
                \App\Services\WhatsApp\WhatsAppAiPrivacyRedactor::WITHHELD,
            'CRM_CUSTOMER_NAME' =>
                $customerName ?: self::NOT_PROVIDED,
            'CRM_LEAD_STATUS' =>
                $this->leadStatus($followup),
            'CRM_PREVIOUS_SERVICE' =>
                $previousService ?: self::NOT_PROVIDED,
            'CRM_LAST_BOOKING_DATE' =>
                $lastBookingDate ?: self::NOT_PROVIDED,
            'CRM_LEAD_STATE' =>
                json_encode($leadState, JSON_UNESCAPED_SLASHES),
            'CRM_AI_STATE' =>
                json_encode(
                    $this->stateForPrompt($state),
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                ),
            'CRM_REQUIRED_FIELDS' =>
                json_encode(
                    $this->requiredFields->required(
                        $state['service_family'] ?? null
                    ),
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                ),
            'CRM_MISSING_FIELDS' =>
                $missingFields,
            'CRM_NOTES' =>
                $this->notes($lead, $followup),
            'CRM_ASSIGNED_AGENT_NAME' =>
                optional($assignedUser)->name ?: self::NOT_PROVIDED,
            'CRM_ASSIGNED_AGENT_NUMBER' =>
                $this->agentNumber($assignedUser),
            'CRM_ACTIVE_PRODUCTS' =>
                $this->activeProducts($products),
            'CRM_SERVICE_DATA' =>
                $this->serviceData($products),
            'CRM_LIVE_PRODUCT_DATA' =>
                json_encode(
                    $this->liveProductData($state, $products),
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                ),
            'CRM_RECOMMENDED_ALTERNATIVES' =>
                json_encode(
                    $recommendedAlternatives,
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                ),
            'CRM_WEBSITE_CATALOG_DATA' =>
                json_encode(
                    $websiteCatalogData['catalog'] ?? [],
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                ),
            'CRM_WEBSITE_SIMILAR_SERVICES' =>
                json_encode(
                    $websiteCatalogData['similar_services'] ?? [],
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                ),
            'CRM_VALUE_COMPARISON' =>
                json_encode(
                    $valueComparison,
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                ),
            'CRM_WEBSITE_DATA_ERROR' =>
                ($websiteCatalogData['status'] ?? '') === 'ok'
                    ? 'NO'
                    : (string) ($websiteCatalogData['status'] ?? 'unavailable'),
                'CRM_WEBSITE_AI_NOTES' =>
             $websiteProductAiNotes,
            'CRM_SERVICE_LOCATIONS' =>
                $this->serviceLocations($cityOrRoute),
           'CRM_PRICING_DATA' =>
    self::NOT_PROVIDED,
            'CRM_AVAILABILITY_DATA' =>
                $this->configuredString('availability_data'),
            'CRM_PRODUCT_LINK' =>
                $this->productLink($previousService),
            'CRM_APPROVED_SELLING_FACTS' =>
                $this->configuredList('approved_selling_facts'),
            'CRM_CONVERSATION_HISTORY' =>
                $this->messageLines($contextMessages ?: collect()),
            'CRM_CURRENT_CUSTOMER_MESSAGE' =>
                \App\Services\WhatsApp\WhatsAppAiPrivacyRedactor::redact($currentCustomerMessage),
        ];

        return array_map(
            fn ($value) => trim((string) $value) !== ''
                ? (string) $value
                : self::NOT_PROVIDED,
            $runtime
        );
    }

    private function loadedRelation($model, string $relation)
    {
        if (!$model || !method_exists($model, 'relationLoaded')) {
            return null;
        }

        return $model->relationLoaded($relation)
            ? $model->getRelation($relation)
            : null;
    }

    private function liveProductData(
        array $state,
        Collection $products
    ): array {
        $productId = $state['product_id'] ?? null;
        $productName = $this->normalize($state['product_name'] ?? null);

        return $products
            ->filter(function (Product $product) use ($productId, $productName) {
                if ($productId && (string) $product->id === (string) $productId) {
                    return true;
                }

                if ($productName === '') {
                    return false;
                }

                return str_contains(
                    $this->normalize($product->product),
                    $productName
                );
            })
            ->take(3)
            ->map(fn (Product $product) => [
                'product_id' => $product->id,
                'service_type_id' => $product->website_service_type_id,
                'name' => $product->product,
            ])
            ->values()
            ->all();
    }

    private function firstNonEmpty(array $values): ?string
    {
        foreach ($values as $value) {
            $value = trim((string) $value);

            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }

    private function normalize($value): string
    {
        $value = strtolower(trim((string) $value));

        if ($value === '') {
            return '';
        }

        return trim(
            preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9]+/', ' ', $value) ?: '') ?: ''
        );
    }

    private function latestFollowup(?Lead $lead): ?LeadFollowup
    {
        if (!$lead) {
            return null;
        }

        $followups = $this->loadedRelation($lead, 'leadFollowups');

        if ($followups instanceof Collection && $followups->isNotEmpty()) {
            return $followups
                ->sortByDesc(fn ($followup) =>
                    $this->dateSortValue(
                        $followup->created_at
                            ?: $followup->next_followup_date
                    )
                )
                ->first();
        }

        if (!$lead->exists) {
            return null;
        }

        try {
            return $lead->leadFollowups()
                ->orderByDesc('created_at')
                ->first();
        } catch (\Throwable $exception) {
            return null;
        }
    }

    private function latestRide(?Lead $lead): ?LeadRide
    {
        if (!$lead) {
            return null;
        }

        $rides = $this->loadedRelation($lead, 'rideSegments');

        if ($rides instanceof Collection && $rides->isNotEmpty()) {
            return $rides
                ->sortByDesc(fn ($ride) =>
                    $this->dateSortValue($ride->from_date)
                )
                ->first();
        }

        if (!$lead->exists) {
            return null;
        }

        try {
            return $lead->rideSegments()
                ->orderByDesc('from_date')
                ->first();
        } catch (\Throwable $exception) {
            return null;
        }
    }

    private function previousService(
        ?Lead $lead,
        Collection $products
    ): ?string {
        if (!$lead) {
            return null;
        }

        $ids = $lead->product_ids_array;

        if (empty($ids)) {
            return null;
        }

        $names = $products
            ->filter(fn ($product) => in_array(
                (string) $product->id,
                array_map('strval', $ids),
                true
            ))
            ->pluck('product')
            ->filter()
            ->values();

        return $names->isNotEmpty()
            ? $names->implode(', ')
            : null;
    }

    private function cityOrRoute(?LeadRide $ride): ?string
    {
        if (!$ride) {
            return null;
        }

        $from = trim((string) $ride->from_place);
        $to = trim((string) $ride->to_place);

        if ($from !== '' && $to !== '') {
            return $from . ' to ' . $to;
        }

        return $from !== '' ? $from : ($to !== '' ? $to : null);
    }

    private function lastBookingDate(
        ?Lead $lead,
        ?LeadFollowup $followup,
        ?LeadRide $ride
    ): ?string {
        foreach ([
            optional($ride)->from_date,
            optional($followup)->paid_date,
            optional($followup)->next_followup_date,
            optional($followup)->created_at,
            optional($lead)->created_at,
        ] as $date) {
            $formatted = $this->formatDate($date);

            if ($formatted) {
                return $formatted;
            }
        }

        return null;
    }

    private function formatDate($date): ?string
    {
        if (!$date) {
            return null;
        }

        try {
            return ($date instanceof Carbon ? $date : Carbon::parse($date))
                ->setTimezone('Asia/Kolkata')
                ->format('d-M-Y');
        } catch (\Throwable $exception) {
            return null;
        }
    }

    private function dateSortValue($date): int
    {
        if (!$date) {
            return 0;
        }

        try {
            return ($date instanceof Carbon ? $date : Carbon::parse($date))
                ->timestamp;
        } catch (\Throwable $exception) {
            return 0;
        }
    }

    private function leadStatus(?LeadFollowup $followup): string
    {
        if (!$followup) {
            return self::NOT_PROVIDED;
        }

        return self::STATUS_LABELS[(int) $followup->status]
            ?? 'Unknown';
    }

    private function leadState(
        ?string $customerName,
        ?string $customerNumber,
        ?string $previousService,
        ?string $cityOrRoute,
        ?string $lastBookingDate,
        ?Lead $lead,
        ?LeadFollowup $followup
    ): array {
        return [
            'customer_name' => $customerName,
            'product' => $previousService,
            'city_or_route' => $cityOrRoute,
            'date' => $lastBookingDate,
            'guests' => $lead ? $lead->number_of_passengers : null,
            'occasion' => $lead ? $lead->occasion : null,
            'lead_status' => $this->leadStatus($followup),
        ];
    }

    private function missingFields(array $leadState): string
    {
        $required = [
            'customer_name',
            'product',
            'city_or_route',
            'date',
            'guests',
        ];

        $missing = [];

        foreach ($required as $field) {
            if (
                !isset($leadState[$field])
                || trim((string) $leadState[$field]) === ''
            ) {
                $missing[] = $field;
            }
        }

        return empty($missing) ? 'none' : implode(', ', $missing);
    }

    private function notes(
        ?Lead $lead,
        ?LeadFollowup $followup
    ): string {
        $notes = array_filter([
            trim((string) optional($lead)->description),
            trim((string) optional($followup)->followup_note),
        ]);

        return empty($notes)
            ? self::NOT_PROVIDED
            : \App\Services\WhatsApp\WhatsAppAiPrivacyRedactor::redact(implode(' | ', $notes));
    }

    private function agentNumber(?User $user): string
    {
        return trim((string) optional($user)->contact_number)
            ?: self::NOT_PROVIDED;
    }

    private function activeProducts(Collection $products): string
    {
        $names = $products
            ->pluck('product')
            ->filter()
            ->values();

        return $names->isEmpty()
            ? self::NOT_PROVIDED
            : $names->implode(PHP_EOL);
    }

    private function serviceData(Collection $products): string
    {
        if ($products->isEmpty()) {
            return self::NOT_PROVIDED;
        }

        return $products
            ->map(function (Product $product) {
                $parts = [
                    $product->product,
                ];

                if (trim((string) $product->id) !== '') {
                    $parts[] = 'id: ' . $product->id;
                }

                if ((bool) $product->is_private) {
                    $parts[] = 'private';
                }

                if ((bool) $product->is_airambulance) {
                    $parts[] = 'medical';
                }

                return implode(' | ', array_filter($parts));
            })
            ->filter()
            ->values()
            ->implode(PHP_EOL);
    }

   
    private function websiteProductAiNotes(
        ?Lead $lead,
        Collection $products,
        array $state = []
    ): string {
    // Resolve knowledge from the current conversation,
    // including customers who do not yet have a CRM lead.
    $selectedProducts =
        $this->websiteCatalog->resolveProducts(
            $products,
            $state
        );

    // Preserve existing lead-based knowledge as a fallback
    // when the current conversation has no resolved product.
    if ($selectedProducts->isEmpty() && $lead) {
        $productIds = array_map(
            'strval',
            $lead->product_ids_array ?? []
        );

        $selectedProducts = $products
            ->filter(function (Product $product) use ($productIds) {
                return in_array(
                    (string) $product->id,
                    $productIds,
                    true
                ) && (int) (
                    $product->website_service_type_id ?? 0
                ) > 0;
            })
            ->values();
    }

    // Verified Drive knowledge: needs ai_knowledge.retrieval.enabled and
    // ai_knowledge.drive.consumption_enabled (both off by default).
    // Disabled: this block is skipped and the output is exactly as before.
    $retrieval = null;

    if (
        filter_var(config('ai_knowledge.retrieval.enabled', false), FILTER_VALIDATE_BOOLEAN)
        && filter_var(config('ai_knowledge.drive.consumption_enabled', false), FILTER_VALIDATE_BOOLEAN)
    ) {
        $selector = app(\App\Services\Knowledge\KnowledgeProductSelector::class);
        [$knowledgeProducts, $retrievalState] = $selector
            ->select($products, $state, $selectedProducts, array_map('strval', $lead ? ($lead->product_ids_array ?? []) : []));
        $retrieval = app(\App\Services\Knowledge\KnowledgeRetrievalService::class)
            ->retrieve($knowledgeProducts, $retrievalState);

        // Where the service operates: Pan India, or the places on record when no
        // product knowledge fits this enquiry.
        $productKnowledge = collect($retrieval['items'])->contains('mapping_status', \App\Models\AiKnowledgeItem::MAPPING_MAPPED);

        if ($selectedProducts->isEmpty() && ($note = $selector->locationNote($products, $state, $productKnowledge, collect($retrieval['items'])->contains(fn ($item) => $item['places'] !== []))) !== null) {
            $retrieval['text'] = trim(($retrieval['text'] ?? '').PHP_EOL.PHP_EOL.$note);
        }
    }

    if ($selectedProducts->isEmpty()) {
        return $retrieval['text'] ?? self::NOT_PROVIDED;
    }


    $blocks = [];

    if (!empty($retrieval['text'])) {
        $blocks[] = $retrieval['text'];
    }


    /*
    |--------------------------------------------------------------------------
    | Fetch Website AI Notes
    |--------------------------------------------------------------------------
    |
    | Only mapped Products cause Website API calls.
    |
    */

    foreach (
        $selectedProducts
        as $product
    ) {

        $websiteServiceTypeId =
            (int) (
                $product->website_service_type_id
                ?? 0
            );


        if ($websiteServiceTypeId <= 0) {
            continue;
        }


        // Prefer published, validated knowledge (last valid version survives a
        // website outage); fall back to the live website API as before.
        $published = $this->publishedKnowledgeLocations($product);

        $result = $published !== null
            ? ['status' => 'ok', 'locations' => $published]
            : $this->websiteAiNotes->forProduct($product);


        if (
            ($result['status'] ?? '')
            !== 'ok'
        ) {
            continue;
        }


        foreach (
            $result['locations'] ?? []
            as $location
        ) {

            // Precedence: fresh Drive knowledge for this service type and
            // location replaces the Website API note (only when retrieval ran).
            if (
                $retrieval !== null
                && !empty($location['location_id'])
                && in_array(
                    $websiteServiceTypeId . ':' . (int) $location['location_id'],
                    $retrieval['covered_locations'],
                    true
                )
            ) {
                continue;
            }

            $note =
                trim(
                    (string) (
                        $location['ai_note']
                        ?? ''
                    )
                );


            if ($note === '') {
                continue;
            }


            $locationName =
                trim(
                    (string) (
                        $location['name']
                        ?? ''
                    )
                );


            $city =
                trim(
                    (string) (
                        $location['city']
                        ?? ''
                    )
                );


            $lines = [
                'Product: '
                    . $product->product,
            ];


            if ($city !== '') {
                $lines[] =
                    'City: '
                    . $city;
            }


            if ($locationName !== '') {
                $lines[] =
                    'Location: '
                    . $locationName;
            }


            $lines[] =
                'AI Note: '
                . $note;


            $blocks[] =
                implode(
                    PHP_EOL,
                    $lines
                );
        }
    }


    /*
    |--------------------------------------------------------------------------
    | No Website knowledge available
    |--------------------------------------------------------------------------
    */

    if (empty($blocks)) {
        return self::NOT_PROVIDED;
    }


    return implode(
        PHP_EOL
        . PHP_EOL,
        $blocks
    );
}

    /**
     * Published website knowledge for a product, or null when none is
     * available or it is older than whatcrm.ai_knowledge_max_age_hours
     * (stale knowledge is never presented as current).
     */
    private function publishedKnowledgeLocations(Product $product): ?array
    {
        // Runtime control, independent of the daily sync: when consumption is
        // disabled, published knowledge is ignored and the existing live
        // Website API notes are used (history is kept for rollback).
        if (!filter_var(config('whatcrm.ai_knowledge_consumption_enabled', true), FILTER_VALIDATE_BOOLEAN)) {
            return null;
        }

        try {
            if (!Schema::hasTable('ai_knowledge_items')) {
                return null;
            }

            $items = \App\Models\AiKnowledgeItem::query()
                ->where('product_id', $product->id)
                ->where('knowledge_type', 'location')
                ->published()
                ->where(
                    'verified_at',
                    '>=',
                    now()->subHours(max(1, (int) config('whatcrm.ai_knowledge_max_age_hours', 72)))
                )
                ->orderBy('city')
                ->orderBy('title')
                ->limit(20)
                ->get(['city', 'content', 'metadata', 'website_location_id']);
        } catch (\Throwable $exception) {
            return null;
        }

        if ($items->isEmpty()) {
            return null;
        }

        return $items->map(fn ($item) => [
            'name' => (string) data_get($item->metadata, 'location_name', ''),
            'city' => (string) ($item->city ?? ''),
            'ai_note' => (string) $item->content,
            'location_id' => $item->website_location_id,
        ])->all();
    }

    private function serviceLocations(?string $cityOrRoute): string
    {
        return $cityOrRoute ?: self::NOT_PROVIDED;
    }

    private function configuredString(string $key): string
    {
        $value = config('whatcrm.' . $key);

        if (is_array($value)) {
            return empty($value)
                ? self::NOT_PROVIDED
                : json_encode($value, JSON_UNESCAPED_SLASHES);
        }

        return trim((string) $value) !== ''
            ? trim((string) $value)
            : self::NOT_PROVIDED;
    }

    private function configuredList(string $key): string
    {
        $value = config('whatcrm.' . $key, []);

        if (is_array($value)) {
            return empty($value)
                ? self::NOT_PROVIDED
                : implode(PHP_EOL, array_filter($value));
        }

        return trim((string) $value) !== ''
            ? trim((string) $value)
            : self::NOT_PROVIDED;
    }

    private function productLink(?string $previousService): string
    {
        if (!$previousService) {
            return self::NOT_PROVIDED;
        }

        $links = config('whatcrm.product_links', []);

        if (!is_array($links) || empty($links)) {
            return self::NOT_PROVIDED;
        }

        return trim((string) ($links[$previousService] ?? ''))
            ?: self::NOT_PROVIDED;
    }

    private function messageLines(Collection $messages): string
    {
        if ($messages->isEmpty()) {
            return self::NOT_PROVIDED;
        }

        return $messages
            ->map(function (WhatsAppMessage $message) {
                $date = $message->message_at
                    ? $message->message_at
                        ->setTimezone('Asia/Kolkata')
                        ->format('d-M-Y h:i A')
                    : '-';

                return sprintf(
                    '[%s] %s: %s',
                    $date,
                    strtoupper((string) $message->direction),
                    trim((string) $message->body) !== ''
                        ? \App\Services\WhatsApp\WhatsAppAiPrivacyRedactor::redact(trim((string) $message->body))
                        : '[' . ($message->message_type ?: 'message') . ']'
                );
            })
            ->implode(PHP_EOL);
    }

    /** The customer's latest earlier message that names a service, for follow-up questions. */
    private function earlierServiceMessage(?Collection $contextMessages, Collection $messages): ?string
    {
        $rules = app(\App\Services\Knowledge\KnowledgePageRules::class);
        $current = $messages->pluck('id')->filter()->all();
        $earlier = ($contextMessages ?: collect())->last(fn ($message) => (string) $message->direction === 'incoming'
            && !in_array($message->id, $current, true)
            && $rules->servicesIn((string) $message->body) !== []);

        return $earlier ? trim((string) $earlier->body) : null;
    }

    private function currentCustomerMessage(Collection $messages): string
    {
        if ($messages->isEmpty()) {
            return self::NOT_PROVIDED;
        }

        return $messages
            ->map(fn ($message) => trim((string) $message->body))
            ->filter()
            ->values()
            ->implode(PHP_EOL) ?: self::NOT_PROVIDED;
    }

    /**
     * The AI state as the model sees it: catalog retailer IDs stay backend-only.
     */
    private function stateForPrompt(array $state): array
    {
        if (is_array($state['catalog_selection'] ?? null)) {
            unset($state['catalog_selection']['retailer_id'], $state['catalog_selection']['crm_product_id']);
        }

        return $state;
    }
}
