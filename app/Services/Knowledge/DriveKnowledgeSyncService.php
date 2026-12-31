<?php

namespace App\Services\Knowledge;

use App\Models\AiKnowledgeItem;
use App\Models\AiKnowledgeRevision;
use App\Models\AiKnowledgeSource;
use App\Models\Product;
use App\Services\AiKnowledgeValidationService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Incremental, idempotent import of n8n knowledge from the Google Drive
 * staging folder into ai_knowledge_* (no AI tokens, no customer traffic).
 *
 * Rules (approved 2026-12-25):
 * - Only new or modified files (Drive file ID + MD5) are downloaded and parsed.
 * - Each document is applied in its own transaction under a row lock; any
 *   failure keeps the last valid published knowledge.
 * - Failed/incomplete extractions, invalid files, missing files and failed
 *   listings never retire anything.
 * - A partial document never retires an item merely because the extraction
 *   omitted it. An omitted item is retired only when all of its evidence has
 *   disappeared from the new page text; when only part of it disappeared the
 *   item leaves customer use and goes to review. A complete document may
 *   retire omitted items. Both are bounded by the mass-retirement guard.
 * - Review documents and policy-sensitive items are never published
 *   automatically; service/product items publish only with a verified mapping.
 * - Freshness is per source and per item: verified_at is the collector's
 *   fetched_at (with a matching source hash) or a per-page run-report entry
 *   whose page hash equals the hash the item's evidence was confirmed against.
 *   Import time and Drive modifiedTime never refresh knowledge.
 * - A page linked to a CRM product through the Meta Catalog (or an
 *   owner-confirmed page) publishes service/product facts only. It never
 *   publishes an item that is waiting for review, and a mapping change alone
 *   never undoes a reviewer's decision.
 */
class DriveKnowledgeSyncService
{
    private KnowledgeDriveClient $drive;

    private N8nKnowledgeDocumentParser $parser;

    private AiKnowledgeValidationService $validator;

    private KnowledgeProductResolver $resolver;

    private array $counts = [];

    private array $diagnostics = [];

    public function __construct(
        KnowledgeDriveClient $drive,
        N8nKnowledgeDocumentParser $parser,
        AiKnowledgeValidationService $validator,
        KnowledgeProductResolver $resolver
    ) {
        $this->drive = $drive;
        $this->parser = $parser;
        $this->validator = $validator;
        $this->resolver = $resolver;
    }

    public function run(bool $force = false, ?string $onlyFileName = null, bool $dryRun = false): array
    {
        $this->counts = array_fill_keys([
            'listed', 'ignored', 'unchanged_files', 'downloaded', 'invalid', 'duplicates', 'failed_documents',
            'stale_documents', 'sources_changed', 'sources_unchanged', 'review_documents', 'run_reports',
            'run_report_entries_applied', 'items_created', 'items_changed', 'items_unchanged', 'items_rejected',
            'items_reverified', 'items_retired', 'items_to_review', 'items_conflict', 'held_sources',
        ], 0);
        $this->diagnostics = [];

        $folderId = trim((string) config('ai_knowledge.drive.folder_id'));

        if ($folderId === '') {
            return ['status' => 'not_configured', 'counts' => $this->counts, 'diagnostics' => ['folder_id_missing']];
        }

        $runId = $dryRun ? null : $this->startRun();

        try {
            $files = $this->drive->listFolder($folderId);
        } catch (KnowledgeDriveException $exception) {
            return $this->finishRun($runId, 'failed', ['listing' => $exception->errorCode()]);
        } catch (Throwable $exception) {
            return $this->finishRun($runId, 'failed', ['listing' => 'request_failed']);
        }

        $this->counts['listed'] = count($files);
        [$documents, $reports] = $this->partition($files, $onlyFileName);
        $limit = max(1, (int) config('ai_knowledge.drive.max_files_per_run', 500));
        $processed = 0;

        foreach ($documents as $file) {
            if ($processed >= $limit) {
                $this->diagnostics['file_limit_reached'] = true;

                break;
            }

            if ($this->processDocumentFile($file, $force, $dryRun)) {
                $processed++;
            }
        }

        foreach ($reports as $file) {
            $this->processRunReportFile($file, $force, $dryRun);
        }

        $status = $this->counts['failed_documents'] + $this->counts['invalid'] + $this->counts['held_sources'] > 0
            ? 'partial'
            : 'success';

        return $this->finishRun($runId, $dryRun ? 'dry_run' : $status, $this->diagnostics);
    }

    /**
     * @return array{0: array<int, array>, 1: array<int, array>}
     */
    private function partition(array $files, ?string $onlyFileName): array
    {
        $documents = [];
        $reports = [];
        $names = array_count_values(array_column($files, 'name'));

        foreach ($files as $file) {
            if ($onlyFileName !== null && $file['name'] !== $onlyFileName) {
                continue;
            }

            $kind = $this->parser->kindFromFileName((string) $file['name']);

            if ($kind === N8nKnowledgeDocumentParser::KIND_UNKNOWN || ($file['mime_type'] ?? '') !== 'application/json') {
                $this->counts['ignored']++;

                continue;
            }

            // Two Drive files with one name (one source key): neither can be
            // trusted as the current version, so both are skipped.
            if (($names[$file['name']] ?? 0) > 1) {
                $this->counts['duplicates']++;
                $this->diagnostics['duplicate_files'][] = $file['name'];

                continue;
            }

            if ($kind === N8nKnowledgeDocumentParser::KIND_RUN_REPORT || $kind === N8nKnowledgeDocumentParser::KIND_VERIFICATION) {
                $reports[] = $file + ['kind' => $kind];
            } else {
                $documents[] = $file + ['kind' => $kind];
            }
        }

        return [$documents, $reports];
    }

