<?php

namespace App\Services\Knowledge;

use App\Models\AiKnowledgeItem;
use App\Models\AiKnowledgeRevision;
use App\Models\AiKnowledgeSource;
use App\Models\MetaCatalogProduct;
use App\Models\Product;
use App\Models\User;
use App\Services\WhatsApp\ProductServiceFamilyService;
use App\Services\WhatsAppDeterministicRouterService;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reviewed "this website page describes this CRM product" decisions, and the
 * grouped report of pages that still need one.
 *
 * A decision is an ai_knowledge_items row of type page_mapping under one CRM
 * source, so it has a reviewer, a note, a version and revisions like every
 * other knowledge decision. It is never active, never customer-facing and not
 * part of the Drive scope. KnowledgeProductResolver reads it for that exact
 * page; every item still passes the normal validation, city, service and
 * review rules. Nothing is mapped from a suggestion.
 */
class KnowledgePageMappingService
{
    public const TYPE = 'page_mapping';

    private const SOURCE_KEY = 'crm_page_mapping';

    /** Service words shared by many pages: a match on these alone proves nothing. */
    public const GENERIC_WORDS = ['helicopter', 'plane', 'ride', 'joyride', 'joy', 'tour', 'private', 'yacht', 'charter', 'sightseeing', 'india', 'package', 'yatra', 'ambulance', 'boat', 'sail', 'motor'];

    private const STOPWORDS = ['in', 'by', 'the', 'to', 'and', 'of', 'for', 'a', 'php', 'www', 'https', 'http', 'com', 'accretionaviation', 'service', 'services'];

    private DriveKnowledgeSyncService $sync;

    private KnowledgeProductResolver $resolver;

    private WhatsAppDeterministicRouterService $router;

    private ProductServiceFamilyService $families;

    public function __construct(DriveKnowledgeSyncService $sync, KnowledgeProductResolver $resolver, WhatsAppDeterministicRouterService $router, ProductServiceFamilyService $families)
    {
        $this->sync = $sync;
        $this->resolver = $resolver;
        $this->router = $router;
        $this->families = $families;
    }

    public static function key(string $canonicalUrl): string
    {
        return self::TYPE.':'.hash('sha256', $canonicalUrl);
    }

    /**
     * Confirm (or change) the product of one page and remap its stored items.
     *
     * @param array<int, string> $cities places the page is valid for
     * @return array counts of the remapped items
     */
    public function confirm(string $url, string $productId, array $cities, User $reviewer, ?string $note, int $expectedVersion): array
    {
        $page = $this->importedPage($url);
        $product = Product::query()->whereKey($productId)->where('status', 1)->first();

        if (!$product) {
            throw new DomainException('Choose an active CRM product.');
        }

        $cities = array_values(array_unique(array_filter(array_map(fn ($city) => mb_substr(KnowledgeProductResolver::place($city), 0, 100), $cities))));
        $catalog = $this->resolver->catalogProductIds($page);

        if ($catalog !== [] && $catalog !== [(string) $product->id]) {
            throw new DomainException('The Meta Catalog links this exact page to another CRM product. Correct the catalog mapping first.');
        }

        return $this->record($page, $expectedVersion, $reviewer, $note, [
            'product_id' => (string) $product->id,
            'approval_status' => AiKnowledgeItem::STATUS_APPROVED,
            'approved_at' => now(),
            'mapping_status' => AiKnowledgeItem::MAPPING_MAPPED,
            'content' => (string) $product->product,
            'metadata' => ['cities' => $cities],
        ], 'page_mapping_confirmed');
    }

