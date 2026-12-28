<?php

namespace App\Services\Knowledge;

/**
 * Deterministic canonical form of a website URL used as a mapping key:
 * https, lower-case host without "www.", path as published (no ".php"
 * stripping: "/x" and "/x.php" are distinct pages on the website), no
 * trailing slash, no query string or fragment. Returns null for anything
 * that is not an absolute http(s) URL.
 */
class WebsiteUrl
{
    public static function canonical(?string $url): ?string
    {
        $url = trim((string) $url);

        if ($url === '' || mb_strlen($url) > 2000) {
            return null;
        }

        $parts = parse_url($url);

        if (!is_array($parts) || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || empty($parts['host'])) {
            return null;
        }

        $host = strtolower($parts['host']);
        $host = str_starts_with($host, 'www.') ? substr($host, 4) : $host;
        $path = rtrim(rawurldecode($parts['path'] ?? ''), '/');

        return 'https://'.$host.($path === '' ? '' : $path);
    }

    /** Last path segment without extension, e.g. "bay-star-goa-yacht". */
    public static function slug(?string $url): ?string
    {
        $canonical = self::canonical($url);

        if ($canonical === null) {
            return null;
        }

        $path = (string) parse_url($canonical, PHP_URL_PATH);
        $segment = basename($path);
        $segment = preg_replace('/\.php$/i', '', $segment) ?? '';

        return $segment !== '' ? strtolower($segment) : null;
    }
}
