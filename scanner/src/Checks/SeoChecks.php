<?php
declare(strict_types=1);

namespace SiteDoctor\Checks;

use SiteDoctor\Findings\Finding;
use SiteDoctor\Http\CheckPage;
use SiteDoctor\SiteContext;

final class SeoChecks implements CheckInterface
{
    private const MAX_LINK_HEADS = 20;

    private string $status = 'not_checked';

    public function area(): string
    {
        return 'seo';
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

        $prev = libxml_use_internal_errors(true);
        $doc = new \DOMDocument();
        $html = trim($home->body);
        if ($html !== '') {
            $doc->loadHTML('<?xml encoding="UTF-8">' . $html);
        }
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        $metas = [];
        foreach ($doc->getElementsByTagName('meta') as $m) {
            $name = strtolower(trim($m->getAttribute('name')));
            if ($name !== '') {
                $metas[$name][] = trim($m->getAttribute('content'));
            }
        }

        $noindex = stripos($home->headers['x-robots-tag'] ?? '', 'noindex') !== false;
        foreach ($metas['robots'] ?? [] as $c) {
            if (stripos($c, 'noindex') !== false) {
                $noindex = true;
            }
        }
        if ($noindex) {
            $f[] = new Finding('noindex');
        }

        if ($this->robotsBlocksAll($ctx)) {
            $f[] = new Finding('robots_blocks_all');
        }

        $title = $doc->getElementsByTagName('title')->item(0);
        if ($title === null || trim($title->textContent) === '') {
            $f[] = new Finding('title_missing');
        }
        if (implode('', $metas['description'] ?? []) === '') {
            $f[] = new Finding('meta_description_missing');
        }
        if ($doc->getElementsByTagName('h1')->length === 0) {
            $f[] = new Finding('h1_missing');
        }
        if (!isset($metas['viewport'])) {
            $f[] = new Finding('viewport_missing');
        }

        $found = false;
        $unknown = false;
        foreach (['/wp-sitemap.xml', '/sitemap_index.xml', '/sitemap.xml'] as $p) {
            $r = $ctx->fetch($p);
            if ($r->error !== null || !in_array($r->status, [404, 410], true) || CheckPage::is($r)) {
                // Budget, timeout, a redirect off the site, a firewall or a server error: we do not
                // know. Only a real 404 or 410 says that the file is not there.
                $unknown = true;
            }
            if ($r->error === null && $r->status === 200
                && (stripos($r->body, '<urlset') !== false || stripos($r->body, '<sitemapindex') !== false)) {
                $found = true;
                break;
            }
        }
        if (!$found && $unknown) {
            $f[] = new Finding('sitemap_not_checked');
            $this->status = 'partial';
        } elseif (!$found) {
            $f[] = new Finding('sitemap_missing');
        }

        $broken = $this->brokenLinks($ctx, $home->body);
        if ($broken) {
            $f[] = new Finding('broken_links', implode(', ', array_slice($broken, 0, 5)));
        }
        return $f;
    }

    private function robotsBlocksAll(SiteContext $ctx): bool
    {
        $r = $ctx->fetch('/robots.txt');
        if ($r->error !== null || $r->status !== 200) {
            return false;
        }
        $groups = [];
        $cur = null;
        $inAgents = false;
        foreach (preg_split('/\r\n|\r|\n/', $r->body) ?: [] as $line) {
            $line = trim(preg_replace('/#.*$/', '', $line) ?? '');
            if ($line === '' || !str_contains($line, ':')) {
                continue;
            }
            [$k, $v] = array_map('trim', explode(':', $line, 2));
            $k = strtolower($k);
            if ($k === 'user-agent') {
                if (!$inAgents) {
                    $groups[] = ['agents' => [], 'rules' => []];
                    $cur = array_key_last($groups);
                    $inAgents = true;
                }
                $groups[$cur]['agents'][] = strtolower($v);
            } elseif ($cur !== null && ($k === 'disallow' || $k === 'allow')) {
                $inAgents = false;
                $groups[$cur]['rules'][] = [$k, $v];
            }
        }
        foreach ($groups as $g) {
            if (!in_array('*', $g['agents'], true)) {
                continue;
            }
            $dis = false;
            $allow = false;
            foreach ($g['rules'] as [$k, $v]) {
                $dis = $dis || ($k === 'disallow' && $v === '/');
                $allow = $allow || ($k === 'allow' && $v === '/');
            }
            if ($dis && !$allow) {
                return true;
            }
        }
        return false;
    }

    private function skipLink(string $path): bool
    {
        $q = (string) parse_url($path, PHP_URL_QUERY);
        return $q !== '' && preg_match('/add-to-cart|action=|logout|unsubscribe|delete/i', $q) === 1;
    }

    /** @return list<string> */
    private function brokenLinks(SiteContext $ctx, string $html): array
    {
        preg_match_all('/<a\b[^>]*?\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $html, $m, PREG_SET_ORDER);
        $paths = [];
        foreach ($m as $x) {
            $url = html_entity_decode($x[1] !== '' ? $x[1] : ($x[2] !== '' ? $x[2] : ($x[3] ?? '')));
            $p = SameHost::path($ctx->baseUrl(), $url);
            if ($p !== null && !in_array($p, $paths, true) && !$this->skipLink($p)) {
                $paths[] = $p;
            }
            if (count($paths) >= self::MAX_LINK_HEADS) {
                break;
            }
        }
        $broken = [];
        foreach ($paths as $p) {
            $r = $ctx->headAt($p);
            if ($r->error === null && ($r->status === 404 || $r->status === 410 || $r->status >= 500)) {
                $broken[] = $ctx->origin() . $p;
            }
        }
        return $broken;
    }
}