    /** Withdraw a decision: its items lose the mapping and are unpublished. */
    public function withdraw(string $url, User $reviewer, string $note, int $expectedVersion): array
    {
        if (trim($note) === '') {
            throw new DomainException('A note is required to withdraw a page mapping.');
        }

        $page = WebsiteUrl::canonical($url);

        if ($page === null || !AiKnowledgeItem::query()->where('item_key', self::key($page))->where('approval_status', AiKnowledgeItem::STATUS_APPROVED)->exists()) {
            throw new DomainException('This page has no confirmed mapping.');
        }

        return $this->record($page, $expectedVersion, $reviewer, $note, [
            'approval_status' => AiKnowledgeItem::STATUS_RETIRED,
            'approved_at' => null,
        ], 'page_mapping_withdrawn');
    }

    private function record(string $page, int $expectedVersion, User $reviewer, ?string $note, array $attributes, string $reason): array
    {
        return DB::transaction(function () use ($page, $expectedVersion, $reviewer, $note, $attributes, $reason) {
            $source = AiKnowledgeSource::query()->firstOrCreate(['source_key' => self::SOURCE_KEY], [
                'source_type' => 'crm_review', 'name' => 'Reviewed website page mappings', 'is_active' => true, 'sync_status' => 'success',
            ]);
            // One decision at a time, also for a page without a row to lock yet.
            $source = AiKnowledgeSource::query()->whereKey($source->id)->lockForUpdate()->firstOrFail();

            if ($source->provider !== 'crm_review') {
                $source->forceFill(['provider' => 'crm_review', 'document_kind' => self::TYPE])->save();
            }

            $decision = AiKnowledgeItem::query()->where('item_key', self::key($page))->lockForUpdate()->first();

            if ((int) optional($decision)->version !== $expectedVersion) {
                throw new DomainException('This page changed since you opened it. Reload and review again.');
            }

            $note = trim((string) $note) !== '' ? mb_substr(trim((string) $note), 0, 2000) : null;
            $decision = $decision ?? new AiKnowledgeItem();
            $decision->forceFill(array_merge([
                'source_id' => $source->id, 'item_key' => self::key($page), 'knowledge_type' => self::TYPE,
                'title' => mb_substr((string) parse_url($page, PHP_URL_PATH), 0, 255) ?: '/', 'source_url' => $page, 'language' => 'und',
            ], $attributes, [
                'is_active' => false, 'version' => $expectedVersion + 1,
                'reviewed_by' => $reviewer->id, 'reviewed_at' => now(), 'review_note' => $note,
            ]));
            $decision->content_hash = hash('sha256', json_encode([$page, $decision->product_id, $decision->metadata, $decision->approval_status]));
            $decision->save();

            AiKnowledgeRevision::create([
                'knowledge_item_id' => $decision->id,
                'version' => $decision->version,
                'snapshot' => [
                    'approval_status' => $decision->approval_status, 'product_id' => $decision->product_id,
                    'cities' => data_get($decision->metadata, 'cities', []), 'reviewed_by' => $reviewer->id, 'review_note' => $note,
                ],
                'change_reason' => $reason,
            ]);

            return $this->sync->remapStored($page);
        }, 3);
    }

    private function importedPage(string $url): string
    {
        $page = WebsiteUrl::canonical($url);

        if ($page === null || !$this->driveItems()->whereIn('source_url', DriveKnowledgeSyncService::storedUrls($page))->exists()) {
            throw new DomainException('No imported knowledge belongs to this page.');
        }

        return $page;
    }

    private function driveItems()
    {
        return AiKnowledgeItem::query()->whereHas('source', fn ($query) => $query
            ->where('provider', AiKnowledgeSource::PROVIDER_GOOGLE_DRIVE)->where('document_kind', 'knowledge'));
    }

    /** Pending service/product facts without a verified product. */
    public function pendingItems()
    {
        return $this->driveItems()
            ->whereIn('knowledge_type', ['service', 'product'])
            ->whereIn('approval_status', [AiKnowledgeItem::STATUS_PENDING_MAPPING, AiKnowledgeItem::STATUS_PENDING_REVIEW])
            ->whereNotIn('mapping_status', [AiKnowledgeItem::MAPPING_MAPPED, AiKnowledgeItem::MAPPING_GLOBAL]);
    }

