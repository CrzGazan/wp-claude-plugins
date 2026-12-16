<?php
declare(strict_types=1);

namespace SiteDoctor\Checks;

final class SameHost
{
    /** Returns path (+query) when the URL is on the same host as the base URL, else null. */
    public static function path(string $baseUrl, string $url): ?string
    {
        $url = trim($url);
        if (($pos = strpos($url, '#')) !== false) {
            $url = substr($url, 0, $pos);
        }
        if ($url === '') {
            return null;
        }
        $baseHost = strtolower((string) parse_url($baseUrl, PHP_URL_HOST));
        if (str_starts_with($url, '//')) {
            $url = 'https:' . $url;
        }
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $url) === 1) {
            if (preg_match('#^https?://#i', $url) !== 1) {
                return null;
            }
            $p = parse_url($url);
            if ($p === false || strtolower((string) ($p['host'] ?? '')) !== $baseHost) {
                return null;
            }
            $path = ($p['path'] ?? '') === '' ? '/' : $p['path'];
            return $path . (isset($p['query']) ? '?' . $p['query'] : '');
        }
        return $url[0] === '/' ? $url : null;
    }
}
