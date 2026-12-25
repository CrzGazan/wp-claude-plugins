<?php
declare(strict_types=1);

namespace SiteDoctor\Tests\Checks;

use PHPUnit\Framework\TestCase;
use SiteDoctor\Checks\SeoChecks;
use SiteDoctor\Http\Response;
use SiteDoctor\SiteContext;
use SiteDoctor\Tests\Fakes\FakeFetcher;
use SiteDoctor\Tests\Http\CheckPageTest;

final class SeoChecksTest extends TestCase
{
    private const GOOD = '<html><head><title>Hi</title><meta name="description" content="d">'
        . '<meta name="viewport" content="width=device-width"></head><body><h1>Hello</h1></body></html>';

    /** @return array{0:list<string>,1:SeoChecks,2:array<string,string>,3:FakeFetcher} */
    private function scan(Response $home, array $routes = [], bool $sitemap = true): array
    {
        $routes['GET https://x/'] = $home;
        if ($sitemap) {
            $routes += ['GET https://x/wp-sitemap.xml' => Response::make(200, '<urlset></urlset>')];
        }
        $fetcher = new FakeFetcher($routes);
        $check = new SeoChecks();
        $out = $check->run(new SiteContext('https://x', $fetcher));
        $ids = array_map(fn ($x) => $x->id, $out);
        $ev = [];
        foreach ($out as $x) {
            $ev[$x->id] = $x->evidence;
        }
        return [$ids, $check, $ev, $fetcher];
    }

    private function ok(string $body = self::GOOD, array $h = []): Response
    {
        return Response::make(200, $body, $h);
    }

    public function test_clean(): void
    {
        [$ids, $c] = $this->scan($this->ok());
        $this->assertSame([], $ids);
        $this->assertSame('checked', $c->status());
        $this->assertSame('seo', $c->area());
        $this->assertFalse($c->needsWordPress());
    }

    public function test_not_checked_when_home_fails(): void
    {
        foreach ([Response::make(500, 'x'), Response::make(0, '', [], ['error' => 'timeout'])] as $r) {
            [$ids, $c] = $this->scan($r);
            $this->assertSame([], $ids);
            $this->assertSame('not_checked', $c->status());
        }
    }

    public function test_noindex_meta_any_order_and_case(): void
    {
        $b = str_replace('<title>', '<META CONTENT="NoIndex, follow" NAME="Robots"><title>', self::GOOD);
        $this->assertSame(['noindex'], $this->scan($this->ok($b))[0]);
        $this->assertSame([], $this->scan($this->ok(str_replace('<title>', '<meta name="robots" content="index,follow"><title>', self::GOOD)))[0]);
    }

    public function test_noindex_header(): void
    {
        $this->assertSame(['noindex'], $this->scan($this->ok(self::GOOD, ['X-Robots-Tag' => 'noindex, nofollow']))[0]);
    }

    public function test_robots_blocks_all(): void
    {
        $r = ['GET https://x/robots.txt' => Response::make(200, "User-agent: *\nDisallow: /\n")];
        $this->assertSame(['robots_blocks_all'], $this->scan($this->ok(), $r)[0]);
    }

    public function test_robots_disallow_wp_admin_is_fine(): void
    {
        $r = ['GET https://x/robots.txt' => Response::make(200, "User-agent: *\nDisallow: /wp-admin/\nAllow: /wp-admin/admin-ajax.php\n")];
        $this->assertSame([], $this->scan($this->ok(), $r)[0]);
    }

    public function test_robots_group_parsing(): void
    {
        $other = ['GET https://x/robots.txt' => Response::make(200, "User-agent: BadBot\nDisallow: /\n\nUser-agent: *\nDisallow:\n")];
        $this->assertSame([], $this->scan($this->ok(), $other)[0]);
        $allow = ['GET https://x/robots.txt' => Response::make(200, "User-agent: *\nDisallow: /\nAllow: /\n")];
        $this->assertSame([], $this->scan($this->ok(), $allow)[0]);
        $multi = ['GET https://x/robots.txt' => Response::make(200, "User-agent: Googlebot\nUser-agent: *\nDisallow: /  # all\n")];
        $this->assertSame(['robots_blocks_all'], $this->scan($this->ok(), $multi)[0]);
        $missing = ['GET https://x/robots.txt' => Response::make(404, "User-agent: *\nDisallow: /")];
        $this->assertSame([], $this->scan($this->ok(), $missing)[0]);
    }