    /** @return bool whether the file was downloaded (counts toward the run limit) */
    private function processDocumentFile(array $file, bool $force, bool $dryRun): bool
    {
        $sourceKey = $this->sourceKeyFromFile($file);
        $existing = AiKnowledgeSource::query()->where('source_key', $sourceKey)->first();

        if (!$force && $existing && $existing->external_file_id === $file['id'] && $existing->external_md5 === $file['md5']) {
            $this->counts['unchanged_files']++;

            return false;
        }

        $body = $this->downloadFile($file);

        if ($body === null) {
            $this->counts['failed_documents']++;
            $dryRun || $this->recordSourceFailure($sourceKey, $file, 'download_failed', $existing);

            return true;
        }

        $this->counts['downloaded']++;
        $parsed = $this->parser->parse($file['name'], $body);

        if (!$parsed['valid']) {
            $this->counts['invalid']++;
            $this->diagnostics['invalid_files'][$file['name']] = $parsed['errors'];
            $dryRun || $this->recordSourceFailure($sourceKey, $file, implode(',', $parsed['errors']), $existing);

            return true;
        }

        $this->counts['items_rejected'] += array_sum($parsed['rejected_items']);

        if ($dryRun) {
            return true;
        }

        try {
            DB::transaction(function () use ($file, $parsed, $sourceKey, $force) {
                $parsed['kind'] === N8nKnowledgeDocumentParser::KIND_REVIEW
                    ? $this->applyReviewDocument($sourceKey, $file, $parsed)
                    : $this->applyKnowledgeDocument($sourceKey, $file, $parsed, $force);
            }, 3);
        } catch (Throwable $exception) {
            $this->counts['failed_documents']++;
            Log::warning('crm.ai_knowledge.drive_document_failed', [
                'file' => $file['name'],
                'exception' => get_class($exception),
            ]);
            $this->recordSourceFailure($sourceKey, $file, 'apply_failed', $existing);
        }

        return true;
    }

    private function applyKnowledgeDocument(string $sourceKey, array $file, array $parsed, bool $force): void
    {
        $document = $parsed['document'];
        $source = $this->lockedSource($sourceKey, N8nKnowledgeDocumentParser::KIND_KNOWLEDGE, $document);

        // A concurrent sync already applied exactly this file version.
        if (!$force && $source->external_file_id === $file['id'] && $source->external_md5 === $file['md5'] && $source->sync_status !== 'failed') {
            $this->counts['unchanged_files']++;

            return;
        }

        $fetchedAt = $document['fetched_at'];
        $sameContent = $source->source_content_hash !== null && hash_equals($source->source_content_hash, $document['source_content_hash']);

        // An older document must never replace newer verified knowledge.
        if (!$sameContent && $source->collector_fetched_at && $fetchedAt->lessThan($source->collector_fetched_at)) {
            $this->counts['stale_documents']++;
            $this->diagnostics['stale_documents'][] = $file['name'];
            $this->updateSourceFileMetadata($source, $file, ['last_error' => 'older_document_ignored']);

            return;
        }

        if (in_array($document['extraction_status'], ['failed', 'incomplete'], true)) {
            $this->counts['failed_documents']++;
            $this->updateSourceFileMetadata($source, $file, [
                'sync_status' => 'failed',
                'last_error' => 'extraction_'.$document['extraction_status'],
                'extraction_status' => $document['extraction_status'],
            ]);

            return;
        }

        $verifiedAt = $sameContent && $source->collector_verified_at && $source->collector_verified_at->greaterThan($fetchedAt)
            ? $source->collector_verified_at
            : $fetchedAt;

        // A new file version is always re-applied: n8n may re-extract the same
        // page text with a different item set. Upserts are idempotent, so
        // unchanged items are only re-verified against this page version.
        $this->counts[$sameContent ? 'sources_unchanged' : 'sources_changed']++;
        $held = !$this->applyItems($source, $document, $parsed['items']);

        $complete = $document['extraction_status'] === 'complete' && array_sum($parsed['rejected_items']) === 0;

        $this->updateSourceFileMetadata($source, $file, [
            'name' => $document['source_title'] ?: $source->name,
            'source_url' => $document['source_url'],
            'schema_version' => 1,
            'source_content_hash' => $document['source_content_hash'],
            'extractor_revision' => $document['extractor_revision'],
            'extraction_status' => $document['extraction_status'],
            'collector_fetched_at' => $fetchedAt,
            'collector_verified_at' => $verifiedAt,
            'sync_status' => $held ? 'held' : ($complete ? 'success' : 'partial'),
            'last_success_at' => now(),
            'last_error' => $held ? 'mass_retirement_guard' : null,
            'diagnostics' => [
                'validation_status' => $document['validation_status'],
                'extractor_model' => $document['extractor_model'],
                'n8n_rejected_item_count' => $document['rejected_item_count'],
                'n8n_rejection_reasons' => $document['rejection_reasons'],
                'crm_rejected_items' => $parsed['rejected_items'],
            ],
        ]);
    }

    /** @return bool false when retirement was held by the guard */
    private function applyItems(AiKnowledgeSource $source, array $document, array $items): bool
    {
        $presentKeys = [];

        foreach ($items as $item) {
            $outcome = $this->upsertItem($source, $document, $item);

            if ($outcome !== 'rejected' && $outcome !== 'conflict') {
                $presentKeys[] = $item['item_key'];
            }
        }

        return $this->handleOmittedItems($source, $document, $presentKeys);
    }

