<?php
declare(strict_types=1);

namespace SiteDoctor\Checks;

use SiteDoctor\Findings\Finding;
use SiteDoctor\SiteContext;

final class SpeedChecks implements CheckInterface
{
    private const MAX_IMAGE_HEADS = 10;
    private const BIG_IMAGE = 512000;

    private string $status = 'not_checked';

    public function area(): string
    {
        return 'speed';
    }

    public function needsWordPress(): bool
    {
        return false;
    }

    public function status(): string
    {
        return $this->status;
    }

    public function run(SiteContext $ctx): array
    {
        $this->status = 'not_checked';
        $home = $ctx->home();
        if ($home->error !== null || $home->status >= 400) {
            return [];
        }
        $this->status = 'checked';
        $f = [];
        $html = $home->body;

        if ($home->ttfb > 3.0) {
            $f[] = new Finding('very_slow_response', number_format($home->ttfb, 1) . ' s');
        } elseif ($home->ttfb > 1.5) {
            $f[] = new Finding('slow_response', number_format($home->ttfb, 1) . ' s');
        }
        if ($home->bytes > 512000) {
            $f[] = new Finding('html_heavy', (string) $home->bytes . ' bytes');
        }

        $scripts = $this->matchAll('/<script\b[^>]*\bsrc\s*=\s*["\']?([^"\'\s>]+)/i', $html);
        $styles = $this->matchAll('/<link\b(?=[^>]*\brel\s*=\s*["\']?stylesheet)[^>]*\bhref\s*=\s*["\']?([^"\'\s>]+)/i', $html);
        $total = preg_match_all('/<script\b[^>]*\bsrc\s*=/i', $html)
            + preg_match_all('/<link\b[^>]*\brel\s*=\s*["\']?stylesheet/i', $html)
            + preg_match_all('/<img\b(?![^>]*\bsrc\s*=\s*["\']?data:)/i', $html);
        if ($total > 80) {
            $f[] = new Finding('too_many_requests', (string) $total);
        }

        $images = [];
        foreach ($this->matchAll('/<img\b[^>]*?\bsrc\s*=\s*["\']?([^"\'\s>]+)/i', $html) as $src) {
            $p = SameHost::path($ctx->baseUrl(), $src);
            if ($p !== null && !in_array($p, $images, true)) {
                $images[] = $p;
            }
        }
        $big = [];
        foreach (array_slice($images, 0, self::MAX_IMAGE_HEADS) as $p) {
            $r = $ctx->headAt($p);
            if ($r->error === null && $r->status < 400 && (int) ($r->headers['content-length'] ?? 0) > self::BIG_IMAGE) {
                $big[] = $p;
            }
        }
        if ($big) {
            $f[] = new Finding('images_large', implode(', ', array_slice($big, 0, 3)));
        }

        if (!isset($home->headers['content-encoding'])) {
            $f[] = new Finding('no_compression');
        }

        $asset = null;
        foreach (array_merge($styles, $scripts) as $u) {
            $p = SameHost::path($ctx->baseUrl(), $u);
            if ($p !== null && preg_match('/\.(css|js)$/i', (string) parse_url($p, PHP_URL_PATH)) === 1) {
                $asset = $p;
                break;
            }
        }
        if ($asset !== null) {
            $r = $ctx->headAt($asset);
            $cc = strtolower($r->headers['cache-control'] ?? '');
            $cached = preg_match('/\b(max-age|s-maxage|immutable)\b/', $cc) === 1 || isset($r->headers['expires']);
            if ($r->error === null && $r->status < 400 && !$cached) {
                $f[] = new Finding('no_cache_headers', $asset);
            }
        }
        return $f;
    }

    /** @return list<string> */
    private function matchAll(string $re, string $html): array
    {
        preg_match_all($re, $html, $m);
        return array_map('html_entity_decode', $m[1]);
    }
}
