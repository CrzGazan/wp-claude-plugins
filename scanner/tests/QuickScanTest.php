<?php
declare(strict_types=1);

namespace SiteDoctor\Tests;

use PHPUnit\Framework\TestCase;
use SiteDoctor\Findings\Catalog;
use SiteDoctor\Http\Response;
use SiteDoctor\QuickScan;
use SiteDoctor\Deep\InsideReport;
use SiteDoctor\Tests\Deep\InsideReportTest;
use SiteDoctor\Tests\Fakes\FakeFetcher;
use SiteDoctor\Vulns\VulnChecks;
use SiteDoctor\Vulns\VulnIndex;
use SiteDoctor\WpLatest;

final class QuickScanTest extends TestCase
{
    private string $cache;

    protected function setUp(): void
    {
        $this->cache = sys_get_temp_dir() . '/sd-quickscan-' . uniqid() . '.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->cache);
    }

    private function scanner(\SiteDoctor\Http\FetcherInterface $f, ?callable $resolver = null, ?VulnChecks $vulns = null): QuickScan
    {
        $catalog = Catalog::load(__DIR__ . '/../../shared/findings.json');
        $latest = new WpLatest($f, $this->cache);
        return new QuickScan(
            $f,
            $catalog,
            $latest,
            $vulns,
            $resolver ?? fn (string $h) => ['93.184.216.34'],
            fn () => '2026-12-15T10:00:00Z',
        );
    }

    private const HTML = '<html><head><title>T</title><meta name="description" content="d">'
        . '<meta name="viewport" content="width=device-width"></head><body><h1>Hi</h1></body></html>';

    private const WP_HTML = '<html><head><title>T</title><meta name="description" content="d">'
        . '<meta name="viewport" content="width=device-width">'
        . '<meta name="generator" content="WordPress 6.0"></head><body><h1>Hi</h1>'
        . '<img src="/wp-content/uploads/a.jpg"></body></html>';

    private function assertErrorShape(array $r, string $error): void
    {
        $this->assertSame($error, $r['error']);
        $this->assertNull($r['score']);
        $this->assertNull($r['verdict']);
        $this->assertSame([], $r['findings']);
        $this->assertSame([], $r['areas']);
        $this->assertSame('quick', $r['mode']);
    }

    public function test_full_happy_path_shape(): void
    {
        $f = new FakeFetcher([
            'GET https://site.com/' => Response::make(200, self::WP_HTML, ['content-encoding' => 'gzip']),
            'GET https://api.wordpress.org/core/version-check/1.7/' => Response::make(200, '{"offers":[{"current":"6.7.1"}]}'),
        ]);
        $r = $this->scanner($f)->run('site.com');

        $this->assertSame(
            ['url', 'mode', 'deep', 'vulns', 'checked_at', 'reachable', 'blocked', 'is_wordpress', 'score', 'verdict', 'areas', 'findings', 'error'],
            array_keys($r)
        );
        $this->assertSame('https://site.com/', $r['url']);
        $this->assertSame('2026-12-15T10:00:00Z', $r['checked_at']);
        $this->assertTrue($r['reachable']);
        $this->assertFalse($r['blocked']);
        $this->assertTrue($r['is_wordpress']);
        $this->assertNull($r['error']);
        $this->assertIsInt($r['score']);
        $this->assertContains($r['verdict'], ['Healthy', 'Needs attention', 'At risk']);
        $this->assertSame(['security', 'updates', 'speed', 'stability', 'seo'], array_keys($r['areas']));
        $this->assertSame('partial', $r['areas']['security']['status']);
        $this->assertSame('checked', $r['areas']['speed']['status']);
        $this->assertSame('checked', $r['areas']['stability']['status']);
        $this->assertSame('checked', $r['areas']['seo']['status']);
        $this->assertContains($r['areas']['updates']['status'], ['partial', 'checked']);
        $this->assertNotSame('not_checked', $r['areas']['updates']['status']);
        $this->assertNotSame([], $r['findings']);
        foreach ($r['findings'] as $x) {
            $this->assertSame(['id', 'area', 'severity', 'evidence', 'title', 'meaning', 'fix'], array_keys($x));
            $this->assertNotSame('', $x['title']);
            $this->assertNotSame('', $x['meaning']);
            $this->assertNotSame('', $x['fix']);
        }
    }