    private function upsertItem(AiKnowledgeSource $source, array $document, array $item): string
    {
        $validation = $this->validator->validateDriveItem($item);

        if (!$validation['valid']) {
            $this->counts['items_rejected']++;

            return 'rejected';
        }

        $existing = AiKnowledgeItem::query()->where('item_key', $item['item_key'])->lockForUpdate()->first();

        if ($existing && $existing->source_id !== $source->id) {
            $this->counts['items_conflict']++;
            $this->diagnostics['item_key_conflicts'][] = $item['item_key'];

            return 'conflict';
        }

        $mapping = $this->resolver->resolve($item, $document['source_url']);

        $linkedByPage = KnowledgeProductResolver::isLinkedByPage($mapping);

        // A reviewer approved this unscoped FAQ/guidance as company-wide. Keep
        // that scope while the text is unchanged, so a new file version does not
        // silently undo the human decision (changed text is reviewed again).
        if (
            $existing
            && $existing->reviewed_by
            && $existing->mapping_status === AiKnowledgeItem::MAPPING_GLOBAL
            && ($mapping['mapping_status'] === AiKnowledgeItem::MAPPING_UNMAPPED || $linkedByPage)
            && in_array($item['knowledge_type'], ['faq_policy', 'sales_guidance'], true)
            && hash_equals((string) data_get($existing->metadata, 'n8n_content_hash'), (string) $item['content_hash'])
        ) {
            $mapping = array_merge($mapping, [
                'mapping_status' => AiKnowledgeItem::MAPPING_GLOBAL, 'scope_level' => 'company', 'notes' => ['reviewer_assigned_global_scope'],
                'product_id' => null, 'website_service_type_id' => null, 'website_location_id' => null,
                'website_service_product_id' => null, 'website_product_slug' => null, 'city' => null,
            ]);
        }

        $sameText = $existing
            && $existing->knowledge_type === $item['knowledge_type']
            && $existing->title === $validation['title']
            && hash_equals((string) data_get($existing->metadata, 'n8n_content_hash'), (string) $item['content_hash'])
            && (bool) data_get($existing->metadata, 'requires_policy_review') === (bool) data_get($item, 'metadata.requires_policy_review');
        $reviewerDecision = $sameText && $this->rejectedOrRetiredByReviewer($existing);
        $status = $this->publicationStatus($item, $mapping);

        if ($reviewerDecision) {
            $status = ['status' => $existing->approval_status, 'reason' => 'reviewer_decision_kept'];
        } elseif ($sameText && $linkedByPage && $existing->approval_status === AiKnowledgeItem::STATUS_PENDING_REVIEW) {
            $status = ['status' => AiKnowledgeItem::STATUS_PENDING_REVIEW, 'reason' => (string) data_get($existing->metadata, 'status_reason', 'review_required')];
        }

        // A person approved this exact text for this product: a corrected place
        // label does not send it back to review.
        $approvedByReviewer = $sameText && $existing->reviewed_by && $existing->approval_status === AiKnowledgeItem::STATUS_APPROVED
            && $mapping['mapping_status'] === AiKnowledgeItem::MAPPING_MAPPED && (string) $existing->product_id === (string) $mapping['product_id'];

        if ($approvedByReviewer) {
            $status = ['status' => AiKnowledgeItem::STATUS_APPROVED, 'reason' => 'reviewer_decision_kept'];
        }

        $cityStated = is_string($item['city'] ?? null) && trim($item['city']) !== '' && !($mapping['replaces_city'] ?? false);
        $metadata = [
            'service_name' => is_string(data_get($item, 'metadata.service_name')) ? data_get($item, 'metadata.service_name') : null,
            'product_name' => is_string(data_get($item, 'metadata.product_name')) ? data_get($item, 'metadata.product_name') : null,
            'evidence' => array_values(array_filter((array) data_get($item, 'metadata.evidence', []), 'is_string')),
            'requires_policy_review' => (bool) data_get($item, 'metadata.requires_policy_review'),
            'commercial_authority' => false,
            'n8n_content_hash' => $item['content_hash'],
            'verified_source_hash' => $document['source_content_hash'],
            'extractor_revision' => $document['extractor_revision'],
            'mapping_notes' => $mapping['notes'],
            'city_from_mapping' => !$cityStated && ($mapping['city'] ?? null) !== null,
            'validation' => $validation['flags'],
            'status_reason' => $status['reason'],
        ];

        $attributes = [
            'source_id' => $source->id,
            'product_id' => $mapping['product_id'],
            'website_service_type_id' => $mapping['website_service_type_id'],
            'website_service_product_id' => $mapping['website_service_product_id'],
            'website_location_id' => $mapping['website_location_id'],
            'website_product_slug' => $mapping['website_product_slug'],
            'scope_level' => $mapping['scope_level'],
            'mapping_status' => $mapping['mapping_status'],
            'knowledge_type' => $item['knowledge_type'],
            'title' => $validation['title'],
            'city' => $cityStated ? mb_substr(trim($item['city']), 0, 255) : ($mapping['city'] ?? null),
            'language' => is_string($item['language'] ?? null) ? mb_substr($item['language'], 0, 35) : 'und',
            'content' => $validation['content'],
            'metadata' => $metadata,
            'source_url' => WebsiteUrl::canonical($item['source_url'] ?? null) ?? $document['source_url'],
        ];

        $attributes['content_hash'] = self::fingerprint($attributes, $metadata['requires_policy_review']);

        $publication = $this->publicationAttributes($status['status']);

        if (!$existing) {
            $created = new AiKnowledgeItem();
            $created->forceFill(array_merge($attributes, $publication, [
                'item_key' => $item['item_key'],
                'version' => 1,
                'verified_at' => $document['fetched_at'],
            ]))->save();

            $this->revision($created, 1, 'drive_created', $attributes + ['approval_status' => $status['status']]);
            $this->counts['items_created']++;
            $status['status'] !== AiKnowledgeItem::STATUS_APPROVED && $this->counts['items_to_review']++;

            return 'created';
        }

        if ($existing->content_hash === $attributes['content_hash']) {
            $updates = [
                'verified_at' => $this->later($existing->verified_at, $document['fetched_at']),
                'metadata' => array_merge((array) $existing->metadata, ['verified_source_hash' => $document['source_content_hash'], 'mapping_notes' => $mapping['notes']]),
            ];

            // A previously retired fact that is verified again on the page returns
            // through the normal publication rules. Reviewer decisions stay.
            if ($existing->approval_status === AiKnowledgeItem::STATUS_RETIRED && !$reviewerDecision) {
                $updates = array_merge($updates, $publication);
                $next = $this->nextVersion($existing);
                $this->revision($existing, $next, 'drive_reappeared', $attributes + ['approval_status' => $status['status']]);
                $updates['version'] = $next;
            }

            $existing->forceFill($updates)->save();
            $this->counts['items_unchanged']++;

            return 'unchanged';
        }

        $next = $this->nextVersion($existing);
        $this->revision($existing, $next, 'drive_content_changed', $attributes + ['approval_status' => $status['status']]);

        // Reviewer approval belongs to the reviewed text; changed text is
        // re-evaluated from scratch. A rejection or retirement stays with the
        // text it was made for, whatever the mapping.
        $sameEvidence = $sameText && data_get($existing->metadata, 'verified_source_hash') === $document['source_content_hash'];

        $existing->forceFill(array_merge($attributes, $publication, [
            'version' => $next,
            // Only the mapping changed: a later verification of this same page
            // version stays valid.
            'verified_at' => $sameEvidence ? $this->later($existing->verified_at, $document['fetched_at']) : $document['fetched_at'],
        ], $reviewerDecision || $approvedByReviewer ? [] : [
            'reviewed_by' => null,
            'reviewed_at' => null,
            'review_note' => null,
        ]))->save();

        $this->counts['items_changed']++;
        $status['status'] !== AiKnowledgeItem::STATUS_APPROVED && $this->counts['items_to_review']++;

        return 'changed';
    }

