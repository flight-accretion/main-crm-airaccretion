<?php

namespace App\Services\WhatsApp\MetaCloud;

use InvalidArgumentException;

/**
 * Builds the two native catalog message payloads of the Meta Cloud API.
 *
 * From Meta's "Share products with customers" guide (fetched 2026-12-25):
 * - product: action.catalog_id and action.product_retailer_id required; body
 *   and footer optional.
 * - product_list: header (type text), body and action.catalog_id + at least
 *   one section required; up to 30 products, up to 10 sections.
 * The character limits below (header 60, body 1024, footer 60, section title
 * 24) are Meta's documented interactive-message limits, not repeated on that
 * page; they are enforced conservatively so a rejected send is never caused
 * by length.
 */
class CatalogMessageBuilder
{
    public const TYPE_PRODUCT = 'product';

    public const TYPE_PRODUCT_LIST = 'product_list';

    public const MAX_PRODUCTS = 30;

    public const MAX_BODY = 1024;

    public const MAX_HEADER = 60;

    public const MAX_SECTION_TITLE = 24;

    /**
     * @param string[] $retailerIds verified, ordered, already de-duplicated
     */
    public function build(string $to, string $catalogId, array $retailerIds, string $body, ?string $header = null, ?string $sectionTitle = null): array
    {
        if (!preg_match('/^[1-9][0-9]{7,14}$/', $to)) {
            throw new InvalidArgumentException('Recipient must be an international number without "+".');
        }

        if (!preg_match('/^[0-9]{5,25}$/', $catalogId)) {
            throw new InvalidArgumentException('Catalog ID is invalid.');
        }

        $retailerIds = array_values($retailerIds);

        if ($retailerIds === [] || count($retailerIds) > self::MAX_PRODUCTS) {
            throw new InvalidArgumentException('Between 1 and 30 products are required.');
        }

        if (count(array_unique($retailerIds)) !== count($retailerIds)) {
            throw new InvalidArgumentException('Retailer IDs must be unique.');
        }

        foreach ($retailerIds as $retailerId) {
            if (!self::validRetailerId($retailerId)) {
                throw new InvalidArgumentException('A retailer ID is invalid.');
            }
        }

        $body = trim($body);

        if ($body === '' || mb_strlen($body) > self::MAX_BODY) {
            throw new InvalidArgumentException('Body must contain 1 to 1024 characters.');
        }

        $base = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'interactive',
        ];

        if (count($retailerIds) === 1) {
            return $base + [
                'interactive' => [
                    'type' => self::TYPE_PRODUCT,
                    'body' => ['text' => $body],
                    'action' => [
                        'catalog_id' => $catalogId,
                        'product_retailer_id' => $retailerIds[0],
                    ],
                ],
            ];
        }

        $header = $this->clip((string) $header, self::MAX_HEADER) ?: 'Recommended options';
        $sectionTitle = $this->clip((string) $sectionTitle, self::MAX_SECTION_TITLE) ?: 'Recommended';

        return $base + [
            'interactive' => [
                'type' => self::TYPE_PRODUCT_LIST,
                'header' => ['type' => 'text', 'text' => $header],
                'body' => ['text' => $body],
                'action' => [
                    'catalog_id' => $catalogId,
                    'sections' => [[
                        'title' => $sectionTitle,
                        'product_items' => array_map(
                            fn (string $id) => ['product_retailer_id' => $id],
                            $retailerIds
                        ),
                    ]],
                ],
            ],
        ];
    }

    public static function validRetailerId($value): bool
    {
        return is_string($value)
            && $value !== ''
            && mb_strlen($value) <= 100
            && trim($value) === $value
            && !preg_match('/[\x00-\x1F\x7F]/', $value);
    }

    private function clip(string $value, int $max): string
    {
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');

        return mb_strlen($value) > $max ? rtrim(mb_substr($value, 0, $max - 1)).'…' : $value;
    }
}
