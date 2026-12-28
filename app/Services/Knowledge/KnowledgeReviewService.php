<?php

namespace App\Services\Knowledge;

use App\Models\AiKnowledgeItem;
use App\Models\AiKnowledgeRevision;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Human review of Drive knowledge (OWNER_ROLES / ADMIN_ROLES only, enforced
 * by route middleware). Every decision is a new revision with reviewer and
 * note; history is never rewritten. A decision never refreshes freshness.
 */
class KnowledgeReviewService
{
    public const ACTIONS = ['approve', 'reject', 'retire'];

    public function decide(AiKnowledgeItem $item, string $action, User $reviewer, ?string $note, int $expectedVersion): AiKnowledgeItem
    {
        if (!in_array($action, self::ACTIONS, true)) {
            throw new DomainException('Unknown review action.');
        }

        $note = trim((string) $note);

        if ($action !== 'approve' && $note === '') {
            throw new DomainException('A note is required to reject or retire knowledge.');
        }

        return DB::transaction(function () use ($item, $action, $reviewer, $note, $expectedVersion) {
            $locked = AiKnowledgeItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();

            // Another reviewer (or the sync) changed the item since the page was opened.
            if ((int) $locked->version !== $expectedVersion) {
                throw new DomainException('This item changed since you opened it. Reload and review again.');
            }

            $attributes = $this->decision($locked, $action);

            // A reviewer-assigned scope is part of the fingerprint, so the next
            // sync of unchanged text keeps this decision.
            if (isset($attributes['mapping_status']) && $locked->source && $locked->source->provider === \App\Models\AiKnowledgeSource::PROVIDER_GOOGLE_DRIVE) {
                $attributes['content_hash'] = DriveKnowledgeSyncService::fingerprint(
                    array_merge($locked->getAttributes(), $attributes),
                    (bool) data_get($locked->metadata, 'requires_policy_review')
                );
            }
            $next = max((int) $locked->version, (int) AiKnowledgeRevision::query()->where('knowledge_item_id', $locked->id)->max('version')) + 1;

            AiKnowledgeRevision::create([
                'knowledge_item_id' => $locked->id,
                'version' => $next,
                'snapshot' => [
                    'approval_status' => $attributes['approval_status'],
                    'mapping_status' => $attributes['mapping_status'] ?? $locked->mapping_status,
                    'reviewed_by' => $reviewer->id,
                    'review_note' => $note !== '' ? mb_substr($note, 0, 2000) : null,
                    'previous_status' => $locked->approval_status,
                ],
                'change_reason' => 'review_'.$action,
            ]);

            $locked->forceFill(array_merge($attributes, [
                'version' => $next,
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => now(),
                'review_note' => $note !== '' ? mb_substr($note, 0, 2000) : null,
            ]))->save();

            return $locked;
        }, 3);
    }

    private function decision(AiKnowledgeItem $item, string $action): array
    {
        $isReviewArtifact = str_starts_with((string) $item->item_key, 'review:');

        if ($action === 'reject') {
            if (!in_array($item->approval_status, [AiKnowledgeItem::STATUS_PENDING_REVIEW, AiKnowledgeItem::STATUS_PENDING_MAPPING], true)) {
                throw new DomainException('Only pending items can be rejected.');
            }

            return ['approval_status' => AiKnowledgeItem::STATUS_REJECTED, 'is_active' => false, 'approved_at' => null];
        }

        if ($action === 'retire') {
            if ($item->approval_status !== AiKnowledgeItem::STATUS_APPROVED) {
                throw new DomainException('Only published items can be retired.');
            }

            return ['approval_status' => AiKnowledgeItem::STATUS_RETIRED, 'is_active' => false];
        }

        if ($isReviewArtifact) {
            throw new DomainException('Review documents are never published as customer-facing knowledge.');
        }

        if (!in_array($item->approval_status, [AiKnowledgeItem::STATUS_PENDING_REVIEW, AiKnowledgeItem::STATUS_PENDING_MAPPING], true)) {
            throw new DomainException('Only pending items can be approved.');
        }

        if (in_array($item->mapping_status, [AiKnowledgeItem::MAPPING_MAPPED, AiKnowledgeItem::MAPPING_GLOBAL], true)) {
            return ['approval_status' => AiKnowledgeItem::STATUS_APPROVED, 'is_active' => true, 'approved_at' => now()];
        }

        // Unscoped FAQ/policy and sales guidance may be approved as company-wide.
        // Service and product facts need a verified mapping; a reviewer cannot
        // assign one by guessing.
        if ($item->mapping_status === AiKnowledgeItem::MAPPING_UNMAPPED && in_array($item->knowledge_type, ['faq_policy', 'sales_guidance'], true)) {
            return [
                'approval_status' => AiKnowledgeItem::STATUS_APPROVED,
                'is_active' => true,
                'approved_at' => now(),
                'mapping_status' => AiKnowledgeItem::MAPPING_GLOBAL,
                'scope_level' => 'company',
            ];
        }

        throw new DomainException('This item needs a verified product or service mapping before it can be published.');
    }

    public function canApprove(AiKnowledgeItem $item): bool
    {
        try {
            $this->decision($item, 'approve');

            return true;
        } catch (DomainException $exception) {
            return false;
        }
    }
}