    /**
     * Apply the current mapping rules to items already imported, from their
     * stored text (no Drive request). The same upsert decides validation,
     * review, revisions and freshness, so nothing is approved or re-verified
     * that a normal import would not approve.
     *
     * Not touched: rejected and retired items, company and website-mapped
     * knowledge, and items whose n8n identifiers only the document holds.
     */
    public function remapStored(?string $pageUrl = null, bool $dryRun = false): array
    {
        $this->counts = array_fill_keys(['items_created', 'items_changed', 'items_unchanged', 'items_rejected', 'items_conflict', 'items_to_review'], 0);
        $published = fn () => AiKnowledgeItem::query()->published()->where('mapping_status', AiKnowledgeItem::MAPPING_MAPPED)
            ->whereHas('source', fn ($query) => $query->where('provider', AiKnowledgeSource::PROVIDER_GOOGLE_DRIVE))->count();
        $before = $published();
        $needsDocument = 0;

        $ids = AiKnowledgeItem::query()
            ->whereIn('approval_status', [AiKnowledgeItem::STATUS_APPROVED, AiKnowledgeItem::STATUS_PENDING_MAPPING, AiKnowledgeItem::STATUS_PENDING_REVIEW])
            ->whereHas('source', fn ($query) => $query->where('provider', AiKnowledgeSource::PROVIDER_GOOGLE_DRIVE)->where('document_kind', N8nKnowledgeDocumentParser::KIND_KNOWLEDGE))
            ->when($pageUrl !== null, fn ($query) => $query->whereIn('source_url', self::storedUrls($pageUrl)))
            ->orderBy('id')
            ->pluck('id');

        $dryRun && DB::beginTransaction();

        try {
            foreach ($ids as $id) {
                DB::transaction(function () use ($id, &$needsDocument) {
                    $stored = AiKnowledgeItem::query()->with('source')->whereKey($id)->lockForUpdate()->first();

                    if (!$stored || in_array($stored->approval_status, [AiKnowledgeItem::STATUS_REJECTED, AiKnowledgeItem::STATUS_RETIRED], true)) {
                        return;
                    }

                    if ($stored->approval_status === AiKnowledgeItem::STATUS_APPROVED && !KnowledgeProductResolver::isLinkedByPage(['notes' => data_get($stored->metadata, 'mapping_notes', [])])) {
                        return;
                    }

                    if (self::needsDocument($stored)) {
                        $needsDocument++;

                        return;
                    }

                    $this->upsertItem($stored->source, [
                        'source_url' => (string) $stored->source->source_url,
                        'source_content_hash' => data_get($stored->metadata, 'verified_source_hash'),
                        'extractor_revision' => data_get($stored->metadata, 'extractor_revision'),
                        'fetched_at' => $stored->verified_at,
                    ], [
                        'item_key' => $stored->item_key,
                        'knowledge_type' => $stored->knowledge_type,
                        'title' => $stored->title,
                        'content' => $stored->content,
                        'content_hash' => (string) data_get($stored->metadata, 'n8n_content_hash'),
                        'city' => self::statedCity($stored),
                        'language' => $stored->language,
                        'source_url' => $stored->source_url,
                        'metadata' => (array) $stored->metadata,
                    ]);
                }, 3);
            }

            $after = $published();
            $summary = $this->mappingSummary();
        } finally {
            $dryRun && DB::rollBack();
        }

        return [
            'items_checked' => $ids->count(),
            'items_changed' => $this->counts['items_changed'],
            'items_unchanged' => $this->counts['items_unchanged'],
            'items_rejected' => $this->counts['items_rejected'],
            'needs_drive_document' => $needsDocument,
            'published_product_items_before' => $before,
            'published_product_items_after' => $after,
        ] + $summary;
    }

