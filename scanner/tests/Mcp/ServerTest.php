<?php
declare(strict_types=1);

namespace SiteDoctor\Tests\Mcp;

use PHPUnit\Framework\TestCase;
use SiteDoctor\Findings\Catalog;
use SiteDoctor\Http\Response;
use SiteDoctor\Mcp\Server;
use SiteDoctor\QuickScan;
use SiteDoctor\RateLimiter;
use SiteDoctor\ResultCache;
use SiteDoctor\ScanSlots;
use SiteDoctor\Tests\Fakes\FakeFetcher;
use SiteDoctor\WpLatest;

final class ServerTest extends TestCase
{
    private string $dir;
    private FakeFetcher $fetcher;
    private RateLimiter $limiter;
    private ResultCache $cache;
    private ScanSlots $slots;
    private Server $server;

    private const HTML = '<html><head><title>T</title><meta name="description" content="d">'
        . '<meta name="viewport" content="width=device-width"></head><body><h1>Hi</h1></body></html>';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sd-mcp-' . uniqid();
        mkdir($this->dir);
        $this->fetcher = new FakeFetcher([
            'GET https://example.com/' => Response::make(200, self::HTML),
        ]);
        $scan = new QuickScan(
            $this->fetcher,
            Catalog::load(__DIR__ . '/../../findings.json'),
            new WpLatest($this->fetcher, $this->dir . '/wp.json'),
            fn (string $h) => ['93.184.216.34'],
            fn () => '2026-12-15T10:00:00Z',
        );
        $this->limiter = new RateLimiter($this->dir . '/rate');
        $this->cache = new ResultCache($this->dir . '/cache');
        $this->slots = new ScanSlots($this->dir . '/slots');
        $this->server = new Server($scan, $this->limiter, $this->cache, $this->slots, fn (string $h) => ['93.184.216.34']);
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($this->dir);
    }

    /** @return array<string, mixed> */
    private function rpc(array $msg): array
    {
        $r = $this->server->handle('POST', json_encode($msg));
        $this->assertSame(200, $r['status']);
        $this->assertSame('application/json', $r['headers']['Content-Type']);
        return json_decode($r['body'], true);
    }

    private function call(string $url): array
    {
        return $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'quick_scan', 'arguments' => ['url' => $url]]]);
    }

    public function test_initialize(): void
    {
        $r = $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-03-26']]);
        $this->assertSame('2025-03-26', $r['result']['protocolVersion']);
        $this->assertSame('wp-site-doctor', $r['result']['serverInfo']['name']);
        $this->assertSame('0.1.0', $r['result']['serverInfo']['version']);
        $this->assertArrayHasKey('tools', $r['result']['capabilities']);
        $r = $this->rpc(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'initialize',
            'params' => ['protocolVersion' => '1999-01-01']]);
        $this->assertSame('2025-06-18', $r['result']['protocolVersion']);
        $this->assertSame(2, $r['id']);
    }

    public function test_initialized_notification_202(): void
    {
        $r = $this->server->handle('POST', '{"jsonrpc":"2.0","method":"notifications/initialized"}');
        $this->assertSame(202, $r['status']);
        $this->assertSame('', $r['body']);
    }

    public function test_ping(): void
    {
        $r = $this->server->handle('POST', '{"jsonrpc":"2.0","id":"a","method":"ping"}');
        $this->assertStringContainsString('"result":{}', $r['body']);
    }

    public function test_tools_list_has_quick_scan(): void
    {
        $r = $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
        $tools = $r['result']['tools'];
        $this->assertCount(1, $tools);
        $this->assertSame('quick_scan', $tools[0]['name']);
        $this->assertSame(['url'], $tools[0]['inputSchema']['required']);
        $this->assertSame('string', $tools[0]['inputSchema']['properties']['url']['type']);
    }

    public function test_tool_description_has_no_em_dash(): void
    {
        $r = $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
        $text = json_encode($r['result'], JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString("\u{2014}", $text);
        $this->assertNotSame('', $r['result']['tools'][0]['description']);
    }

    public function test_tools_call_returns_structured_content(): void
    {
        $r = $this->call('example.com');
        $res = $r['result'];
        $this->assertFalse($res['isError']);
        $this->assertSame('quick', $res['structuredContent']['mode']);
        $this->assertSame($res['structuredContent'], json_decode($res['content'][0]['text'], true));
        $this->assertSame('text', $res['content'][0]['type']);
    }

    public function test_invalid_url_returns_scan_error_result(): void
    {
        $r = $this->call('ftp://example.com');
        $this->assertFalse($r['result']['isError']);
        $this->assertSame('invalid_url', $r['result']['structuredContent']['error']);
        $this->assertSame(0, $this->fetcher->count());
    }

    public function test_busy_does_not_use_up_quota(): void
    {
        $held = [];
        for ($i = 0; $i < 5; $i++) {
            $held[] = $this->slots->acquire();
        }
        for ($i = 0; $i < 10; $i++) {
            $this->assertTrue($this->call('example.com')['result']['isError']);
        }
        foreach ($held as $h) {
            $this->slots->release($h);
        }
        $this->assertFalse($this->call('example.com')['result']['isError']);
    }

    public function test_fresh_result_not_cached_flag(): void
    {
        $this->assertFalse($this->call('example.com')['result']['structuredContent']['cached']);
    }

    public function test_invalid_utf8_in_result(): void
    {
        $html = '<html><head><title>T</title><meta name="description" content="d">'
            . '<meta name="viewport" content="width=device-width"></head><body><h1>Hi</h1>'
            . "<a href=\"/caf\xe9\">x</a></body></html>";
        $f = new FakeFetcher(['GET https://bad.com/' => Response::make(200, $html)]);
        $scan = new QuickScan(
            $f,
            Catalog::load(__DIR__ . '/../../findings.json'),
            new WpLatest($f, $this->dir . '/wp2.json'),
            fn (string $h) => ['93.184.216.34'],
        );
        $server = new Server($scan, $this->limiter, $this->cache, $this->slots, fn (string $h) => ['93.184.216.34']);
        $r = json_decode($server->handle('POST', json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'quick_scan', 'arguments' => ['url' => 'bad.com']]]))['body'], true);
        $ids = array_column($r['result']['structuredContent']['findings'], 'id');
        $this->assertContains('broken_links', $ids);
        $text = $r['result']['content'][0]['text'];
        $this->assertIsString($text);
        $this->assertIsArray(json_decode($text, true));
        $this->assertNotNull($r['result']['structuredContent']['findings'][0]['evidence']);
        $this->assertNotNull($this->cache->get('https://bad.com/'));
    }

    public function test_rate_limited_is_tool_error(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->limiter->allow('example.com', ['192.0.2.' . $i]);
        }
        $res = $this->call('example.com')['result'];
        $this->assertTrue($res['isError']);
        $this->assertSame('This site was checked a lot in the last hour. Please try again later.', $res['content'][0]['text']);
        $this->assertArrayNotHasKey('structuredContent', $res);
        $this->assertSame(0, $this->fetcher->count());
    }

    public function test_cache_hit_skips_scan_and_limit(): void
    {
        $this->call('example.com');
        $n = $this->fetcher->count();
        $this->assertGreaterThan(0, $n);
        for ($i = 0; $i < 20; $i++) {
            $this->limiter->allow('example.com');
        }
        $res = $this->call('https://example.com/about')['result'];
        $this->assertFalse($res['isError']);
        $this->assertTrue($res['structuredContent']['cached']);
        $this->assertSame($n, $this->fetcher->count());
    }

    public function test_all_slots_busy_is_tool_error(): void
    {
        $held = [];
        for ($i = 0; $i < 5; $i++) {
            $held[] = $this->slots->acquire();
        }
        $res = $this->call('example.com')['result'];
        $this->assertTrue($res['isError']);
        $this->assertSame('Busy right now. Please try again in a minute.', $res['content'][0]['text']);
        $this->assertArrayNotHasKey('structuredContent', $res);
        foreach ($held as $h) {
            $this->slots->release($h);
        }
        $this->assertFalse($this->call('example.com')['result']['isError']);
    }

    public function test_slot_released_after_scan(): void
    {
        for ($i = 0; $i < 7; $i++) {
            $this->call('example.com' . $i);
        }
        $this->assertNotNull($this->slots->acquire());
    }

    public function test_unknown_method(): void
    {
        $r = $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'nope']);
        $this->assertSame(-32601, $r['error']['code']);
    }

    public function test_unknown_tool(): void
    {
        $r = $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'other', 'arguments' => []]]);
        $this->assertSame(-32602, $r['error']['code']);
    }

    public function test_parse_error(): void
    {
        $r = $this->server->handle('POST', '{nope');
        $this->assertSame(200, $r['status']);
        $this->assertSame(-32700, json_decode($r['body'], true)['error']['code']);
        $this->assertNull(json_decode($r['body'], true)['id']);
    }

    public function test_missing_url(): void
    {
        foreach ([[], ['url' => ''], ['url' => 5]] as $args) {
            $r = $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
                'params' => ['name' => 'quick_scan', 'arguments' => $args]]);
            $this->assertSame(-32602, $r['error']['code']);
        }
    }

    public function test_batch_is_invalid_request(): void
    {
        $r = $this->server->handle('POST', '[{"jsonrpc":"2.0","id":1,"method":"ping"}]');
        $this->assertSame(-32600, json_decode($r['body'], true)['error']['code']);
    }

    public function test_non_object_and_bad_version_invalid_request(): void
    {
        foreach (['5', '"x"', '{"id":1,"method":"ping"}', '{"jsonrpc":"2.0","id":1}'] as $b) {
            $r = $this->server->handle('POST', $b);
            $this->assertSame(-32600, json_decode($r['body'], true)['error']['code'], $b);
        }
    }

    public function test_body_too_large(): void
    {
        $r = $this->server->handle('POST', str_repeat(' ', 65537));
        $this->assertSame(-32600, json_decode($r['body'], true)['error']['code']);
    }

    public function test_get_is_405(): void
    {
        foreach (['GET', 'DELETE', 'PUT'] as $m) {
            $r = $this->server->handle($m, '');
            $this->assertSame(405, $r['status']);
            $this->assertSame('POST', $r['headers']['Allow']);
        }
    }

    public function test_options_is_204(): void
    {
        $r = $this->server->handle('OPTIONS', '');
        $this->assertSame(204, $r['status']);
        $this->assertSame('', $r['body']);
    }

    public function test_bundled_catalog_matches_shared(): void
    {
        $this->assertSame(
            file_get_contents(__DIR__ . '/../../../shared/findings.json'),
            file_get_contents(__DIR__ . '/../../findings.json')
        );
    }

    public function test_tool_has_annotations(): void
    {
        $tool = $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])['result']['tools'][0];
        $this->assertSame('WP Site Doctor quick check', $tool['title']);
        $this->assertSame('WP Site Doctor quick check', $tool['annotations']['title']);
        $this->assertTrue($tool['annotations']['readOnlyHint']);
        $this->assertTrue($tool['annotations']['openWorldHint']);
    }

    public function test_many_hosts_on_one_ip_are_limited(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->assertFalse($this->call('w' . $i . '.example.com')['result']['isError']);
        }
        $res = $this->call('w10.example.com')['result'];
        $this->assertTrue($res['isError']);
        $this->assertSame('This site was checked a lot in the last hour. Please try again later.', $res['content'][0]['text']);
    }

    public function test_global_limit_message(): void
    {
        for ($i = 0; $i < 300; $i++) {
            $this->limiter->allow('g' . $i . '.example', ['10.1.' . intdiv($i, 250) . '.' . ($i % 250)]);
        }
        $res = $this->call('example.com')['result'];
        $this->assertTrue($res['isError']);
        $this->assertSame('Many sites are being checked right now. Please try again later.', $res['content'][0]['text']);
        $this->assertSame(0, $this->fetcher->count());
    }

    public function test_dns_failure_is_not_charged(): void
    {
        $scan = new QuickScan(
            $this->fetcher,
            Catalog::load(__DIR__ . '/../../findings.json'),
            new WpLatest($this->fetcher, $this->dir . '/wp3.json'),
            fn (string $h) => false,
        );
        $server = new Server($scan, $this->limiter, $this->cache, $this->slots, fn (string $h) => false);
        $r = json_decode($server->handle('POST', json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'quick_scan', 'arguments' => ['url' => 'nowhere.example']]]))['body'], true);
        $this->assertSame('dns_failed', $r['result']['structuredContent']['error']);
        for ($i = 0; $i < 5; $i++) {
            $this->assertTrue($this->limiter->allow('nowhere.example', ['192.0.2.50']));
        }
    }

    /** @return array<string, array{array<int, string>|false, string}> */
    public static function guardFailsFirstProvider(): array
    {
        return [
            'dns fails once' => [false, 'dns_failed'],
            'private address once' => [['10.0.0.5'], 'private_address'],
        ];
    }

    /**
     * Attacker DNS answers badly to the server's check, then well to the scan.
     *
     * @dataProvider guardFailsFirstProvider
     * @param array<int, string>|false $first
     */
    public function test_guard_failure_returns_result_without_scanning(array|false $first, string $error): void
    {
        $calls = 0;
        $resolver = function (string $h) use (&$calls, $first): array|false {
            return $calls++ === 0 ? $first : ['93.184.216.34'];
        };
        $scan = new QuickScan(
            $this->fetcher,
            Catalog::load(__DIR__ . '/../../findings.json'),
            new WpLatest($this->fetcher, $this->dir . '/wp4.json'),
            $resolver,
            fn () => '2026-12-15T10:00:00Z',
        );
        $server = new Server($scan, $this->limiter, $this->cache, $this->slots, $resolver);
        $r = json_decode($server->handle('POST', json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'quick_scan', 'arguments' => ['url' => 'example.com']]]))['body'], true);
        $res = $r['result'];
        $this->assertFalse($res['isError']);
        $expected = $scan->failure('https://example.com/', $error);
        $expected['cached'] = false;
        $this->assertSame($expected, $res['structuredContent']);
        $this->assertSame(0, $this->fetcher->count());
        $this->assertSame(1, $calls);
        // Nothing charged: the limiter still allows the usual number of scans.
        for ($i = 0; $i < 5; $i++) {
            $this->assertTrue($this->limiter->allow('example.com', ['93.184.216.34']));
        }
    }

    public function test_failure_has_the_same_shape_as_a_scan_failure(): void
    {
        $scan = new QuickScan(
            $this->fetcher,
            Catalog::load(__DIR__ . '/../../findings.json'),
            new WpLatest($this->fetcher, $this->dir . '/wp5.json'),
            fn (string $h) => false,
            fn () => '2026-12-15T10:00:00Z',
        );
        $this->assertSame($scan->run('nowhere.example'), $scan->failure('https://nowhere.example/', 'dns_failed'));
    }

    public function test_throwing_resolver_in_server_is_internal_error_without_scanning(): void
    {
        $server = new Server(new QuickScan(
            $this->fetcher,
            Catalog::load(__DIR__ . '/../../findings.json'),
            new WpLatest($this->fetcher, $this->dir . '/wp6.json'),
            fn (string $h) => ['93.184.216.34'],
            fn () => '2026-12-15T10:00:00Z',
        ), $this->limiter, $this->cache, $this->slots, function (string $h): array {
            throw new \RuntimeException('secret detail');
        });
        $body = $server->handle('POST', json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'quick_scan', 'arguments' => ['url' => 'example.com']]]))['body'];
        $res = json_decode($body, true)['result']['structuredContent'];
        $this->assertSame('internal_error', $res['error']);
        $this->assertSame('', $res['url']);
        $this->assertSame(0, $this->fetcher->count());
        $this->assertStringNotContainsString('secret', $body);
    }

    public function test_index_logs_the_throwable(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../../public/index.php');
        $this->assertStringContainsString("catch (\\Throwable \$e) {\n    error_log(", $src);
    }
}
