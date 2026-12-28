<?php

namespace App\Services\WhatsApp;

use App\Services\Knowledge\WebsiteUrl;
use Illuminate\Support\Collection;

/**
 * Understands links customers send, without fetching anything.
 *
 * A link to Accretion Aviation's own website is matched against the website
 * catalog data already loaded for this reply (exact canonical URL, then the
 * page slug), so the AI knows which product the customer means. Any other
 * link is reported as "not opened": the CRM never fetches customer-supplied
 * URLs, so there is no SSRF, private-network or redirect exposure.
 */
class CustomerLinkResolver
{
    private const OWN_HOSTS = ['accretionaviation.com'];

    private const MAX_LINKS = 3;

    /**
     * @param array $catalogIndex WhatsAppAiReplyGuardService::catalogIndex()
     * @return string[] one line per link, empty when there are none
     */
    public function describe(Collection $messages, array $catalogIndex): array
    {
        $urls = [];

        foreach ($messages as $message) {
            preg_match_all('~https?://[^\s<>"\']{3,500}~iu', (string) ($message->body ?? ''), $matches);

            foreach ($matches[0] ?? [] as $url) {
                $urls[] = rtrim($url, '.,;:!?)]}');
            }
        }

        $lines = [];

        foreach (array_slice(array_values(array_unique($urls)), 0, self::MAX_LINKS) as $url) {
            $canonical = WebsiteUrl::canonical($url);
            $host = $canonical ? (string) parse_url($canonical, PHP_URL_HOST) : '';

            if ($canonical === null || !$this->ownHost($host)) {
                $lines[] = 'External link (not opened by the CRM): ask what the customer wants to know about it.';

                continue;
            }

            $match = $this->match($canonical, $catalogIndex);

            $lines[] = $match === null
                ? 'Accretion Aviation website link that is not in the current catalog data: ask which service the customer means.'
                : 'Accretion Aviation website link for "'.mb_substr($match['name'], 0, 120).'"'
                    .($match['city'] !== '' ? ' in '.mb_substr($match['city'], 0, 60) : '')
                    .' (website_service_product_id '.$match['id'].').';
        }

        return $lines;
    }

    private function ownHost(string $host): bool
    {
        foreach (self::OWN_HOSTS as $own) {
            if ($host === $own || str_ends_with($host, '.'.$own)) {
                return true;
            }
        }

        return false;
    }

    /** @return array{id: int, name: string, city: string}|null */
    private function match(string $canonical, array $catalogIndex): ?array
    {
        $slug = WebsiteUrl::slug($canonical);
        $bySlug = [];

        foreach ((array) ($catalogIndex['services'] ?? []) as $id => $service) {
            foreach ((array) ($service['urls'] ?? []) as $url) {
                $known = WebsiteUrl::canonical((string) $url);

                if ($known === $canonical) {
                    return ['id' => (int) $id, 'name' => (string) ($service['name'] ?? ''), 'city' => (string) ($service['city'] ?? '')];
                }

                if ($slug !== null && $known !== null && WebsiteUrl::slug($known) === $slug) {
                    $bySlug[(int) $id] = ['id' => (int) $id, 'name' => (string) ($service['name'] ?? ''), 'city' => (string) ($service['city'] ?? '')];
                }
            }
        }

        // A slug shared by several products is ambiguous: no guess.
        return count($bySlug) === 1 ? reset($bySlug) : null;
    }
}
