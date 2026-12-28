<?php

namespace Tests\Support\Knowledge;

/**
 * Builds documents in the exact n8n collector format verified on all 115
 * production Drive files (schema_version 1): filename hash = source_key
 * suffix, source_content_hash = sha256(source_text), item content_hash =
 * sha256(content), evidence quoted from source_text. Synthetic content only.
 */
trait N8nKnowledgeFixtures
{
    protected function pageHash(string $url): string
    {
        return hash('sha256', 'page:'.$url);
    }

    protected function itemKey(string $label): string
    {
        return 'n8n_website:'.hash('sha256', 'item:'.$label);
    }

    protected function knowledgeItem(string $label, string $type, string $title, string $content, array $evidence, array $overrides = []): array
    {
        $metadata = array_merge([
            'service_name' => null,
            'product_name' => null,
            'evidence' => $evidence,
            'requires_policy_review' => false,
            'commercial_authority' => false,
        ], $overrides['metadata'] ?? []);
        unset($overrides['metadata']);

        return array_merge([
            'item_key' => $this->itemKey($label),
            'knowledge_type' => $type,
            'title' => $title,
            'city' => null,
            'language' => 'en',
            'content' => $content,
            'content_hash' => hash('sha256', $content),
            'product_id' => null,
            'website_service_type_id' => null,
            'website_service_product_id' => null,
            'website_location_id' => null,
            'metadata' => $metadata,
        ], $overrides);
    }

    /**
     * @return array{0: string, 1: string} [file name, JSON body]
     */
    protected function knowledgeDocument(string $url, string $sourceText, array $items, string $status = 'complete', string $fetchedAt = '2026-08-20T10:00:00.000Z', array $overrides = []): array
    {
        $hash = $this->pageHash($url);
        $document = array_merge([
            'schema_version' => 1,
            'source_key' => 'n8n_website:'.$hash,
            'source_type' => 'n8n_website',
            'source_url' => $url,
            'source_title' => 'Test page '.$url,
            'source_content_hash' => hash('sha256', $sourceText),
            'extractor_revision' => str_repeat('a', 64),
            'extractor_model' => 'test-extractor',
            'fetched_at' => $fetchedAt,
            'generated_at' => $fetchedAt,
            'source_text' => $sourceText,
            'validation_status' => 'evidence_checked_candidate',
            'extraction_status' => $status,
            'rejected_item_count' => $status === 'partial' ? 1 : 0,
            'rejection_reasons' => $status === 'partial' ? ['invalid_item_schema' => 1] : [],
            'items' => $items,
        ], $overrides);

        return ['wa-knowledge-'.$hash.'.json', json_encode($document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)];
    }

    protected function reviewDocument(string $url, string $sourceText, array $items = []): array
    {
        $hash = $this->pageHash($url);
        $document = [
            'schema_version' => 1,
            'source_key' => 'n8n_website:'.$hash,
            'source_type' => 'n8n_website_review',
            'source_url' => $url,
            'source_title' => 'Review page',
            'source_content_hash' => hash('sha256', $sourceText),
            'extractor_revision' => str_repeat('a', 64),
            'extractor_model' => 'test-extractor',
            'fetched_at' => '2026-08-20T10:00:00.000Z',
            'generated_at' => '2026-08-20T10:00:00.000Z',
            'source_text' => $sourceText,
            'validation_status' => 'needs_review',
            'extraction_status' => 'review',
            'items' => $items,
        ];

        return ['wa-review-'.$hash.'.json', json_encode($document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)];
    }

    protected function runReport(string $name, string $completedAt, array $results): array
    {
        return ['wa-run-'.$name.'.json', json_encode([
            'schema_version' => 1,
            'completed_at' => $completedAt,
            'run_mode' => $name,
            'run_status' => 'partial_or_failed',
            'coverage' => ['cycle_status' => 'in_progress', 'visited' => count($results), 'remaining' => 300],
            'results' => $results,
        ], JSON_UNESCAPED_SLASHES)];
    }
}
