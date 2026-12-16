<?php
declare(strict_types=1);

namespace SiteDoctor\Tests\Checks;

use PHPUnit\Framework\TestCase;
use SiteDoctor\Checks\SpeedChecks;
use SiteDoctor\Http\Response;
use SiteDoctor\SiteContext;
use SiteDoctor\Tests\Fakes\FakeFetcher;

final class SpeedChecksTest extends TestCase
{
    private const GZ = ['content-encoding' => 'gzip'];

    /** @return array{0:list<string>,1:SpeedChecks,2:FakeFetcher} */
    private function scan(Response $home, array $routes = []): array
    {
        $routes['GET https://x/'] = $home;
        $fetcher = new FakeFetcher($routes);
        $check = new SpeedChecks();
        $out = $check->run(new SiteContext('https://x', $fetcher));
        return [array_map(fn ($x) => $x->id, $out), $check, $fetcher];
    }

    private function home(string $body = '<p>hi</p>', array $extra = [], array $headers = self::GZ): Response
    {
        return Response::make(200, $body, $headers, $extra);
    }

    public function test_clean(): void
    {
        [$ids, $c] = $this->scan($this->home());
        $this->assertSame([], $ids);
        $this->assertSame('checked', $c->status());
        $this->assertSame('speed', $c->area());
        $this->assertFalse($c->needsWordPress());
    }

    public function test_ttfb_thresholds(): void
    {
        $this->assertSame([], $this->scan($this->home('x', ['ttfb' => 1.4]))[0]);
        $this->assertSame(['slow_response'], $this->scan($this->home('x', ['ttfb' => 2.0]))[0]);
        $this->assertSame(['very_slow_response'], $this->scan($this->home('x', ['ttfb' => 3.5]))[0]);
    }

    public function test_html_heavy(): void
    {
        $this->assertSame(['html_heavy'], $this->scan($this->home('x', ['bytes' => 600000]))[0]);
    }

    public function test_too_many_requests(): void
    {
        $body = str_repeat('<script src="/a.js"></script>', 30) . str_repeat('<link rel="stylesheet" href="/a.css">', 30)
            . str_repeat('<img src="/p.png">', 21);
        $ids = $this->scan($this->home($body), ['HEAD https://x/a.css' => Response::make(200, '', ['cache-control' => 'max-age=5'])])[0];
        $this->assertSame(['too_many_requests'], $ids);
        $this->assertSame([], $this->scan($this->home(str_repeat('<img src="data:x">', 80)))[0]);
    }

    public function test_images_large_ignores_other_hosts(): void
    {
        $body = '<img src="https://cdn.other.com/big.jpg"><img src="//CDN.OTHER.com/b.jpg"><img src="/small.jpg">';
        [$ids, , $fetcher] = $this->scan($this->home($body), [
            'HEAD https://x/small.jpg' => Response::make(200, '', ['content-length' => '1000']),
            'HEAD https://cdn.other.com/big.jpg' => Response::make(200, '', ['content-length' => '9999999']),
        ]);
        $this->assertSame([], $ids);
        $this->assertSame(['GET https://x/', 'HEAD https://x/small.jpg'], $fetcher->requested());
    }

    public function test_images_large_found_with_evidence_cap_and_budget(): void
    {
        $body = '';
        $routes = [];
        for ($i = 1; $i <= 25; $i++) {
            $body .= '<img src="/i' . $i . '.jpg">';
            $routes['HEAD https://x/i' . $i . '.jpg'] = Response::make(200, '', ['content-length' => '600000']);
        }
        $body .= '<img src="https://X/abs.jpg">';
        [$ids, , $fetcher] = $this->scan($this->home($body), $routes);
        $this->assertSame(['images_large'], $ids);
        $this->assertCount(11, $fetcher->requested());
    }

    public function test_budget_exhausted_probes_give_no_findings_and_relative_skipped(): void
    {
        $b = Response::make(0, '', [], ['error' => 'request_budget']);
        $body = '<img src="/a.jpg"><script src="/a.js"></script><img src="rel/b.jpg">';
        [$ids, , $f] = $this->scan($this->home($body), ['HEAD https://x/a.jpg' => $b, 'HEAD https://x/a.js' => $b]);
        $this->assertSame([], $ids);
        $this->assertNotContains('HEAD https://x/rel/b.jpg', $f->requested());
    }

    public function test_no_compression(): void
    {
        $this->assertSame(['no_compression'], $this->scan($this->home('x', [], []))[0]);
    }

    public function test_no_cache_headers(): void
    {
        $body = '<script src="/wp-content/a.js?ver=1"></script>';
        $ids = $this->scan($this->home($body), [
            'HEAD https://x/wp-content/a.js?ver=1' => Response::make(200, '', ['cache-control' => 'no-cache']),
        ])[0];
        $this->assertSame(['no_cache_headers'], $ids);
        $ids = $this->scan($this->home($body), [
            'HEAD https://x/wp-content/a.js?ver=1' => Response::make(200, '', ['cache-control' => 'public, max-age=31536000']),
        ])[0];
        $this->assertSame([], $ids);
    }

    public function test_home_error_not_checked(): void
    {
        [$ids, $c, $f] = $this->scan(Response::make(503, '', [], ['ttfb' => 9.0]));
        $this->assertSame([], $ids);
        $this->assertSame('not_checked', $c->status());
        $this->assertSame(1, $f->count());
        [$ids, $c] = $this->scan(Response::make(0, '', [], ['error' => 'timeout']));
        $this->assertSame('not_checked', $c->status());
    }

    public function test_cache_headers_variants(): void
    {
        $body = '<script src="/a.js"></script>';
        foreach ([['cache-control' => 's-maxage=60'], ['cache-control' => 'public, immutable'], ['expires' => 'Wed, 01 Jan 2031 00:00:00 GMT']] as $h) {
            $this->assertSame([], $this->scan($this->home($body), ['HEAD https://x/a.js' => Response::make(200, '', $h)])[0]);
        }
    }

    public function test_data_images_not_counted(): void
    {
        $body = str_repeat('<img src="data:image/gif;base64,AA">', 100) . str_repeat('<img src="data:x" alt="y">', 5);
        $this->assertSame([], $this->scan($this->home($body))[0]);
    }
}
