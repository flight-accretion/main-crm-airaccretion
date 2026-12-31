<?php

namespace App\Services\MetaCatalog;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Read-only Meta Graph API client for one product catalog. Only GET requests
 * exist here: nothing is ever created, updated, deleted or batch-edited. The
 * access token is sent only in the Authorization header and is never logged;
 * pagination follows cursors.after, never the token-bearing paging.next URL.
 */
class MetaGraphCatalogClient
{
    /** Graph error codes for throttling (application, user, page, custom-rate). */
    private const RATE_LIMIT_CODES = [4, 17, 32, 613, 80004];

    public function catalogInfo(string $catalogId): array
    {
        return $this->get($this->path($catalogId), ['fields' => 'id,name,product_count']);
    }

    /**
     * @return array{data: array<int, array>, after: ?string}
     */
    public function productsPage(string $catalogId, ?string $after = null): array
    {
        $query = [
            'fields' => implode(',', (array) config('meta_catalog.product_fields', [])),
            'limit' => max(1, min(500, (int) config('meta_catalog.page_size', 100))),
        ];

        if ($after !== null) {
            $query['after'] = $after;
        }

        $payload = $this->get($this->path($catalogId).'/products', $query);
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];

        // A next page exists only when Meta reports one; the cursor alone is
        // present on the last page as well.
        $next = !empty(data_get($payload, 'paging.next')) ? data_get($payload, 'paging.cursors.after') : null;

        return ['data' => $data, 'after' => is_string($next) && $next !== '' ? $next : null];
    }

    /**
     * Meta's own JPEG copies of one product's catalog image (signed links,
     * valid for some days). WhatsApp does not accept the WebP originals.
     * One short attempt: a customer is waiting for the reply.
     *
     * @return string[]
     */
    public function productImageUrls(string $metaProductId, string $retailerId): array
    {
        $product = $this->get($this->path($metaProductId), ['fields' => 'id,retailer_id,image_cdn_urls'], 1, 8);

        if ((string) ($product['retailer_id'] ?? '') !== $retailerId) {
            return [];
        }

        return array_values(array_filter(array_column((array) ($product['image_cdn_urls'] ?? []), 'value'), 'is_string'));
    }

    private function get(string $path, array $query, ?int $attempts = null, ?int $timeout = null): array
    {
        $token = trim((string) config('meta_catalog.access_token'));

        if ($token === '') {
            throw new MetaCatalogException('credentials_missing', 'Meta Catalog access token is not configured.');
        }

        $url = rtrim((string) config('meta_catalog.graph_base_url', 'https://graph.facebook.com'), '/')
            .'/'.trim((string) config('meta_catalog.graph_api_version', 'v27.0'), '/')
            .'/'.ltrim($path, '/');
        $attempts = $attempts ?? max(1, (int) config('meta_catalog.retries', 3));
        $timeout = $timeout ?? max(5, (int) config('meta_catalog.timeout_seconds', 20));

        for ($attempt = 1; ; $attempt++) {
            try {
                $response = Http::timeout($timeout)
                    ->withOptions(['connect_timeout' => min(10, $timeout)])
                    ->acceptJson()
                    ->withToken($token)
                    ->get($url, $query);
            } catch (ConnectionException $exception) {
                if ($attempt >= $attempts) {
                    throw new MetaCatalogException('connection_failed', 'Meta Graph API is unreachable.');
                }

                $this->backoff($attempt);

                continue;
            } catch (Throwable $exception) {
                throw new MetaCatalogException('request_failed', 'Meta Graph API request failed.');
            }

            $payload = $response->json();
            $error = is_array($payload) ? ($payload['error'] ?? null) : null;

            if ($response->successful() && is_array($payload) && $error === null) {
                return $payload;
            }

            $code = (int) data_get($error, 'code', 0);
            $status = $response->status();

            if ($code === 190 || $status === 401) {
                throw new MetaCatalogException('token_invalid', 'Meta Catalog access token is invalid or expired.');
            }

            if ($code === 10 || $code === 200 || ($code >= 200 && $code <= 299) || $status === 403) {
                throw new MetaCatalogException('permission_denied', 'Meta Catalog access is not permitted for this token.');
            }

            $retryable = in_array($code, self::RATE_LIMIT_CODES, true) || $status === 429 || $status >= 500;

            if (!$retryable || $attempt >= $attempts) {
                throw new MetaCatalogException(
                    in_array($code, self::RATE_LIMIT_CODES, true) || $status === 429 ? 'rate_limited' : 'graph_error',
                    'Meta Graph API returned an error (HTTP '.$status.', code '.$code.').'
                );
            }

            $this->backoff($attempt);
        }
    }

    private function path(string $catalogId): string
    {
        if (!preg_match('/^\d{5,30}$/', $catalogId)) {
            throw new MetaCatalogException('invalid_catalog_id', 'Meta Catalog ID is invalid.');
        }

        return $catalogId;
    }

    private function backoff(int $attempt): void
    {
        usleep((int) (500000 * (2 ** ($attempt - 1))));
    }
}
