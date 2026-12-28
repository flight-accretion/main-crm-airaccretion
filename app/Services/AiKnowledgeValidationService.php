<?php

namespace App\Services;

class AiKnowledgeValidationService
{
    public function validateWebsiteNote(array $location): array
    {
        $issues = [];

        $locationId = filter_var(
            $location['location_id'] ?? null,
            FILTER_VALIDATE_INT
        );

        if (!$locationId || $locationId <= 0) {
            $issues[] = 'invalid_location_id';
        }

        $rawContent = $location['ai_note'] ?? null;

        if (
            !is_string($rawContent)
            || !mb_check_encoding($rawContent, 'UTF-8')
        ) {
            return [
                'valid' => false,
                'content' => '',
                'issues' => ['invalid_content'],
                'flags' => [],
            ];
        }

        if (mb_strlen($rawContent) > 50000) {
            return [
                'valid' => false,
                'content' => '',
                'issues' => ['content_too_large'],
                'flags' => [],
            ];
        }

        $content = $this->normalizeContent($rawContent);

        if (mb_strlen($content) < 10) {
            $issues[] = 'insufficient_content';
        }

        if ($this->containsUnsafeInstructions($content)) {
            $issues[] = 'potential_prompt_injection';
        }

        $flags = [
            // Valid content from the trusted website API is published automatically.
            'requires_approval' => false,
            'contains_price_reference' =>
                $this->containsPriceReference($content),
            'pricing_authoritative' => false,
            'availability_authoritative' => false,
            'source_type' => 'website_api',
        ];

        return [
            'valid' => empty($issues),
            'content' => $content,
            'issues' => array_values(array_unique($issues)),
            'flags' => $flags,
        ];
    }

    /**
     * Validation of one n8n Google Drive knowledge item (already schema- and
     * evidence-verified by N8nKnowledgeDocumentParser). Content is untrusted
     * data: normalized, size-bounded and screened for prompt injection. Price
     * mentions are flagged as non-authoritative (current prices come only from
     * the commercial sources, never from website knowledge text).
     */
    public function validateDriveItem(array $item): array
    {
        $title = $item['title'] ?? null;
        $content = $item['content'] ?? null;

        if (!is_string($title) || !is_string($content) || !mb_check_encoding($title.$content, 'UTF-8')) {
            return ['valid' => false, 'title' => '', 'content' => '', 'issues' => ['invalid_content'], 'flags' => []];
        }

        if (mb_strlen($content) > 20000 || mb_strlen($title) > 500) {
            return ['valid' => false, 'title' => '', 'content' => '', 'issues' => ['content_too_large'], 'flags' => []];
        }

        $title = $this->normalizeContent($title);
        $content = $this->normalizeContent($content);
        $issues = [];

        if (mb_strlen($content) < 10 || $title === '') {
            $issues[] = 'insufficient_content';
        }

        $evidence = implode("\n", array_filter((array) data_get($item, 'metadata.evidence', []), 'is_string'));

        if ($this->containsUnsafeInstructions($title."\n".$content."\n".$evidence)) {
            $issues[] = 'potential_prompt_injection';
        }

        return [
            'valid' => empty($issues),
            'title' => mb_substr($title, 0, 255),
            'content' => $content,
            'issues' => $issues,
            'flags' => [
                'contains_price_reference' => $this->containsPriceReference($content),
                'pricing_authoritative' => false,
                'availability_authoritative' => false,
                'source_type' => 'google_drive_n8n',
            ],
        ];
    }

    private function normalizeContent(string $content): string
    {
        $content = html_entity_decode(
            $content,
            ENT_QUOTES | ENT_HTML5,
            'UTF-8'
        );

        $content = preg_replace(
            '~<(script|style|iframe|object|embed)\b[^>]*>.*?</\1\s*>~isu',
            '',
            $content
        ) ?? '';

        $content = preg_replace(
            '~</?(?:p|div|li|br|h[1-6])\b[^>]*>~iu',
            "\n",
            $content
        ) ?? '';

        $content = strip_tags($content);

        $content = preg_replace(
            '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u',
            '',
            $content
        ) ?? '';

        $content = preg_replace(
            '/[ \t]+/u',
            ' ',
            $content
        ) ?? '';

        $content = preg_replace(
            '/\R{3,}/u',
            "\n\n",
            $content
        ) ?? '';

        return trim($content);
    }

    private function containsUnsafeInstructions(
        string $content
    ): bool {
        $patterns = [
            '/ignore\s+(?:all\s+)?(?:previous|prior|system)\s+instructions/iu',
            '/disregard\s+(?:all\s+)?(?:previous|system)\s+instructions/iu',
            '/reveal\s+(?:the\s+)?(?:system\s+prompt|api\s+key|password)/iu',
            '/override\s+(?:the\s+)?(?:system|developer|security)\s+(?:rules|instructions)/iu',
            '/\[(?:INST|SYSTEM|DEVELOPER)\]/iu',
            '/<\|(?:system|assistant|developer)\|>/iu',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $content) === 1) {
                return true;
            }
        }

        return false;
    }

    private function containsPriceReference(
        string $content
    ): bool {
        return preg_match(
            '/(?:₹|INR\b|Rs\.?\s*\d|USD\b|\$\s*\d|रुपये|रुपए|\bprice\b|\bpricing\b|\bcost\b|\bcharges\b|\bdiscount\b)/iu',
            $content
        ) === 1;
    }
}