    /** Canonical pages with pending items, most items first. */
    public function pendingPageUrls(?string $search = null): Collection
    {
        return $this->pendingItems()->selectRaw('source_url, count(*) as total')->groupBy('source_url')->pluck('total', 'source_url')
            ->map(fn ($total, $url) => ['url' => WebsiteUrl::canonical($url) ?? (string) $url, 'total' => (int) $total])
            ->filter(fn ($row) => $search === null || str_contains(mb_strtolower($row['url']), mb_strtolower($search)))
            ->groupBy('url')->map(fn ($rows) => $rows->sum('total'))
            ->sortKeys()->sortDesc()->keys();
    }

    public function confirmedPages()
    {
        return AiKnowledgeItem::query()->with('product')->where('knowledge_type', self::TYPE)->where('approval_status', AiKnowledgeItem::STATUS_APPROVED);
    }

    /** Version of the page's decision row (0 when it never had one). */
    public function versions(array $urls): array
    {
        $versions = AiKnowledgeItem::query()->whereIn('item_key', array_map([self::class, 'key'], $urls))->pluck('version', 'item_key');

        return collect($urls)->mapWithKeys(fn ($url) => [$url => (int) ($versions[self::key($url)] ?? 0)])->all();
    }

    /**
     * Pending service/product facts, one row per source page (read-only).
     * "ready_on_reprocess" is what the resolver already verifies today; every
     * other page only gets suggestions.
     *
     * @param array<int, string>|null $urls only these canonical pages
     */
    public function pendingPages(?array $urls = null): array
    {
        $products = Product::query()->where('status', 1)->orderBy('product')->get();
        $pages = [];

        $this->pendingItems()
            ->when($urls !== null, fn ($query) => $query->whereIn('source_url', collect($urls)->flatMap(fn ($url) => DriveKnowledgeSyncService::storedUrls($url))->all()))
            ->orderBy('source_url')->orderBy('id')
            ->get(['id', 'source_url', 'title', 'city', 'knowledge_type', 'approval_status', 'mapping_status', 'metadata'])
            ->each(function (AiKnowledgeItem $item) use (&$pages) {
                $url = WebsiteUrl::canonical($item->source_url) ?? (string) $item->source_url;
                $suppliedIds = DriveKnowledgeSyncService::needsDocument($item);
                $mapping = $suppliedIds
                    ? ['mapping_status' => AiKnowledgeItem::MAPPING_UNMAPPED, 'notes' => (array) data_get($item->metadata, 'mapping_notes', [])]
                    : $this->resolver->resolve([
                        'knowledge_type' => $item->knowledge_type,
                        'source_url' => $item->source_url,
                        'city' => DriveKnowledgeSyncService::statedCity($item),
                        'metadata' => (array) $item->metadata,
                    ], (string) $item->source_url);
                $pages[$url]['results'][] = $mapping['mapping_status'];
                $pages[$url]['notes'] = array_merge($pages[$url]['notes'] ?? [], $mapping['notes']);
                $pages[$url]['policy_review'] = ($pages[$url]['policy_review'] ?? 0) + ($item->approval_status === AiKnowledgeItem::STATUS_PENDING_REVIEW ? 1 : 0);
                $pages[$url]['cities'][] = trim((string) $item->city);
                $pages[$url]['services'][] = trim((string) data_get($item->metadata, 'service_name'));
                $pages[$url]['titles'][] = (string) $item->title;
            });

        $unique = fn (array $values) => array_values(array_unique(array_filter($values)));
        $rows = [];

        foreach ($pages as $url => $page) {
            $results = array_count_values($page['results']);
            $ready = $results[AiKnowledgeItem::MAPPING_MAPPED] ?? 0;
            $rejected = ($results[AiKnowledgeItem::MAPPING_CONFLICT] ?? 0) + ($results[AiKnowledgeItem::MAPPING_AMBIGUOUS] ?? 0);
            $row = [
                'url' => $url,
                'status' => match (true) {
                    $ready === count($page['results']) => 'ready_on_reprocess',
                    $rejected > 0 => 'conflict_or_ambiguous',
                    $ready > 0 => 'partly_ready',
                    default => 'needs_owner_decision',
                },
                'pending_items' => count($page['results']),
                'ready_items' => $ready,
                'policy_review_items' => $page['policy_review'],
                'cities' => $unique($page['cities']),
                'services' => array_slice($unique($page['services']), 0, 8),
                'sample_titles' => array_slice($unique($page['titles']), 0, 3),
                // Verified places repeat the page's product; only reasons are useful here.
                'notes' => array_values(array_filter($unique($page['notes']), fn ($note) => !str_starts_with($note, 'city:'))),
                'suggestions' => [],
            ];

            if ($row['status'] !== 'ready_on_reprocess') {
                $row['suggestions'] = $this->suggestions($row, $products);
            }

            $rows[] = $row;
        }

        usort($rows, fn ($a, $b) => [$a['status'], $b['pending_items'], $a['url']] <=> [$b['status'], $a['pending_items'], $b['url']]);

        return $rows;
    }

