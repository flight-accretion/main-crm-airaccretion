<?php

namespace App\Services\Knowledge;

use Carbon\Carbon;
use Throwable;

/**
 * Parses and verifies the actual n8n Website Knowledge Collector output
 * (schema_version 1), as observed on all files of crm_knowledge_base:
 *
 * - wa-knowledge-<sha256>.json  knowledge document (source_type n8n_website)
 * - wa-review-<sha256>.json     review artifact (source_type n8n_website_review)
 * - wa-run-<name>.json          run report (overwritten after each batch)
 * - wa-verify-<sha256>.json      durable per-page verification ledger entry
 *                                (docs/n8n-knowledge-verification-ledger-proposal.md, option A)
 *
 * The filename kind and the content must agree. All document text is
 * untrusted data: it is verified and normalized, never treated as instructions.
 * No AI is used here.
 */
class N8nKnowledgeDocumentParser
{
    public const KIND_KNOWLEDGE = 'knowledge';

    public const KIND_REVIEW = 'review';

    public const KIND_RUN_REPORT = 'run_report';

    public const KIND_VERIFICATION = 'verification';

    public const KIND_UNKNOWN = 'unknown';

    public const KNOWLEDGE_TYPES = ['company', 'service', 'product', 'faq_policy', 'sales_guidance'];

    public const EXTRACTION_STATUSES = ['complete', 'partial', 'failed', 'incomplete'];

    /** Run-report page statuses that prove the page was fetched and its hash checked. */
    public const VERIFIED_RUN_STATUSES = [
        'created', 'updated', 'unchanged', 'unchanged_partial', 'partial_saved', 'complete_saved',
    ];

    public function kindFromFileName(string $name): string
    {
        if (preg_match('/^wa-knowledge-[0-9a-f]{64}\.json$/', $name)) {
            return self::KIND_KNOWLEDGE;
        }

        if (preg_match('/^wa-review-[0-9a-f]{64}\.json$/', $name)) {
            return self::KIND_REVIEW;
        }

        if (preg_match('/^wa-verify-[0-9a-f]{64}\.json$/', $name)) {
            return self::KIND_VERIFICATION;
        }

        if (preg_match('/^wa-run-[a-z0-9_-]{1,80}\.json$/', $name)) {
            return self::KIND_RUN_REPORT;
        }

        return self::KIND_UNKNOWN;
    }