    public function test_unreachable_site(): void
    {
        $f = new FakeFetcher([
            'GET https://down.com/' => Response::make(0, '', [], ['error' => 'Could not resolve host']),
            'GET http://down.com/' => Response::make(0, '', [], ['error' => 'Connection refused']),
        ]);
        $r = $this->scanner($f)->run('down.com');
        $this->assertErrorShape($r, 'unreachable');
        $this->assertFalse($r['reachable']);
        $this->assertFalse($r['blocked']);
        $this->assertFalse($r['is_wordpress']);
        $this->assertSame(['GET https://down.com/', 'GET http://down.com/'], $f->requested());
    }

    public function test_falls_back_to_http(): void
    {
        $f = new FakeFetcher([
            'GET https://old.com/' => Response::make(0, '', [], ['error' => 'Failed to connect to old.com port 443: Connection refused']),
            'GET http://old.com/' => Response::make(200, self::HTML),
        ]);
        $r = $this->scanner($f)->run('old.com');
        $this->assertTrue($r['reachable']);
        $this->assertNull($r['error']);
        $this->assertSame('http://old.com/', $r['url']);
        $ids = array_column($r['findings'], 'id');
        $this->assertContains('ssl_missing', $ids);
        $this->assertNotContains('https://old.com/', array_slice($f->requested(), 1));
    }

    public function test_no_http_fallback_on_budget_error(): void
    {
        $f = new FakeFetcher([
            'GET https://x.com/' => Response::make(0, '', [], ['error' => 'request_budget']),
        ]);
        $r = $this->scanner($f)->run('x.com');
        $this->assertErrorShape($r, 'unreachable');
        $this->assertSame(['GET https://x.com/'], $f->requested());
    }

    /** @dataProvider blockedProvider */
    public function test_blocked_by_firewall(Response $home): void
    {
        $f = new FakeFetcher(['GET https://wall.com/' => $home]);
        $r = $this->scanner($f)->run('wall.com');
        $this->assertErrorShape($r, 'blocked');
        $this->assertTrue($r['blocked']);
        $this->assertTrue($r['reachable']);
    }

    /** @return array<string, array{Response}> */
    public static function blockedProvider(): array
    {
        return [
            '403' => [Response::make(403, 'Forbidden')],
            '429' => [Response::make(429, 'Slow down')],
            '401' => [Response::make(401, 'Login required')],
            'cf-challenge' => [Response::make(200, '<div id="cf-challenge-running"></div>')],
            'imunify360' => [Response::make(200, Http\CheckPageTest::IMUNIFY_NEW)],
            'cloudflare 503' => [Response::make(503, '<html><head><title>Just a moment...</title></head></html>')],
            'captcha 200' => [Response::make(200, '<p>Please solve the CAPTCHA</p>')],
        ];
    }

    public function test_firewall_only_on_the_sitemap_is_a_note_at_the_end(): void
    {
        $f = new FakeFetcher([
            'GET https://half.com/' => Response::make(200, self::HTML),
            'GET https://half.com/wp-sitemap.xml' => Response::make(200, Http\CheckPageTest::IMUNIFY_NEW),
        ]);
        $r = $this->scanner($f)->run('half.com');
        $this->assertNull($r['error']);
        $this->assertSame('sitemap_not_checked', $r['findings'][array_key_last($r['findings'])]['id']);
        $this->assertSame(['score' => 100, 'status' => 'partial'], $r['areas']['seo']);
    }

    public function test_deep_php_text_shows_the_real_end_date(): void
    {
        $f = new FakeFetcher(['GET https://example.com/' => Response::make(200, self::HTML)]);
        foreach (['8.2.10' => '31 December 2026', '8.3.14' => '31 December 2027'] as $version => $date) {
            $d = InsideReportTest::sample();
            $d['php']['version'] = $version;
            $r = $this->scanner($f)->run('example.com', InsideReport::fromArray($d));
            $row = array_values(array_filter($r['findings'], fn ($x) => $x['id'] === 'php_security_only'))[0];
            $this->assertStringContainsString('until ' . $date . '.', $row['meaning']);
            $this->assertStringNotContainsString('soon', $row['meaning']);
        }
        $this->assertStringNotContainsString('{date}', json_encode($r['findings']));
    }