    /** Published facts per CRM product, and why service/product facts are still pending. */
    private function mappingSummary(): array
    {
        $items = fn () => AiKnowledgeItem::query()->whereIn('knowledge_type', ['service', 'product'])
            ->whereHas('source', fn ($query) => $query->where('provider', AiKnowledgeSource::PROVIDER_GOOGLE_DRIVE));
        $names = Product::query()->pluck('product', 'id');

        return [
            'published_by_product' => $items()->published()->where('mapping_status', AiKnowledgeItem::MAPPING_MAPPED)
                ->selectRaw('product_id, count(*) as total')->groupBy('product_id')->pluck('total', 'product_id')
                ->mapWithKeys(fn ($total, $id) => [(string) ($names[$id] ?? $id) => (int) $total])->sortDesc()->all(),
            'pending_by_reason' => $items()->whereIn('approval_status', [AiKnowledgeItem::STATUS_PENDING_MAPPING, AiKnowledgeItem::STATUS_PENDING_REVIEW])
                ->get(['mapping_status', 'metadata'])
                ->countBy(fn ($item) => $item->mapping_status === AiKnowledgeItem::MAPPING_MAPPED
                    ? (string) data_get($item->metadata, 'status_reason', 'review_required')
                    : (string) (((array) data_get($item->metadata, 'mapping_notes', []))[0] ?? 'mapping_'.$item->mapping_status))
                ->sortDesc()->all(),
        ];
    }

    /** @return array<int, string> stored spellings (with or without "www.") of one canonical page */
    public static function storedUrls(string $canonicalUrl): array
    {
        return AiKnowledgeItem::query()->whereNotNull('source_url')->distinct()->pluck('source_url')
            ->filter(fn ($url) => WebsiteUrl::canonical($url) === $canonicalUrl)
            ->values()->all();
    }

    /** n8n supplied identifiers that are not stored: only its document can be checked again. */
    public static function needsDocument(AiKnowledgeItem $item): bool
    {
        return collect((array) data_get($item->metadata, 'mapping_notes', []))->contains(fn ($note) => is_string($note) && str_starts_with($note, 'identifier_'));
    }

    /** The city the page itself states, not one filled in from a mapping. */
    public static function statedCity(AiKnowledgeItem $item): ?string
    {
        return data_get($item->metadata, 'city_from_mapping') ? null : $item->city;
    }

