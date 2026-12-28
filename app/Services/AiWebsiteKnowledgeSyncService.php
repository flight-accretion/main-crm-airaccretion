<?php

namespace App\Services;

use App\Models\AiKnowledgeSource;
use App\Models\AiKnowledgeItem;
use App\Models\AiKnowledgeRevision;
use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class AiWebsiteKnowledgeSyncService
{
  public function __construct(
    private WebsiteCatalogAiNotesService $websiteAiNotes,
    private AiKnowledgeValidationService $validator
    ) {
    }

    public function syncProduct(Product $product): array
    {
        $serviceTypeId = (int) $product->website_service_type_id;

        if ($serviceTypeId <= 0 || (int) $product->status !== 1) {
            return ['status' => 'skipped'];
        }

        $source = AiKnowledgeSource::query()->firstOrCreate(
            [
                'source_key' => 'website_notes:' . $serviceTypeId,
            ],
            [
                'source_type' => 'website_api',
                'name' => $product->product,
                'is_active' => true,
                'sync_status' => 'pending',
            ]
        );

        if (!$source->is_active) {
            return ['status' => 'skipped'];
        }

        try {
            $result = $this->websiteAiNotes->forProduct($product);

            if (
                ($result['status'] ?? '') !== 'ok'
                || (int) ($result['website_service_type_id'] ?? 0)
                    !== $serviceTypeId
                || !is_array($result['locations'] ?? null)
            ) {
                $this->markFailed($source, 'Website knowledge unavailable');

                return ['status' => 'failed'];
            }

            return DB::transaction(function () use (
                $source,
                $product,
                $serviceTypeId,
                $result
            ) {
                $source = AiKnowledgeSource::query()
                    ->whereKey($source->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (!$source->is_active) {
                    return ['status' => 'skipped'];
                }

                $counts = [
                    'created' => 0,
                    'changed' => 0,
                    'unchanged' => 0,
                    'skipped' => 0,
                ];

                foreach ($result['locations'] as $location) {
                    $status = $this->syncLocation(
                        $source,
                        $product,
                        $serviceTypeId,
                        $location
                    );

                    $counts[$status]++;
                }

                $hasValidKnowledge = (
    $counts['created']
    + $counts['changed']
    + $counts['unchanged']
) > 0;

$hasRejectedKnowledge = $counts['skipped'] > 0;

if (!$hasValidKnowledge || $hasRejectedKnowledge) {
    $source->update([
        'last_synced_at' => now(),
        'next_sync_at' => now()->addMinutes(15),
        'sync_status' => $hasValidKnowledge
            ? 'partial'
            : 'failed',
        'last_error' => $hasValidKnowledge
            ? 'Some website knowledge requires review'
            : 'No valid website knowledge received',
    ]);

    return array_merge(
        [
            'status' => $hasValidKnowledge
                ? 'partial'
                : 'failed',
        ],
        $counts
    );
}

$source->update([
    'name' => $product->product,
    'last_synced_at' => now(),
    'last_success_at' => now(),
    'next_sync_at' => now()->addHours(max(1, (int) config('whatcrm.ai_knowledge_refresh_hours', 23))),
    'sync_status' => 'success',
    'last_error' => null,
]);

                return array_merge(
                    ['status' => 'success'],
                    $counts
                );
            }, 3);

        } catch (Throwable $exception) {
            $this->markFailed(
                $source,
                'Website knowledge synchronization failed'
            );

            Log::warning('AI website knowledge sync failed', [
                'product_id' => $product->id,
                'website_service_type_id' => $serviceTypeId,
                'exception' => get_class($exception),
            ]);

            return ['status' => 'failed'];
        }
    }

    private function syncLocation(
        AiKnowledgeSource $source,
        Product $product,
        int $serviceTypeId,
        array $location
    ): string {
       $validation = $this->validator
    ->validateWebsiteNote($location);

        if (!$validation['valid']) {
            Log::warning('AI website knowledge rejected', [
                'source_id' => $source->id,
                'product_id' => $product->id,
                'location_id' => $location['location_id'] ?? null,
                'issues' => $validation['issues'],
            ]);

            return 'skipped';
        }

        $locationId = (int) $location['location_id'];

        $content = $validation['content'];

        $city = trim(
            (string) ($location['city'] ?? '')
        );

        $locationName = trim(
            (string) ($location['name'] ?? '')
        );

        $title = implode(' - ', array_filter([
            $product->product,
            $city,
            $locationName,
        ]));

        $metadata = [
    'location_name' => $locationName,
    'location_slug' => $location['slug'] ?? null,
    'city_id' => $location['city_id'] ?? null,
    'validation' => $validation['flags'],
        ];

        $hash = hash('sha256', json_encode([
            'title' => $title,
            'city' => $city,
            'content' => $content,
            'metadata' => $metadata,
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        $itemKey = sprintf(
            'website_notes:%d:%d',
            $serviceTypeId,
            $locationId
        );

        $attributes = [
            'source_id' => $source->id,
            'product_id' => $product->id,
            'website_service_type_id' => $serviceTypeId,
            'website_location_id' => $locationId,
            'knowledge_type' => 'location',
            'title' => mb_substr($title, 0, 255),
            'city' => $city !== ''
                ? mb_substr($city, 0, 255)
                : null,
            'language' => 'und',
            'content' => $content,
            'metadata' => $metadata,
            'content_hash' => $hash,
            'verified_at' => now(),
        ];

        $item = AiKnowledgeItem::query()
            ->where('item_key', $itemKey)
            ->lockForUpdate()
            ->first();

        // Automatic publication: content from the trusted, HMAC-authenticated
        // website API that passed validation is published without a manual
        // approval step. approval_status/approved_at record the automatic
        // system validation. Every published version is kept as a revision.
        $published = [
            'approval_status' => 'approved',
            'is_active' => true,
            'approved_at' => now(),
        ];

        if (!$item) {
            $item = new AiKnowledgeItem();
            $item->forceFill(array_merge(
                $attributes,
                $published,
                ['item_key' => $itemKey, 'version' => 1]
            ))->save();

            AiKnowledgeRevision::create([
                'knowledge_item_id' => $item->id,
                'version' => 1,
                'snapshot' => $attributes,
                'change_reason' => 'website_content_created',
            ]);

            return 'created';
        }

        if ($item->content_hash === $hash) {
            $item->forceFill(array_merge(
                ['verified_at' => now()],
                // Re-activate content that is valid again (e.g. after a pending
                // record from the previous manual-approval design).
                $item->is_active && $item->approval_status === 'approved' ? [] : $published
            ))->save();

            return 'unchanged';
        }

        $latestRevision = $item->revisions()
            ->orderByDesc('version')
            ->first();

        $nextVersion = max(
            (int) $item->version,
            (int) ($latestRevision->version ?? 0)
        ) + 1;

        AiKnowledgeRevision::create([
            'knowledge_item_id' => $item->id,
            'version' => $nextVersion,
            'snapshot' => $attributes,
            'change_reason' => 'website_content_changed',
        ]);

        $item->forceFill(array_merge(
            $attributes,
            $published,
            ['version' => $nextVersion]
        ))->save();

        return 'changed';
    }

    /**
     * Restore a previous valid revision. The rollback itself is recorded as a
     * new revision, so history is never rewritten.
     */
    public function rollback(AiKnowledgeItem $item, int $version): bool
    {
        return DB::transaction(function () use ($item, $version) {
            $locked = AiKnowledgeItem::query()
                ->whereKey($item->id)
                ->lockForUpdate()
                ->first();

            if (!$locked) {
                return false;
            }

            $target = AiKnowledgeRevision::query()
                ->where('knowledge_item_id', $locked->id)
                ->where('version', $version)
                ->first();

            if (!$target || !is_array($target->snapshot) || empty($target->snapshot['content'])) {
                return false;
            }

            $snapshot = array_intersect_key($target->snapshot, array_flip([
                'title', 'city', 'language', 'content', 'metadata', 'content_hash', 'source_url',
            ]));

            $nextVersion = (int) AiKnowledgeRevision::query()
                ->where('knowledge_item_id', $locked->id)
                ->max('version') + 1;

            AiKnowledgeRevision::create([
                'knowledge_item_id' => $locked->id,
                'version' => $nextVersion,
                'snapshot' => array_merge($target->snapshot, ['rolled_back_from' => (int) $locked->version]),
                'change_reason' => 'rollback_to_v' . $version,
            ]);

            $locked->forceFill(array_merge($snapshot, [
                'version' => $nextVersion,
                'approval_status' => 'approved',
                'is_active' => true,
                'approved_at' => now(),
                'verified_at' => now(),
            ]))->save();

            return true;
        }, 3);
    }

    private function markFailed(
        AiKnowledgeSource $source,
        string $message
    ): void {
        $source->update([
            'last_synced_at' => now(),
            'next_sync_at' => now()->addMinutes(15),
            'sync_status' => 'failed',
            'last_error' => $message,
        ]);
    }
}