    public function test_long_page_mentioning_captcha_is_not_blocked(): void
    {
        $body = self::HTML . str_repeat('<p>text</p>', 3000) . '<p>We use a captcha on forms.</p>';
        $this->assertGreaterThan(20480, strlen($body));
        $f = new FakeFetcher(['GET https://big.com/' => Response::make(200, $body, ['content-encoding' => 'gzip'])]);
        $r = $this->scanner($f)->run('big.com');
        $this->assertFalse($r['blocked']);
        $this->assertNull($r['error']);
    }

    public function test_redirect_to_private_address_is_blocked(): void
    {
        $f = new FakeFetcher([
            'GET https://sneaky.com/' => Response::make(0, '', [], ['error' => 'private_address', 'redirects' => 1]),
        ]);
        $r = $this->scanner($f)->run('sneaky.com');
        $this->assertErrorShape($r, 'blocked');
        $this->assertTrue($r['blocked']);
        $this->assertSame(1, $f->count());
    }

    /** @dataProvider privateProvider */
    public function test_private_address_refused_before_request(string $input, ?callable $resolver, string $error): void
    {
        $f = new FakeFetcher();
        $r = $this->scanner($f, $resolver)->run($input);
        $this->assertErrorShape($r, $error);
        $this->assertFalse($r['reachable']);
        $this->assertFalse($r['blocked']);
        $this->assertSame(0, $f->count());
    }

    /** @return array<string, array{string, ?callable, string}> */
    public static function privateProvider(): array
    {
        return [
            'localhost ip' => ['http://127.0.0.1/', null, 'private_address'],
            'metadata' => ['169.254.169.254', null, 'private_address'],
            'private name' => ['internal.example.com', fn () => ['10.0.0.5'], 'private_address'],
            'dns fails' => ['nope.example.com', fn () => false, 'dns_failed'],
            'invalid' => ['', null, 'invalid_url'],
            'bad scheme' => ['ftp://x.com', null, 'invalid_url'],
        ];
    }

    public function test_non_wordpress_site(): void
    {
        $f = new FakeFetcher([
            'GET https://plain.com/' => Response::make(200, self::HTML, ['content-encoding' => 'gzip']),
        ]);
        $r = $this->scanner($f)->run('plain.com');
        $this->assertFalse($r['is_wordpress']);
        $this->assertNull($r['error']);
        $this->assertSame('not_checked', $r['areas']['updates']['status']);
        $this->assertNull($r['areas']['updates']['score']);
        $this->assertSame('partial', $r['areas']['security']['status']);
        $this->assertSame('checked', $r['areas']['speed']['status']);
        $this->assertSame('checked', $r['areas']['seo']['status']);
        $this->assertIsInt($r['score']);
        foreach ($r['findings'] as $x) {
            $this->assertNotSame('updates', $x['area']);
        }
        // general checks still ran: .git probe and sitemap
        $this->assertContains('GET https://plain.com/.git/HEAD', $f->requested());
        $ids = array_column($r['findings'], 'id');
        $this->assertContains('sitemap_missing', $ids);
        $this->assertNotContains('xmlrpc_open', $ids);
    }

    public function test_findings_sorted_red_first(): void
    {
        $f = new FakeFetcher([
            'GET https://bad.com/' => Response::make(500, '<p>oops</p>'),
            'GET https://bad.com/.git/HEAD' => Response::make(200, 'ref: refs/heads/main'),
        ]);
        $r = $this->scanner($f)->run('bad.com');
        $catalog = Catalog::load(__DIR__ . '/../../shared/findings.json');
        $order = ['security' => 0, 'updates' => 1, 'speed' => 2, 'stability' => 3, 'seo' => 4];
        $this->assertGreaterThan(1, count($r['findings']));
        $prev = [-1, -1];
        foreach ($r['findings'] as $x) {
            $sev = $catalog->get($x['id'])['severity'];
            $this->assertSame($sev, $x['severity']);
            $this->assertSame($catalog->get($x['id'])['area'], $x['area']);
            $key = [$sev === 'red' ? 0 : 1, $order[$x['area']]];
            $this->assertGreaterThanOrEqual($prev, $key);
            $prev = $key;
        }
        $this->assertSame('red', $r['findings'][0]['severity']);
    }