    public function test_title_missing(): void
    {
        $this->assertSame(['title_missing'], $this->scan($this->ok(str_replace('<title>Hi</title>', '<title> </title>', self::GOOD)))[0]);
        $this->assertSame(['title_missing'], $this->scan($this->ok(str_replace('<title>Hi</title>', '', self::GOOD)))[0]);
    }

    public function test_meta_description_missing(): void
    {
        $b = str_replace('<meta name="description" content="d">', '', self::GOOD);
        $this->assertSame(['meta_description_missing'], $this->scan($this->ok($b))[0]);
        $b = str_replace('content="d"', 'content=""', self::GOOD);
        $this->assertSame(['meta_description_missing'], $this->scan($this->ok($b))[0]);
    }

    public function test_h1_missing(): void
    {
        $this->assertSame(['h1_missing'], $this->scan($this->ok(str_replace('<h1>Hello</h1>', '<h2>Hello</h2>', self::GOOD)))[0]);
    }

    public function test_viewport_missing(): void
    {
        $b = str_replace('<meta name="viewport" content="width=device-width">', '', self::GOOD);
        $this->assertSame(['viewport_missing'], $this->scan($this->ok($b))[0]);
    }

    public function test_sitemap_missing(): void
    {
        [$ids, , , $f] = $this->scan($this->ok(), [], false);
        $this->assertSame(['sitemap_missing'], $ids);
        $this->assertCount(3, array_filter($f->requested(), fn ($r) => str_contains($r, 'sitemap')));
        $r = ['GET https://x/sitemap.xml' => Response::make(200, '<urlset></urlset>')];
        $this->assertSame([], $this->scan($this->ok(), $r, false)[0]);
    }

    public function test_broken_links(): void
    {
        $body = self::GOOD . '<a href="/a">a</a><a href="https://x/b">b</a><a href="/c">c</a><a href="/d">d</a>'
            . '<a href="/e">e</a><a href="/f">f</a><a href="/g">g</a><a href="/ok">ok</a><a href="/blocked">bl</a>'
            . '<a href="https://other.com/z">o</a><a href="mailto:a@b.c">m</a><a href="tel:1">t</a>'
            . '<a href="javascript:void(0)">j</a><a href="#top">h</a><a href="/a">dup</a>';
        $routes = [
            'HEAD https://x/a' => Response::make(404),
            'HEAD https://x/b' => Response::make(410),
            'HEAD https://x/c' => Response::make(500),
            'HEAD https://x/d' => Response::make(503),
            'HEAD https://x/e' => Response::make(404),
            'HEAD https://x/f' => Response::make(404),
            'HEAD https://x/g' => Response::make(404),
            'HEAD https://x/ok' => Response::make(200),
            'HEAD https://x/blocked' => Response::make(405),
        ];
        [$ids, , $ev, $f] = $this->scan($this->ok($body), $routes);
        $this->assertSame(['broken_links'], $ids);
        $this->assertCount(5, explode(', ', $ev['broken_links']));
        $heads = array_filter($f->requested(), fn ($r) => str_starts_with($r, 'HEAD '));
        $this->assertCount(9, $heads);
    }

    public function test_broken_links_405_and_errors_not_broken(): void
    {
        $body = self::GOOD . '<a href="/m">m</a><a href="/e">e</a>';
        $routes = ['HEAD https://x/m' => Response::make(405), 'HEAD https://x/e' => Response::make(0, '', [], ['error' => 'x'])];
        $this->assertSame([], $this->scan($this->ok($body), $routes)[0]);
    }

    public function test_broken_links_caps_at_20(): void
    {
        $body = self::GOOD;
        for ($i = 0; $i < 40; $i++) {
            $body .= '<a href="/p' . $i . '">p</a>';
        }
        [, , , $f] = $this->scan($this->ok($body));
        $heads = array_filter($f->requested(), fn ($r) => str_starts_with($r, 'HEAD '));
        $this->assertCount(20, $heads);
    }

