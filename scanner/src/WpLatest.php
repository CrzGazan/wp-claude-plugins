<?php
declare(strict_types=1);

namespace SiteDoctor;

use SiteDoctor\Http\FetcherInterface;

final class WpLatest
{
    private const URL = 'https://api.wordpress.org/core/version-check/1.7/';
    private const TTL = 43200;

    public function __construct(private FetcherInterface $fetcher, private string $cacheFile)
    {
    }

    public function version(): ?string
    {
        $raw = @file_get_contents($this->cacheFile);
        $cached = $raw === false ? null : json_decode($raw, true);
        if (is_array($cached) && isset($cached['t'], $cached['v']) && is_int($cached['t'])
            && is_string($cached['v']) && time() - $cached['t'] < self::TTL) {
            return $cached['v'];
        }

        $r = $this->fetcher->get(self::URL);
        if ($r->error !== null || $r->status !== 200) {
            return null;
        }
        $json = json_decode($r->body, true);
        $v = is_array($json) ? ($json['offers'][0]['current'] ?? null) : null;
        if (!is_string($v) || preg_match('/^\d+(\.\d+)+$/', $v) !== 1) {
            return null;
        }
        @file_put_contents($this->cacheFile, json_encode(['t' => time(), 'v' => $v]), LOCK_EX);
        return $v;
    }
}