    public function test_internal_error_never_crashes(): void
    {
        $f = new class () implements \SiteDoctor\Http\FetcherInterface {
            public function get(string $url, ?array $stayOn = null, array $headers = []): Response
            {
                throw new \RuntimeException('secret detail');
            }

            public function head(string $url, ?array $stayOn = null): Response
            {
                throw new \RuntimeException('secret detail');
            }

            public function post(string $url, string $body, string $contentType): Response
            {
                throw new \RuntimeException('secret detail');
            }

            public function certInfo(string $url): ?array
            {
                throw new \RuntimeException('secret detail');
            }

            public function count(): int
            {
                return 0;
            }
        };
        $r = $this->scanner($f)->run('site.com');
        $this->assertErrorShape($r, 'internal_error');
        $this->assertStringNotContainsString('secret', json_encode($r));
    }

    public function test_throwing_resolver_is_internal_error(): void
    {
        $f = new FakeFetcher();
        $r = $this->scanner($f, function (string $h): array {
            throw new \RuntimeException('secret detail');
        })->run('site.com');
        $this->assertErrorShape($r, 'internal_error');
        $this->assertSame('', $r['url']);
        $this->assertSame(0, $f->count());
        $this->assertStringNotContainsString('secret', json_encode($r));
    }

    public function test_invalid_url_result_has_empty_url(): void
    {
        $r = $this->scanner(new FakeFetcher())->run('ftp://x.com');
        $this->assertSame('', $r['url']);
        $this->assertSame('invalid_url', $r['error']);
    }

    public function test_request_budget_never_exceeded(): void
    {
        $links = '';
        for ($i = 0; $i < 200; $i++) {
            $links .= '<a href="/page-' . $i . '">p</a>';
        }
        $imgs = '';
        for ($i = 0; $i < 100; $i++) {
            $imgs .= '<img src="/wp-content/uploads/i' . $i . '.jpg">';
        }
        $html = '<html><head><title>T</title></head><body><h1>H</h1>' . $links . $imgs . '</body></html>';
        $f = new FakeFetcher(['GET https://busy.com/' => Response::make(200, $html, ['content-encoding' => 'gzip'])]);
        $r = $this->scanner($f)->run('busy.com');
        $this->assertNull($r['error']);
        $this->assertLessThanOrEqual(60, $f->count());
    }

    /** @return array<string, array{string, ?int, ?array, string, string}> */
    public static function tlsProvider(): array
    {
        $expired = ['valid_to' => gmmktime(0, 0, 0, 11, 1, 2026)];
        $selfSigned = ['valid_to' => gmmktime(0, 0, 0, 6, 1, 2027)];
        return [
            'expired' => ['SSL certificate problem: certificate has expired', 60, $expired, 'ssl_expired', '2026-11-01'],
            'self signed' => ['SSL certificate problem: self-signed certificate', 60, $selfSigned, 'ssl_invalid', ''],
            'wrong name' => ["SSL: no alternative certificate subject name matches target host name 'tls.com'", 60, $selfSigned, 'ssl_invalid', ''],
            'errno 60 only' => ['SSL peer certificate or SSH remote key was not OK', 60, $selfSigned, 'ssl_invalid', ''],
            'errno 60, expired cert' => ['SSL peer certificate or SSH remote key was not OK', 60, $expired, 'ssl_expired', '2026-11-01'],
            'text only, no errno' => ['SSL certificate problem: unable to get local issuer certificate', null, $selfSigned, 'ssl_invalid', ''],
        ];
    }