    /**
     * @return array{valid: bool, kind: string, errors: array<int, string>, document: ?array, items: array<int, array>, rejected_items: array<string, int>}
     */
    public function parse(string $fileName, string $body): array
    {
        $kind = $this->kindFromFileName($fileName);
        $result = ['valid' => false, 'kind' => $kind, 'errors' => [], 'document' => null, 'items' => [], 'rejected_items' => []];

        if ($kind === self::KIND_UNKNOWN) {
            $result['errors'][] = 'unknown_file_name';

            return $result;
        }

        if (!mb_check_encoding($body, 'UTF-8')) {
            $result['errors'][] = 'invalid_encoding';

            return $result;
        }

        try {
            $document = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (Throwable $exception) {
            $result['errors'][] = 'invalid_json';

            return $result;
        }

        if (!is_array($document) || array_is_list($document)) {
            $result['errors'][] = 'invalid_document';

            return $result;
        }

        if (($document['schema_version'] ?? null) !== 1) {
            $result['errors'][] = 'unsupported_schema_version';

            return $result;
        }

        if ($kind === self::KIND_VERIFICATION) {
            return $this->parseVerification($fileName, $document, $result);
        }

        return $kind === self::KIND_RUN_REPORT
            ? $this->parseRunReport($document, $result)
            : $this->parseSourceDocument($fileName, $kind, $document, $result);
    }

    private function parseSourceDocument(string $fileName, string $kind, array $document, array $result): array
    {
        $errors = [];
        $expectedType = $kind === self::KIND_REVIEW ? 'n8n_website_review' : 'n8n_website';

        if (($document['source_type'] ?? null) !== $expectedType) {
            $errors[] = 'kind_content_mismatch';
        }

        $sourceKey = (string) ($document['source_key'] ?? '');
        $suffix = substr($fileName, strlen($kind === self::KIND_REVIEW ? 'wa-review-' : 'wa-knowledge-'), 64);

        if (!preg_match('/^n8n_website:[0-9a-f]{64}$/', $sourceKey) || $sourceKey !== 'n8n_website:'.$suffix) {
            $errors[] = 'source_key_mismatch';
        }

        $sourceText = $document['source_text'] ?? null;
        $sourceHash = (string) ($document['source_content_hash'] ?? '');

        if (!is_string($sourceText) || $sourceText === '' || !preg_match('/^[0-9a-f]{64}$/', $sourceHash)) {
            $errors[] = 'source_text_missing';
        } elseif (!hash_equals($sourceHash, hash('sha256', $sourceText))) {
            $errors[] = 'source_hash_mismatch';
        }

        $sourceUrl = (string) ($document['source_url'] ?? '');

        if (WebsiteUrl::canonical($sourceUrl) === null) {
            $errors[] = 'invalid_source_url';
        }

        foreach (['fetched_at', 'generated_at'] as $field) {
            if ($this->timestamp($document[$field] ?? null) === null) {
                $errors[] = 'invalid_'.$field;
            }
        }

        $status = $document['extraction_status'] ?? null;

        if ($kind === self::KIND_KNOWLEDGE && !in_array($status, self::EXTRACTION_STATUSES, true)) {
            $errors[] = 'invalid_extraction_status';
        }

        if (!is_array($document['items'] ?? null) || !array_is_list($document['items'])) {
            $errors[] = 'invalid_items';
        }

        if ($errors) {
            $result['errors'] = $errors;

            return $result;
        }

        $normalizedSource = self::normalizeForEvidence($sourceText);
        $seen = [];

        foreach ($document['items'] as $item) {
            $reason = $this->itemRejectionReason($item, $normalizedSource);

            if ($reason === null && isset($seen[$item['item_key']])) {
                $reason = 'duplicate_item_key';
            }

            if ($reason !== null) {
                $result['rejected_items'][$reason] = ($result['rejected_items'][$reason] ?? 0) + 1;

                continue;
            }

            $seen[$item['item_key']] = true;
            $result['items'][] = $item;
        }

        $result['valid'] = true;
        $result['document'] = [
            'source_key' => $sourceKey,
            'source_type' => $document['source_type'],
            'source_url' => $sourceUrl,
            'source_title' => is_string($document['source_title'] ?? null) ? mb_substr($document['source_title'], 0, 255) : null,
            'source_content_hash' => $sourceHash,
            'source_text' => $sourceText,
            'extractor_revision' => is_string($document['extractor_revision'] ?? null) ? mb_substr($document['extractor_revision'], 0, 128) : null,
            'extractor_model' => is_string($document['extractor_model'] ?? null) ? mb_substr($document['extractor_model'], 0, 120) : null,
            'fetched_at' => $this->timestamp($document['fetched_at']),
            'generated_at' => $this->timestamp($document['generated_at']),
            'validation_status' => is_string($document['validation_status'] ?? null) ? $document['validation_status'] : null,
            'extraction_status' => $kind === self::KIND_REVIEW ? 'review' : $status,
            'rejected_item_count' => (int) ($document['rejected_item_count'] ?? 0),
            'rejection_reasons' => is_array($document['rejection_reasons'] ?? null) ? $document['rejection_reasons'] : [],
        ];

        return $result;
    }

    private function itemRejectionReason($item, string $normalizedSource): ?string
    {
        if (!is_array($item)) {
            return 'invalid_item';
        }

        if (!preg_match('/^n8n_website:[0-9a-f]{64}$/', (string) ($item['item_key'] ?? ''))) {
            return 'invalid_item_key';
        }

        if (!in_array($item['knowledge_type'] ?? null, self::KNOWLEDGE_TYPES, true)) {
            return 'invalid_knowledge_type';
        }

        if (!is_string($item['title'] ?? null) || trim($item['title']) === '' || !is_string($item['content'] ?? null) || trim($item['content']) === '') {
            return 'missing_text';
        }

        if (!hash_equals((string) ($item['content_hash'] ?? ''), hash('sha256', $item['content']))) {
            return 'content_hash_mismatch';
        }

        foreach (['product_id', 'website_service_type_id', 'website_service_product_id', 'website_location_id'] as $field) {
            $value = $item[$field] ?? null;

            if ($value === null) {
                continue;
            }

            $valid = $field === 'product_id'
                ? is_string($value) && preg_match('/^[0-9a-f-]{36}$/i', $value)
                : is_int($value) && $value > 0;

            if (!$valid) {
                return 'invalid_identifier';
            }
        }

        $metadata = $item['metadata'] ?? null;

        if (!is_array($metadata) || !is_bool($metadata['requires_policy_review'] ?? null) || !is_bool($metadata['commercial_authority'] ?? null)) {
            return 'invalid_metadata';
        }

        $evidence = $metadata['evidence'] ?? null;

        if (!is_array($evidence) || $evidence === []) {
            return 'evidence_missing';
        }

        foreach ($evidence as $quote) {
            if (!is_string($quote) || trim($quote) === '' || !str_contains($normalizedSource, self::normalizeForEvidence($quote))) {
                return 'evidence_not_in_source';
            }
        }

        return null;
    }

    /**
     * One durable ledger entry: evidence that this exact page version (Drive
     * file + source_content_hash) was fetched and verified again. Mapped onto
     * the run-report shape so the same strict matching applies, with the
     * source key bound as well. The file name must carry the page hash, and a
     * verification time in the future is rejected.
     */
    private function parseVerification(string $fileName, array $document, array $result): array
    {
        $suffix = substr($fileName, strlen('wa-verify-'), 64);
        $hash = (string) ($document['source_content_hash'] ?? '');
        $sourceKey = (string) ($document['source_key'] ?? '');
        $fileId = (string) ($document['drive_file_id'] ?? '');
        $verifiedAt = $this->timestamp($document['verified_at'] ?? null);

        if (!preg_match('/^[0-9a-f]{64}$/', $hash) || $hash !== $suffix) {
            $result['errors'][] = 'hash_mismatch';
        }

        if (!preg_match('/^n8n_website:[0-9a-f]{64}$/', $sourceKey)) {
            $result['errors'][] = 'invalid_source_key';
        }

        if (!preg_match('/^[A-Za-z0-9_-]{10,}$/', $fileId)) {
            $result['errors'][] = 'invalid_drive_file_id';
        }

        if (!in_array($document['status'] ?? null, self::VERIFIED_RUN_STATUSES, true)) {
            $result['errors'][] = 'unverified_status';
        }

        if ($verifiedAt === null || $verifiedAt->greaterThan(now()->addMinutes(5))) {
            $result['errors'][] = 'invalid_verified_at';
        }

        if ($result['errors'] !== []) {
            return $result;
        }

        $result['valid'] = true;
        $result['document'] = [
            'completed_at' => $verifiedAt,
            'run_mode' => 'verification_ledger',
            'execution_id' => is_scalar($document['execution_id'] ?? null) ? (string) $document['execution_id'] : null,
            'extractor_revision' => is_string($document['extractor_revision'] ?? null) ? $document['extractor_revision'] : null,
            'entries' => [[
                'url' => null,
                'status' => $document['status'],
                'source_key' => $sourceKey,
                'source_hash' => $hash,
                'drive_file_id' => $fileId,
                'verified_at' => $verifiedAt,
            ]],
        ];

        return $result;
    }

    private function parseRunReport(array $document, array $result): array
    {
        if (!is_array($document['results'] ?? null) || !array_is_list($document['results'])) {
            $result['errors'][] = 'invalid_results';

            return $result;
        }

        $completedAt = $this->timestamp($document['completed_at'] ?? null);

        if ($completedAt === null) {
            $result['errors'][] = 'invalid_completed_at';

            return $result;
        }

        $entries = [];

        foreach ($document['results'] as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $verifiedAt = $this->timestamp($entry['verified_at'] ?? null);
            $hash = (string) ($entry['source_hash'] ?? '');
            $fileId = (string) ($entry['drive_file_id'] ?? '');

            // Only page-level evidence of a successful fetch with a checked hash
            // counts. The overall run_status is not used: n8n reports
            // partial_or_failed even for healthy batches.
            if (
                !in_array($entry['status'] ?? null, self::VERIFIED_RUN_STATUSES, true)
                || $verifiedAt === null
                || !preg_match('/^[0-9a-f]{64}$/', $hash)
                || !preg_match('/^[A-Za-z0-9_-]{10,}$/', $fileId)
                || $verifiedAt->greaterThan($completedAt->copy()->addMinutes(5))
            ) {
                continue;
            }

            $entries[] = [
                'url' => WebsiteUrl::canonical((string) ($entry['url'] ?? '')),
                'status' => $entry['status'],
                'source_hash' => $hash,
                'drive_file_id' => $fileId,
                'verified_at' => $verifiedAt,
            ];
        }

        $result['valid'] = true;
        $result['document'] = [
            'completed_at' => $completedAt,
            'run_mode' => is_string($document['run_mode'] ?? null) ? $document['run_mode'] : null,
            'execution_id' => is_scalar($document['execution_id'] ?? null) ? (string) $document['execution_id'] : null,
            'extractor_revision' => is_string($document['extractor_revision'] ?? null) ? $document['extractor_revision'] : null,
            'entries' => $entries,
        ];

        return $result;
    }

    public static function normalizeForEvidence(string $text): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $text) ?? ''));
    }

    private function timestamp($value): ?Carbon
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/', $value)) {
            return null;
        }

        try {
            // Stored as wall-clock text: convert to the application timezone so
            // the instant survives a database round trip unchanged.
            $time = Carbon::parse($value)->setTimezone(config('app.timezone'));
        } catch (Throwable $exception) {
            return null;
        }

        // Collector timestamps from the future are not trusted as verification.
        return $time->greaterThan(now()->addMinutes(10)) ? null : $time;
    }
}