    public function test_sitemap_soft_404_html_is_not_a_sitemap(): void
    {
        // A 200 page that is no sitemap proves nothing, so it is "could not check", not "missing".
        $r = ['GET https://x/wp-sitemap.xml' => Response::make(200, '<html>Not found</html>')];
        $this->assertSame(['sitemap_not_checked'], $this->scan($this->ok(), $r, false)[0]);
        $r = ['GET https://x/sitemap.xml' => Response::make(200, '<sitemapindex></sitemapindex>')];
        $this->assertSame([], $this->scan($this->ok(), $r, false)[0]);
    }

    public function test_budget_exhausted_gives_no_problem_findings(): void
    {
        $b = Response::make(0, '', [], ['error' => 'request_budget']);
        $routes = [
            'GET https://x/wp-sitemap.xml' => $b, 'GET https://x/sitemap_index.xml' => $b, 'GET https://x/sitemap.xml' => $b,
            'HEAD https://x/a' => $b,
        ];
        $this->assertSame(['sitemap_not_checked'], $this->scan($this->ok(self::GOOD . '<a href="/a">a</a>'), $routes, false)[0]);
    }

    public function test_page_relative_links_skipped(): void
    {
        $body = self::GOOD . '<a href="about.html">a</a><a href="../x">b</a><a href="?p=1">c</a>';
        [$ids, , , $f] = $this->scan($this->ok($body));
        $this->assertSame([], $ids);
        $this->assertSame(0, count(array_filter($f->requested(), fn ($r) => str_starts_with($r, 'HEAD '))));
    }

    public function test_action_links_skipped(): void
    {
        $body = self::GOOD . '<a href="/?add-to-cart=3">a</a><a href="/x?Action=del">b</a><a href="/logout">c</a><a href="/?unsubscribe=1">d</a><a href="/?DELETE=1">e</a>';
        [, , , $f] = $this->scan($this->ok($body));
        $heads = array_filter($f->requested(), fn ($r) => str_starts_with($r, 'HEAD '));
        $this->assertSame(['HEAD https://x/logout'], array_values($heads));
    }

    public function test_sitemap_offsite_redirect_is_not_missing(): void
    {
        $off = Response::make(301, '', ['location' => 'https://other.net/sitemap.xml'], ['error' => 'offsite_redirect']);
        $r = ['GET https://x/wp-sitemap.xml' => $off, 'GET https://x/sitemap_index.xml' => $off, 'GET https://x/sitemap.xml' => $off];
        $this->assertSame(['sitemap_not_checked'], $this->scan($this->ok(), $r, false)[0]);
    }

    public function test_sitemap_missing_only_for_404_and_410(): void
    {
        $all = static fn (Response $a): array => [
            'GET https://x/wp-sitemap.xml' => $a, 'GET https://x/sitemap_index.xml' => $a, 'GET https://x/sitemap.xml' => $a,
        ];
        foreach ([404, 410] as $status) {
            [$ids, $c] = $this->scan($this->ok(), $all(Response::make($status)), false);
            $this->assertSame(['sitemap_missing'], $ids, (string) $status);
            $this->assertSame('checked', $c->status());
        }
        foreach ([401, 403, 429, 500, 503] as $status) {
            [$ids, $c] = $this->scan($this->ok(), $all(Response::make($status)), false);
            $this->assertSame(['sitemap_not_checked'], $ids, (string) $status);
            $this->assertSame('partial', $c->status());
        }
        // Some firewalls send their check page with a 404, so the page wins over the status.
        foreach ([200, 404] as $status) {
            $page = Response::make($status, CheckPageTest::IMUNIFY_NEW);
            $this->assertSame(['sitemap_not_checked'], $this->scan($this->ok(), $all($page), false)[0], (string) $status);
        }
    }

    public function test_one_unclear_sitemap_answer_is_enough_for_could_not_check(): void
    {
        $r = ['GET https://x/sitemap_index.xml' => Response::make(403)];
        $this->assertSame(['sitemap_not_checked'], $this->scan($this->ok(), $r, false)[0]);
    }
}