    /** @dataProvider tlsProvider */
    public function test_cert_error_reads_cert_and_does_not_fall_back_to_http(string $error, ?int $errno, ?array $cert, string $id, string $evidence): void
    {
        $f = new FakeFetcher(
            ['GET https://tls.com/' => Response::make(0, '', [], ['error' => $error, 'errno' => $errno])],
            ['https://tls.com/' => $cert],
        );
        $r = $this->scanner($f)->run('tls.com');
        $this->assertSame(['GET https://tls.com/', 'CERT https://tls.com/'], $f->requested());
        $this->assertNull($r['error']);
        $this->assertTrue($r['reachable']);
        $this->assertSame('https://tls.com/', $r['url']);
        $this->assertSame([$id], array_column($r['findings'], 'id'));
        if ($evidence !== '') {
            $this->assertSame($evidence, $r['findings'][0]['evidence']);
        }
        $this->assertSame('red', $r['findings'][0]['severity']);
        $this->assertSame('partial', $r['areas']['security']['status']);
        foreach (['updates', 'speed', 'stability', 'seo'] as $a) {
            $this->assertSame('not_checked', $r['areas'][$a]['status'], $a);
        }
    }

    /** @return array<string, array{string, string, int}> */
    public static function notCertProvider(): array
    {
        return [
            'tls handshake timeout' => ['tls.com', 'SSL connection timeout', 28],
            'tls reset' => ['tls.com', 'OpenSSL SSL_connect: Connection reset by peer in connection to tls.com:443', 35],
            'ssl connect error' => ['tls.com', 'SSL connect error', 35],
            'host has ssl in it' => ['russland.example', 'Failed to connect to russland.example port 443 after 4001 ms: Couldn\'t connect to server', 7],
        ];
    }

    /** @dataProvider notCertProvider */
    public function test_other_tls_and_connect_errors_are_not_ssl_invalid(string $host, string $error, int $errno): void
    {
        $f = new FakeFetcher(
            [
                'GET https://' . $host . '/' => Response::make(0, '', [], ['error' => $error, 'errno' => $errno]),
                'GET http://' . $host . '/' => Response::make(0, '', [], ['error' => 'Connection refused', 'errno' => 7]),
            ],
            ['https://' . $host . '/' => ['valid_to' => gmmktime(0, 0, 0, 6, 1, 2027)]],
        );
        $r = $this->scanner($f)->run($host);
        $this->assertErrorShape($r, 'unreachable');
        $this->assertSame(['GET https://' . $host . '/', 'GET http://' . $host . '/'], $f->requested());
    }

    public function test_cert_error_without_handshake_is_unreachable(): void
    {
        $f = new FakeFetcher(
            ['GET https://odd.com/' => Response::make(0, '', [], ['error' => 'SSL certificate problem: self-signed certificate', 'errno' => 60])],
            ['https://odd.com/' => null],
        );
        $r = $this->scanner($f)->run('odd.com');
        $this->assertErrorShape($r, 'unreachable');
        $this->assertSame(['GET https://odd.com/', 'CERT https://odd.com/'], $f->requested());
    }

    public function test_redirect_loop_is_its_own_error(): void
    {
        $f = new FakeFetcher([
            'GET https://loop.com/' => Response::make(301, '', ['location' => '/'], ['error' => 'too_many_redirects', 'redirects' => 5]),
        ]);
        $r = $this->scanner($f)->run('loop.com');
        $this->assertErrorShape($r, 'redirect_loop');
        $this->assertSame(['GET https://loop.com/'], $f->requested());
    }

    public function test_mid_body_error_is_unreachable_and_no_probes(): void
    {
        $f = new FakeFetcher([
            'GET https://slow.com/' => Response::make(200, '<html><head><title>T', [], ['error' => 'Operation timed out after 8000 milliseconds']),
        ]);
        $r = $this->scanner($f)->run('slow.com');
        $this->assertErrorShape($r, 'unreachable');
        $this->assertSame(['GET https://slow.com/'], $f->requested());
    }

    public function test_evidence_is_capped_at_200_characters(): void
    {
        $long = 'http://cdn.example.net/' . str_repeat('a', 400) . '.js';
        $f = new FakeFetcher([
            'GET https://long.com/' => Response::make(200, self::HTML . '<script src="' . $long . '"></script>', ['content-encoding' => 'gzip']),
        ]);
        $r = $this->scanner($f)->run('long.com');
        $mixed = array_values(array_filter($r['findings'], fn ($x) => $x['id'] === 'mixed_content'));
        $this->assertCount(1, $mixed);
        $this->assertSame(200, mb_strlen($mixed[0]['evidence']));
    }

