<?php

namespace App\Services\WhatsApp\MetaCloud;

use App\Models\MetaCatalogProduct;

/**
 * Readable CRM text for a customer's catalog cart/order submission.
 *
 * An order message only expresses buying intent. It never confirms a booking,
 * a payment, a slot or a sale, and the text says so for the sales team.
 */
class CatalogOrderSummary
{
    public function fromOrder(array $order): string
    {
        $items = is_array($order['product_items'] ?? null) ? array_slice($order['product_items'], 0, 30) : [];
        $retailerIds = array_values(array_filter(array_map(
            fn ($item) => is_array($item) && is_string($item['product_retailer_id'] ?? null) ? $item['product_retailer_id'] : null,
            $items
        )));

        $names = $retailerIds === []
            ? collect()
            : MetaCatalogProduct::query()
                ->whereIn('retailer_id', $retailerIds)
                ->when(config('meta_catalog.catalog_id'), fn ($query, $catalogId) => $query->where('catalog_id', (string) $catalogId))
                ->pluck('name', 'retailer_id');

        $lines = [];

        foreach ($items as $item) {
            if (!is_array($item) || !is_string($item['product_retailer_id'] ?? null)) {
                continue;
            }

            $quantity = max(1, (int) ($item['quantity'] ?? 1));
            $lines[] = '• '.mb_substr((string) ($names[$item['product_retailer_id']] ?? 'Catalog item'), 0, 100).' × '.$quantity;
        }

        $note = is_string($order['text'] ?? null) && trim($order['text']) !== ''
            ? "\nCustomer note: ".mb_substr(trim($order['text']), 0, 500)
            : '';

        return '[Catalog order request – buying intent only, not a confirmed booking or payment]'
            ."\n".($lines === [] ? '• (no items)' : implode("\n", $lines))
            .$note;
    }
}