    /**
     * Change-detection fingerprint of an item's customer-facing text and scope.
     * Shared with KnowledgeReviewService so a reviewer's scope decision is
     * not mistaken for a content change on the next sync.
     */
    public static function fingerprint(array $attributes, bool $requiresPolicyReview): string
    {
        $value = fn ($key) => $attributes[$key] ?? null;
        $int = fn ($key) => $value($key) === null ? null : (int) $value($key);

        return hash('sha256', json_encode([
            $value('knowledge_type'), $value('title'), $value('content'), $value('city'),
            $value('mapping_status'), $value('scope_level'), $int('website_service_type_id'),
            $int('website_location_id'), $int('website_service_product_id'),
            $value('product_id') === null ? null : (string) $value('product_id'),
            $requiresPolicyReview,
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * @return array{status: string, reason: string}
     */
    private function publicationStatus(array $item, array $mapping): array
    {
        if ((bool) data_get($item, 'metadata.requires_policy_review')) {
            return ['status' => AiKnowledgeItem::STATUS_PENDING_REVIEW, 'reason' => 'policy_review_required'];
        }

        $type = $item['knowledge_type'];
        $mapped = $mapping['mapping_status'] === AiKnowledgeItem::MAPPING_MAPPED;

        if ($mapping['mapping_status'] === AiKnowledgeItem::MAPPING_GLOBAL) {
            return ['status' => AiKnowledgeItem::STATUS_APPROVED, 'reason' => 'validated_company_knowledge'];
        }

        if (in_array($mapping['mapping_status'], [AiKnowledgeItem::MAPPING_AMBIGUOUS, AiKnowledgeItem::MAPPING_CONFLICT], true)) {
            return ['status' => AiKnowledgeItem::STATUS_PENDING_MAPPING, 'reason' => 'mapping_'.$mapping['mapping_status']];
        }

        if (!$mapped) {
            return in_array($type, ['service', 'product'], true)
                ? ['status' => AiKnowledgeItem::STATUS_PENDING_MAPPING, 'reason' => 'mapping_unverified']
                : ['status' => AiKnowledgeItem::STATUS_PENDING_REVIEW, 'reason' => 'scope_unverified'];
        }

        // A page link proves which product the page is about, not that its FAQ or
        // guidance is approved: those keep going to a reviewer.
        if (KnowledgeProductResolver::isLinkedByPage($mapping) && !in_array($type, ['service', 'product'], true)) {
            return ['status' => AiKnowledgeItem::STATUS_PENDING_REVIEW, 'reason' => 'page_linked_review_required'];
        }

        return ['status' => AiKnowledgeItem::STATUS_APPROVED, 'reason' => 'validated_mapped_knowledge'];
    }

    /** A person rejected or retired this item (a sync retirement does not count). */
    private function rejectedOrRetiredByReviewer(AiKnowledgeItem $item): bool
    {
        if ($item->approval_status === AiKnowledgeItem::STATUS_REJECTED) {
            return true;
        }

        return $item->approval_status === AiKnowledgeItem::STATUS_RETIRED
            && AiKnowledgeRevision::query()->where('knowledge_item_id', $item->id)->orderByDesc('version')->value('change_reason') === 'review_retire';
    }

    private function publicationAttributes(string $status): array
    {
        return $status === AiKnowledgeItem::STATUS_APPROVED
            ? ['approval_status' => $status, 'is_active' => true, 'approved_at' => now()]
            : ['approval_status' => $status, 'is_active' => false, 'approved_at' => null];
    }

    /**
     * Items of this source missing from the new document.
     *
     * @return bool false when the mass-retirement guard held the source
     */
    private function handleOmittedItems(AiKnowledgeSource $source, array $document, array $presentKeys): bool
    {
        $omitted = AiKnowledgeItem::query()
            ->where('source_id', $source->id)
            ->whereNotIn('item_key', $presentKeys ?: ['__none__'])
            ->whereNotIn('approval_status', [AiKnowledgeItem::STATUS_RETIRED, AiKnowledgeItem::STATUS_REJECTED])
            ->lockForUpdate()
            ->get();

        if ($omitted->isEmpty()) {
            return true;
        }

        $sourceText = N8nKnowledgeDocumentParser::normalizeForEvidence($document['source_text']);
        $complete = $document['extraction_status'] === 'complete';
        $retire = [];
        $toReview = [];
        $keep = [];

        foreach ($omitted as $item) {
            $evidence = array_filter((array) data_get($item->metadata, 'evidence', []), 'is_string');
            $found = count(array_filter($evidence, fn ($quote) => str_contains($sourceText, N8nKnowledgeDocumentParser::normalizeForEvidence($quote))));

            if ($evidence !== [] && $found === 0) {
                $retire[] = [$item, 'drive_retired_evidence_removed'];
            } elseif ($complete) {
                $retire[] = [$item, 'drive_retired_absent_from_complete_document'];
            } elseif ($found < count($evidence)) {
                $toReview[] = $item;
            } else {
                $keep[] = $item;
            }
        }

        $activeCount = AiKnowledgeItem::query()->where('source_id', $source->id)->where('is_active', true)->count();
        $activeRetirements = count(array_filter($retire, fn ($pair) => $pair[0]->is_active));
        $guard = max(1, min(100, (int) config('ai_knowledge.retire_guard_percent', 50)));

        if ($activeRetirements > 0 && $activeCount > 0 && ($activeRetirements / $activeCount) * 100 > $guard) {
            $this->counts['held_sources']++;
            $this->diagnostics['held_sources'][$source->source_key] = ['would_retire' => $activeRetirements, 'active' => $activeCount];

            return false;
        }

        foreach ($retire as [$item, $reason]) {
            $next = $this->nextVersion($item);
            $this->revision($item, $next, $reason, ['approval_status' => AiKnowledgeItem::STATUS_RETIRED, 'source_content_hash' => $document['source_content_hash']]);
            $item->forceFill(['approval_status' => AiKnowledgeItem::STATUS_RETIRED, 'is_active' => false, 'version' => $next])->save();
            $this->counts['items_retired']++;
        }

        foreach ($toReview as $item) {
            $next = $this->nextVersion($item);
            $this->revision($item, $next, 'drive_evidence_partially_removed', ['approval_status' => AiKnowledgeItem::STATUS_PENDING_REVIEW]);
            $item->forceFill([
                'approval_status' => AiKnowledgeItem::STATUS_PENDING_REVIEW,
                'is_active' => false,
                'approved_at' => null,
                'version' => $next,
                'metadata' => array_merge((array) $item->metadata, ['status_reason' => 'evidence_partially_removed']),
            ])->save();
            $this->counts['items_to_review']++;
        }

        // Omitted only by the AI extraction, evidence still on the page: the fact
        // is re-verified against this page version.
        foreach ($keep as $item) {
            $item->forceFill([
                'verified_at' => $this->later($item->verified_at, $document['fetched_at']),
                'metadata' => array_merge((array) $item->metadata, ['verified_source_hash' => $document['source_content_hash']]),
            ])->save();
            $this->counts['items_reverified']++;
        }

        return true;
    }

    /** Same page content fetched again: items confirmed against this hash are re-verified. */
    private function reverifyItems(AiKnowledgeSource $source, string $sourceHash, Carbon $verifiedAt): int
    {
        $updated = 0;

        AiKnowledgeItem::query()
            ->where('source_id', $source->id)
            ->whereNotIn('approval_status', [AiKnowledgeItem::STATUS_RETIRED, AiKnowledgeItem::STATUS_REJECTED])
            ->lockForUpdate()
            ->get()
            ->each(function (AiKnowledgeItem $item) use ($sourceHash, $verifiedAt, &$updated) {
                if (data_get($item->metadata, 'verified_source_hash') !== $sourceHash) {
                    return;
                }

                if (!$item->verified_at || $item->verified_at->lessThan($verifiedAt)) {
                    $item->forceFill(['verified_at' => $verifiedAt])->save();
                    $updated++;
                }
            });

        $this->counts['items_reverified'] += $updated;

        return $updated;
    }

    private function applyReviewDocument(string $sourceKey, array $file, array $parsed): void
    {
        $document = $parsed['document'];
        $source = $this->lockedSource($sourceKey, N8nKnowledgeDocumentParser::KIND_REVIEW, $document);
        $this->counts['review_documents']++;

        foreach ($parsed['items'] as $item) {
            $validation = $this->validator->validateDriveItem($item);
            $itemKey = 'review:'.$item['item_key'];

            if (!$validation['valid'] || AiKnowledgeItem::query()->where('item_key', $itemKey)->exists()) {
                continue;
            }

            $created = new AiKnowledgeItem();
            $created->forceFill([
                'source_id' => $source->id,
                'item_key' => $itemKey,
                'knowledge_type' => $item['knowledge_type'],
                'title' => $validation['title'],
                'city' => is_string($item['city'] ?? null) ? mb_substr($item['city'], 0, 255) : null,
                'language' => is_string($item['language'] ?? null) ? mb_substr($item['language'], 0, 35) : 'und',
                'content' => $validation['content'],
                'metadata' => ['evidence' => data_get($item, 'metadata.evidence', []), 'status_reason' => 'review_document'],
                'source_url' => $document['source_url'],
                'content_hash' => $item['content_hash'],
                'mapping_status' => AiKnowledgeItem::MAPPING_UNMAPPED,
                'approval_status' => AiKnowledgeItem::STATUS_PENDING_REVIEW,
                'is_active' => false,
                'version' => 1,
                'verified_at' => $document['fetched_at'],
            ])->save();
            $this->revision($created, 1, 'drive_review_item_created', ['approval_status' => AiKnowledgeItem::STATUS_PENDING_REVIEW]);
            $this->counts['items_to_review']++;
        }

        $this->updateSourceFileMetadata($source, $file, [
            'name' => $document['source_title'] ?: $source->name,
            'source_url' => $document['source_url'],
            'schema_version' => 1,
            'source_content_hash' => $document['source_content_hash'],
            'extractor_revision' => $document['extractor_revision'],
            'extraction_status' => 'review',
            'collector_fetched_at' => $document['fetched_at'],
            'sync_status' => 'needs_review',
            'last_success_at' => now(),
            'last_error' => null,
            'diagnostics' => [
                'validation_status' => $document['validation_status'],
                'item_count' => count($parsed['items']),
            ],
        ]);
    }

    private function processRunReportFile(array $file, bool $force, bool $dryRun): void
    {
        $sourceKey = (($file['kind'] ?? null) === N8nKnowledgeDocumentParser::KIND_VERIFICATION ? 'n8n_verify:' : 'n8n_run_report:').substr($file['name'], 0, 150);
        $existing = AiKnowledgeSource::query()->where('source_key', $sourceKey)->first();

        if (!$force && $existing && $existing->external_md5 === $file['md5']) {
            return;
        }

        $body = $this->downloadFile($file);
        $parsed = $body === null ? null : $this->parser->parse($file['name'], $body);

        if (!$parsed || !$parsed['valid']) {
            $this->counts['invalid']++;
            $this->diagnostics['invalid_files'][$file['name']] = $parsed['errors'] ?? ['download_failed'];

            return;
        }

        $this->counts['run_reports']++;

        if ($dryRun) {
            return;
        }

        DB::transaction(function () use ($parsed, $sourceKey, $file) {
            $applied = 0;

            foreach ($parsed['document']['entries'] as $entry) {
                $source = AiKnowledgeSource::query()
                    ->where('provider', AiKnowledgeSource::PROVIDER_GOOGLE_DRIVE)
                    ->where('document_kind', N8nKnowledgeDocumentParser::KIND_KNOWLEDGE)
                    ->where('external_file_id', $entry['drive_file_id'])
                    ->where('source_content_hash', $entry['source_hash'])
                    ->when(!empty($entry['source_key']), fn ($query) => $query->where('source_key', $entry['source_key']))
                    ->lockForUpdate()
                    ->first();

                // Evidence for a page version the CRM has not imported (yet) is
                // ignored: it can never refresh different content.
                if (!$source) {
                    continue;
                }

                if (!$source->collector_verified_at || $source->collector_verified_at->lessThan($entry['verified_at'])) {
                    $source->forceFill(['collector_verified_at' => $entry['verified_at']])->save();
                }

                $this->reverifyItems($source, $entry['source_hash'], $entry['verified_at']);
                $applied++;
            }

            $this->counts['run_report_entries_applied'] += $applied;

            $report = AiKnowledgeSource::query()->firstOrNew(['source_key' => $sourceKey]);
            $report->forceFill([
                'source_type' => ($file['kind'] ?? null) === N8nKnowledgeDocumentParser::KIND_VERIFICATION ? 'n8n_verification' : 'n8n_run_report',
                'provider' => AiKnowledgeSource::PROVIDER_GOOGLE_DRIVE,
                'document_kind' => ($file['kind'] ?? null) === N8nKnowledgeDocumentParser::KIND_VERIFICATION ? N8nKnowledgeDocumentParser::KIND_VERIFICATION : N8nKnowledgeDocumentParser::KIND_RUN_REPORT,
                'name' => $file['name'],
                'is_active' => true,
                'external_file_id' => $file['id'],
                'external_file_name' => $file['name'],
                'external_md5' => $file['md5'],
                'external_modified_at' => $this->modifiedAt($file),
                'schema_version' => 1,
                'extractor_revision' => $parsed['document']['extractor_revision'],
                'collector_verified_at' => $parsed['document']['completed_at'],
                'last_synced_at' => now(),
                'last_success_at' => now(),
                'sync_status' => 'success',
                'last_error' => null,
                'diagnostics' => [
                    'run_mode' => $parsed['document']['run_mode'],
                    'execution_id' => $parsed['document']['execution_id'],
                    'verified_entries' => count($parsed['document']['entries']),
                    'applied_entries' => $applied,
                ],
            ])->save();
        }, 3);
    }

    private function lockedSource(string $sourceKey, string $kind, array $document): AiKnowledgeSource
    {
        $source = AiKnowledgeSource::query()->firstOrNew(['source_key' => $sourceKey]);

        // forceFill: provider/document_kind are not mass assignable on the model.
        if (!$source->exists || $source->document_kind === null) {
            $source->forceFill([
                'source_type' => $source->source_type ?: $document['source_type'],
                'provider' => AiKnowledgeSource::PROVIDER_GOOGLE_DRIVE,
                'document_kind' => $kind,
                'name' => $source->name ?: ($document['source_title'] ?: $document['source_url']),
                'source_url' => $document['source_url'],
                'is_active' => $source->exists ? $source->is_active : true,
                'sync_status' => $source->sync_status ?: 'pending',
            ])->save();
        }

        return AiKnowledgeSource::query()->where('source_key', $sourceKey)->lockForUpdate()->firstOrFail();
    }

    private function updateSourceFileMetadata(AiKnowledgeSource $source, array $file, array $extra): void
    {
        if ($source->external_file_id && $source->external_file_id !== $file['id']) {
            $this->diagnostics['file_id_changed'][] = $source->source_key;
        }

        $source->forceFill(array_merge([
            'provider' => AiKnowledgeSource::PROVIDER_GOOGLE_DRIVE,
            'external_file_id' => $file['id'],
            'external_file_name' => $file['name'],
            'external_md5' => $file['md5'],
            'external_modified_at' => $this->modifiedAt($file),
            'last_synced_at' => now(),
        ], $extra))->save();
    }

    private function recordSourceFailure(string $sourceKey, array $file, string $error, ?AiKnowledgeSource $existing): void
    {
        try {
            $source = $existing ?: AiKnowledgeSource::query()->firstOrNew(['source_key' => $sourceKey]);

            if (!$source->exists) {
                $source->forceFill([
                    'source_type' => 'n8n_website',
                    'provider' => AiKnowledgeSource::PROVIDER_GOOGLE_DRIVE,
                    'document_kind' => $this->parser->kindFromFileName($file['name']),
                    'name' => $file['name'],
                    'is_active' => true,
                ]);
            }

            // The previous valid file version and its items stay untouched; only
            // the failure is recorded (external_md5 is not advanced, so the file
            // is retried on the next run).
            $source->forceFill([
                'last_synced_at' => now(),
                'sync_status' => 'failed',
                'last_error' => mb_substr($error, 0, 500),
            ])->save();
        } catch (Throwable $exception) {
            Log::warning('crm.ai_knowledge.drive_failure_not_recorded', ['exception' => get_class($exception)]);
        }
    }

    private function downloadFile(array $file): ?string
    {
        $max = max(1024, (int) config('ai_knowledge.drive.max_file_bytes', 2 * 1024 * 1024));

        if (empty($file['md5']) || ($file['size'] !== null && $file['size'] > $max)) {
            $this->diagnostics['download_refused'][$file['name']] = empty($file['md5']) ? 'md5_missing' : 'file_too_large';

            return null;
        }

        try {
            return $this->drive->download($file['id'], $file['md5'], $max);
        } catch (KnowledgeDriveException $exception) {
            $this->diagnostics['download_failed'][$file['name']] = $exception->errorCode();
        } catch (Throwable $exception) {
            $this->diagnostics['download_failed'][$file['name']] = 'request_failed';
        }

        return null;
    }

    private function sourceKeyFromFile(array $file): string
    {
        $hash = substr((string) preg_replace('/^wa-(knowledge|review)-/', '', $file['name']), 0, 64);

        return ($file['kind'] === N8nKnowledgeDocumentParser::KIND_REVIEW ? 'n8n_review:' : 'n8n_website:').$hash;
    }

    private function revision(AiKnowledgeItem $item, int $version, string $reason, array $snapshot): void
    {
        AiKnowledgeRevision::create([
            'knowledge_item_id' => $item->id,
            'version' => $version,
            'snapshot' => $snapshot,
            'change_reason' => $reason,
        ]);
    }

    private function nextVersion(AiKnowledgeItem $item): int
    {
        return max((int) $item->version, (int) AiKnowledgeRevision::query()->where('knowledge_item_id', $item->id)->max('version')) + 1;
    }

    private function later(?Carbon $current, Carbon $candidate): Carbon
    {
        return $current && $current->greaterThan($candidate) ? $current : $candidate;
    }

    private function modifiedAt(array $file): ?Carbon
    {
        try {
            return !empty($file['modified_at']) ? Carbon::parse($file['modified_at'])->setTimezone(config('app.timezone')) : null;
        } catch (Throwable $exception) {
            return null;
        }
    }

    private function startRun(): string
    {
        $id = (string) Str::uuid();

        DB::table('ai_knowledge_sync_runs')->insert([
            'id' => $id,
            'provider' => AiKnowledgeSource::PROVIDER_GOOGLE_DRIVE,
            'status' => 'running',
            'started_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function finishRun(?string $runId, string $status, array $diagnostics): array
    {
        if ($runId) {
            DB::table('ai_knowledge_sync_runs')->where('id', $runId)->update([
                'status' => $status,
                'counts' => json_encode($this->counts),
                'diagnostics' => json_encode($diagnostics, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'finished_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return ['status' => $status, 'counts' => $this->counts, 'diagnostics' => $diagnostics];
    }
}