    public function test_source_only_when_meta_link(): void
    {
        $f = new FakeFetcher([]);
        $m = new \ReflectionMethod($this->scanner($f), 'result');
        $m->setAccessible(true);
        $r = $m->invoke($this->scanner($f), 'https://example.com', true, [
            new \SiteDoctor\Findings\Finding('vulnerable_plugin', 'x', ['link' => 'https://l.test/1', 'notice' => 'N']),
            new \SiteDoctor\Findings\Finding('noindex'),
        ], ['security' => 'checked', 'updates' => 'checked', 'speed' => 'checked', 'stability' => 'checked', 'seo' => 'checked']);
        $by = array_column($r['findings'], null, 'id');
        $this->assertSame(
            ['name' => 'Wordfence Intelligence', 'link' => 'https://l.test/1', 'notice' => 'N'],
            $by['vulnerable_plugin']['source']
        );
        $this->assertArrayNotHasKey('source', $by['noindex']);
    }

    private function vulnChecks(?int $builtAt = null): VulnChecks
    {
        $e = static fn (string $title, string $slug): array => ['title' => $title, 'from' => '*', 'from_inclusive' => true,
            'to' => '9.9', 'to_inclusive' => true, 'patched' => '10.0', 'cvss' => 7.5,
            'link' => 'https://wf.example/v/' . $slug, 'notice_id' => 0];
        $path = $this->cache . '.vulns';
        $extra = ['plugin' => ['hello' => [$e('Hello bug', 'hello')]], 'theme' => ['astra' => [$e('Astra bug', 'astra')]]];
        file_put_contents($path, json_encode(['built_at' => $builtAt ?? time(), 'records' => 1, 'notices' => ['Wordfence notice'],
            'core' => ['wordpress' => [$e('Core bug', 'core')]],
            'plugin' => ['akismet' => [$e('Plugin bug', 'akismet')]] + $extra['plugin'],
            'theme' => ['twentytwentyfour' => [$e('Theme bug', 'tt4')]] + $extra['theme']]));
        $v = VulnIndex::load($path);
        @unlink($path);
        return new VulnChecks($v);
    }

    public function test_quick_scan_core_vuln_from_visible_version(): void
    {
        $f = new FakeFetcher(['GET https://example.com/' => Response::make(200, self::WP_HTML)]);
        $r = $this->scanner($f, null, $this->vulnChecks())->run('example.com');
        $this->assertSame('quick', $r['mode']);
        $this->assertFalse($r['deep']);
        $this->assertSame('checked', $r['vulns']);
        $ids = array_column($r['findings'], 'id');
        $this->assertContains('vulnerable_core', $ids);
        $this->assertNotContains('vulnerable_plugin', $ids);
        $row = $r['findings'][array_search('vulnerable_core', $ids, true)];
        $this->assertSame('https://wf.example/v/core', $row['source']['link']);
    }

    public function test_vulns_not_checked_when_stale(): void
    {
        $f = new FakeFetcher(['GET https://example.com/' => Response::make(200, self::WP_HTML)]);
        $r = $this->scanner($f, null, $this->vulnChecks(time() - 8 * 86400))->run('example.com');
        $this->assertSame('not_checked', $r['vulns']);
        $this->assertNotContains('vulnerable_core', array_column($r['findings'], 'id'));
        $r = $this->scanner($f)->run('example.com');
        $this->assertSame('not_checked', $r['vulns']);
    }