    /**
     * Strongest first: the owner-approved URL folder, then distinctive words
     * of the page address, then the same service family in the same city.
     */
    private function suggestions(array $page, Collection $products): array
    {
        $segments = array_values(array_filter(explode('/', (string) parse_url($page['url'], PHP_URL_PATH))));
        $slug = preg_replace('/\.php$/i', '', (string) end($segments));
        $folder = preg_replace('/\.php$/i', '', (string) ($segments[0] ?? ''));
        $rule = config('meta_catalog.retailer_overrides.'.$slug) ?: config('meta_catalog.url_folder_map.'.$folder);
        $path = self::tokens(implode(' ', $segments));
        $family = $this->router->serviceFamilyOf(str_replace(['-', '/', '.php'], [' ', ' ', ''], implode(' ', $segments)))
            ?? $this->router->serviceFamilyOf(implode(' ', $page['services']));
        $found = [];

        foreach ($products as $product) {
            $name = (string) $product->product;
            $wanted = self::tokens($name);
            $common = array_intersect($wanted, $path);
            $score = $wanted === [] ? 0.0 : round(count($common) / count($wanted), 2);
            $place = KnowledgeProductResolver::place($name);
            $approved = is_array($rule) && ($rule['product'] ?? null) === $name;
            $basis = match (true) {
                $approved => 'approved_url_folder',
                $score >= 0.5 && array_diff($common, self::GENERIC_WORDS) !== [] => 'page_address_words',
                $family !== null && $this->families->familyOf($product) === $family
                    && collect($page['cities'])->contains(fn ($city) => KnowledgeProductResolver::samePlace($place, KnowledgeProductResolver::place($city))) => 'service_family_and_city',
                default => null,
            };

            if ($basis !== null) {
                $found[] = [
                    'product' => $name, 'crm_product_id' => (string) $product->id, 'basis' => $basis, 'score' => $score,
                    'cities' => $approved ? array_values((array) ($rule['cities'] ?? [])) : [],
                ];
            }
        }

        $rank = ['approved_url_folder' => 0, 'page_address_words' => 1, 'service_family_and_city' => 2];
        usort($found, fn ($a, $b) => [$rank[$a['basis']], $b['score'], $a['product']] <=> [$rank[$b['basis']], $a['score'], $b['product']]);

        return array_slice($found, 0, 3);
    }

    /** @return string[] */
    public static function tokens(string $text): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = array_map(fn ($word) => rtrim($word, 's') ?: $word, $words);

        return array_values(array_unique(array_filter($words, fn ($word) => mb_strlen($word) >= 3 && !in_array($word, self::STOPWORDS, true))));
    }
}
