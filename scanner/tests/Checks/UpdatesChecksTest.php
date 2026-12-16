<?php
declare(strict_types=1);

namespace SiteDoctor\Tests\Checks;

use PHPUnit\Framework\TestCase;
use SiteDoctor\Checks\UpdatesChecks;
use SiteDoctor\Http\Response;
use SiteDoctor\SiteContext;
use SiteDoctor\Tests\Fakes\FakeFetcher;
use SiteDoctor\WpLatest;

final class UpdatesChecksTest extends TestCase
{
    private const API = 'GET https://api.wordpress.org/core/version-check/1.7/';
    private string $cache;

    protected function setUp(): void
    {
        $this->cache = sys_get_temp_dir() . '/sd-latest-' . bin2hex(random_bytes(4)) . '.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->cache);
    }

    private function api(string $v = '6.7.1'): Response
    {
        return Response::make(200, json_encode(['offers' => [['current' => $v]]]));
    }

    private function meta(string $v): Response
    {
        return Response::make(200, '<meta name="generator" content="WordPress ' . $v . '" />');
    }

    /** @return array{0:list<string>,1:UpdatesChecks} */
    private function scan(array $routes): array
    {
        $fetcher = new FakeFetcher($routes);
        $check = new UpdatesChecks(new WpLatest($fetcher, $this->cache));
        $out = $check->run(new SiteContext('https://x', $fetcher));
        return [array_map(fn ($x) => $x->id, $out), $check];
    }

    public function test_major_outdated(): void
    {
        [$ids, $c] = $this->scan(['GET https://x/' => $this->meta('6.4.3'), self::API => $this->api()]);
        $this->assertSame(['wp_outdated_major'], $ids);
        $this->assertSame('partial', $c->status());
    }

    public function test_minor_outdated(): void
    {
        [$ids] = $this->scan(['GET https://x/' => $this->meta('6.7.0'), self::API => $this->api()]);
        $this->assertSame(['wp_outdated_minor'], $ids);
    }

    public function test_one_minor_release_behind_is_yellow(): void
    {
        [$ids] = $this->scan(['GET https://x/' => $this->meta('6.6.2'), self::API => $this->api()]);
        $this->assertSame(['wp_outdated_minor'], $ids);
    }

    public function test_two_releases_across_first_number_is_red(): void
    {
        [$ids] = $this->scan(['GET https://x/' => $this->meta('5.8'), self::API => $this->api('6.0')]);
        $this->assertSame(['wp_outdated_major'], $ids);
    }

    public function test_meta_content_before_name(): void
    {
        [$ids] = $this->scan(['GET https://x/' => Response::make(200, '<meta content="WordPress 6.4.3" name="generator">'), self::API => $this->api()]);
        $this->assertSame(['wp_outdated_major'], $ids);
    }

    public function test_current_no_finding(): void
    {
        [$ids, $c] = $this->scan(['GET https://x/' => $this->meta('6.7.1'), self::API => $this->api()]);
        $this->assertSame([], $ids);
        $this->assertSame('partial', $c->status());
    }

    public function test_no_version_not_checked(): void
    {
        [$ids, $c] = $this->scan(['GET https://x/' => Response::make(200, '<html></html>'), self::API => $this->api()]);
        $this->assertSame([], $ids);
        $this->assertSame('not_checked', $c->status());
    }

    public function test_version_from_readme(): void
    {
        [$ids] = $this->scan([
            'GET https://x/' => Response::make(200, '<html></html>'),
            'GET https://x/readme.html' => Response::make(200, '<h1>WordPress</h1> Version 6.4.3'),
            self::API => $this->api(),
        ]);
        $this->assertSame(['wp_outdated_major'], $ids);
    }

    public function test_soft_404_readme_gives_no_version(): void
    {
        [$ids, $c] = $this->scan([
            'GET https://x/' => Response::make(200, '<html></html>'),
            'GET https://x/readme.html' => Response::make(200, 'Not found. Version 1.2 of our shop'),
            self::API => $this->api(),
        ]);
        $this->assertSame([], $ids);
        $this->assertSame('not_checked', $c->status());
    }

    public function test_home_error_not_checked(): void
    {
        [$ids, $c] = $this->scan(['GET https://x/' => Response::make(503, '<meta name="generator" content="WordPress 5.0">'), self::API => $this->api()]);
        $this->assertSame([], $ids);
        $this->assertSame('not_checked', $c->status());
    }

    public function test_api_failure_not_checked(): void
    {
        [$ids, $c] = $this->scan(['GET https://x/' => $this->meta('6.4.3'), self::API => Response::make(200, 'nope')]);
        $this->assertSame([], $ids);
        $this->assertSame('not_checked', $c->status());
        $this->assertSame('updates', $c->area());
        $this->assertTrue($c->needsWordPress());
    }

    public function test_latest_cached(): void
    {
        $fetcher = new FakeFetcher([self::API => $this->api()]);
        $l = new WpLatest($fetcher, $this->cache);
        $this->assertSame('6.7.1', $l->version());
        $this->assertSame('6.7.1', $l->version());
        $this->assertSame('6.7.1', (new WpLatest($fetcher, $this->cache))->version());
        $this->assertSame(1, $fetcher->count());
    }

    public function test_expired_cache_refetches(): void
    {
        file_put_contents($this->cache, json_encode(['t' => time() - 13 * 3600, 'v' => '1.0']));
        $fetcher = new FakeFetcher([self::API => $this->api()]);
        $this->assertSame('6.7.1', (new WpLatest($fetcher, $this->cache))->version());
        $this->assertSame(1, $fetcher->count());
    }

    public function test_x9_to_next_major_counts_as_one_release(): void
    {
        [$ids] = $this->scan(['GET https://x/' => $this->meta('6.9.1'), self::API => $this->api('7.0')]);
        $this->assertSame(['wp_outdated_minor'], $ids);
        [$ids] = $this->scan(['GET https://x/' => $this->meta('6.8'), self::API => $this->api('7.0.1')]);
        $this->assertSame(['wp_outdated_major'], $ids);
    }
}