    public function test_deep_run_merges_inside_and_vulns(): void
    {
        $f = new FakeFetcher(['GET https://example.com/' => Response::make(200, self::HTML)]);
        $d = InsideReportTest::sample();
        $d['wp']['version'] = '6.0';
        $d['themes']['inactive'] = [['slug' => 'twentytwentyfour', 'version' => '1.2']];
        $r = $this->scanner($f, null, $this->vulnChecks())->run('example.com', InsideReport::fromArray($d));
        $this->assertSame('deep', $r['mode']);
        $this->assertTrue($r['deep']);
        $this->assertTrue($r['is_wordpress']);
        $this->assertSame('checked', $r['vulns']);
        $this->assertSame('checked', $r['areas']['security']['status']);
        $ids = array_column($r['findings'], 'id');
        foreach (['vulnerable_core', 'vulnerable_plugin', 'vulnerable_theme'] as $id) {
            $this->assertContains($id, $ids);
        }
    }

    public function test_inside_evidence_wins_duplicate_id(): void
    {
        $f = new FakeFetcher([
            'GET https://example.com/' => Response::make(200, self::WP_HTML),
            'GET https://api.wordpress.org/core/version-check/1.7/' => Response::make(200, json_encode(['offers' => [['current' => '6.7.1']]])),
        ]);
        $d = InsideReportTest::sample();
        $d['wp']['version'] = '6.0.1';
        $r = $this->scanner($f)->run('example.com', InsideReport::fromArray($d));
        $rows = array_values(array_filter($r['findings'], fn ($x) => $x['id'] === 'wp_outdated_minor' || $x['id'] === 'wp_outdated_major'));
        $this->assertCount(1, $rows);
        $this->assertStringContainsString('6.0.1', $rows[0]['evidence']);
    }

    public function test_quick_scan_no_visible_version_is_not_checked(): void
    {
        $f = new FakeFetcher(['GET https://example.com/' => Response::make(200, str_replace('<meta name="generator" content="WordPress 6.0">', '', self::WP_HTML))]);
        $r = $this->scanner($f, null, $this->vulnChecks())->run('example.com');
        $this->assertTrue($r['is_wordpress']);
        $this->assertSame('not_checked', $r['vulns']);
    }

    public function test_deep_with_nothing_to_look_up_is_not_checked(): void
    {
        $f = new FakeFetcher(['GET https://example.com/' => Response::make(200, self::HTML)]);
        $d = InsideReportTest::sample();
        $d['wp']['version'] = '';
        $d['plugins'] = [];
        $d['themes'] = ['active' => ['slug' => 'astra', 'name' => 'Astra', 'version' => '', 'update' => null], 'inactive' => []];
        $r = $this->scanner($f, null, $this->vulnChecks())->run('example.com', InsideReport::fromArray($d));
        $this->assertSame('deep', $r['mode']);
        $this->assertSame('not_checked', $r['vulns']);
    }

    public function test_inactive_plugin_and_active_theme_vulns(): void
    {
        $f = new FakeFetcher(['GET https://example.com/' => Response::make(200, self::HTML)]);
        $d = InsideReportTest::sample();
        $d['wp']['version'] = '10.5';
        $d['plugins'] = [['slug' => 'hello', 'name' => 'Hello', 'version' => '1.0', 'active' => false, 'update' => null]];
        $d['themes']['inactive'] = [];
        $r = $this->scanner($f, null, $this->vulnChecks())->run('example.com', InsideReport::fromArray($d));
        $by = [];
        foreach ($r['findings'] as $row) {
            $by[$row['id']] = $row;
        }
        $this->assertStringStartsWith('hello 1.0', $by['vulnerable_plugin']['evidence']);
        $this->assertStringStartsWith('astra 4.6', $by['vulnerable_theme']['evidence']);
    }

    public function test_parent_theme_is_looked_up_for_vulns(): void
    {
        $f = new FakeFetcher(['GET https://example.com/' => Response::make(200, self::HTML)]);
        $d = InsideReportTest::sample();
        $d['wp']['version'] = '10.5';
        $d['plugins'] = [];
        $d['themes']['inactive'] = [];
        $d['themes']['parent'] = ['slug' => 'twentytwentyfour', 'name' => 'TT4', 'version' => '1.2', 'update' => null];
        $r = $this->scanner($f, null, $this->vulnChecks())->run('example.com', InsideReport::fromArray($d));
        $evidence = '';
        foreach ($r['findings'] as $row) {
            if ($row['id'] === 'vulnerable_theme') {
                $evidence .= $row['evidence'];
            }
        }
        $this->assertStringContainsString('twentytwentyfour 1.2', $evidence);
    }

    public function test_deep_with_blocked_home_still_returns_inside_and_vuln_findings(): void
    {
        $f = new FakeFetcher(['GET https://example.com/' => Response::make(403, 'Forbidden')]);
        $d = InsideReportTest::sample();
        $d['wp']['version'] = '6.0';
        $r = $this->scanner($f, null, $this->vulnChecks())->run('example.com', InsideReport::fromArray($d));
        $this->assertNull($r['error']);
        $this->assertSame('deep', $r['mode']);
        $this->assertTrue($r['deep']);
        $this->assertTrue($r['blocked']);
        $this->assertTrue($r['reachable']);
        $this->assertSame('blocked', $r['public_error']);
        $this->assertNull($r['score']);
        $this->assertNull($r['verdict']);
        foreach ($r['areas'] as $area) {
            $this->assertSame('partial', $area['status']);
        }
        $ids = array_column($r['findings'], 'id');
        $this->assertContains('vulnerable_core', $ids);
        $this->assertContains('vulnerable_plugin', $ids);
    }

    public function test_deep_with_unreachable_home_still_returns_deep_result(): void
    {
        $f = new FakeFetcher([
            'GET https://example.com/' => Response::make(0, '', [], ['error' => 'timeout']),
            'GET http://example.com/' => Response::make(0, '', [], ['error' => 'timeout']),
        ]);
        $r = $this->scanner($f)->run('example.com', InsideReport::fromArray(InsideReportTest::sample()));
        $this->assertSame('deep', $r['mode']);
        $this->assertFalse($r['reachable']);
        $this->assertSame('unreachable', $r['public_error']);
        $this->assertNull($r['error']);
        $this->assertSame('not_checked', $r['vulns']);
    }

    public function test_vulns_factory_runs_once_and_only_when_scanning(): void
    {
        $calls = 0;
        $vulns = function () use (&$calls) {
            $calls++;
            return $this->vulnChecks();
        };
        $f = new FakeFetcher(['GET https://example.com/' => Response::make(200, self::WP_HTML)]);
        $scan = new QuickScan($f, Catalog::load(__DIR__ . '/../../shared/findings.json'), new WpLatest($f, $this->cache),
            \Closure::fromCallable($vulns), fn (string $h) => ['93.184.216.34'], fn () => '2026-12-15T10:00:00Z');
        $this->assertSame(0, $calls);
        $scan->run('ftp://example.com');
        $this->assertSame(0, $calls);
        $r = $scan->run('example.com');
        $this->assertSame(1, $calls);
        $this->assertSame('checked', $r['vulns']);
        $scan->run('example.com');
        $this->assertSame(1, $calls);
    }

    public function test_blocked_home_with_clean_inside_data_has_null_score_and_verdict(): void
    {
        $f = new FakeFetcher(['GET https://example.com/' => Response::make(403, 'Forbidden')]);
        $d = InsideReportTest::sample();
        $d['plugins'] = [];
        $r = $this->scanner($f)->run('example.com', InsideReport::fromArray($d));
        $this->assertSame('deep', $r['mode']);
        $this->assertNull($r['score']);
        $this->assertNull($r['verdict']);
        $this->assertSame('partial', $r['areas']['security']['status']);
    }

    public function test_cert_error_in_deep_mode_sets_public_error_and_null_score(): void
    {
        $err = Response::make(0, '', [], ['error' => 'SSL certificate problem: certificate has expired', 'errno' => 60]);
        $f = new FakeFetcher(
            ['GET https://example.com/' => $err],
            ['https://example.com/' => ['valid_to' => strtotime('2026-01-01')]]
        );
        $r = $this->scanner($f)->run('example.com', InsideReport::fromArray(InsideReportTest::sample()));
        $this->assertSame('deep', $r['mode']);
        $this->assertSame('ssl_expired', $r['public_error']);
        $this->assertNull($r['score']);
        $this->assertNull($r['verdict']);
        $this->assertContains('ssl_expired', array_column($r['findings'], 'id'));
        $this->assertNull($r['error']);
    }
}
