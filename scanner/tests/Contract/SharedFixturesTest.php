<?php
declare(strict_types=1);

namespace SiteDoctor\Tests\Contract;

use PHPUnit\Framework\TestCase;
use SiteDoctor\Deep\ConnectorClient;
use SiteDoctor\Deep\InsideReport;
use SiteDoctor\Findings\Catalog;
use SiteDoctor\Http\Response;
use SiteDoctor\Mcp\Server;
use SiteDoctor\QuickScan;
use SiteDoctor\RateLimiter;
use SiteDoctor\ResultCache;
use SiteDoctor\ScanSlots;
use SiteDoctor\Tests\Fakes\FakeFetcher;
use SiteDoctor\Vulns\VulnChecks;
use SiteDoctor\Vulns\VulnIndex;
use SiteDoctor\WpLatest;

/**
 * The contract between the scanner and the Connector plugin, checked on both sides
 * against one copy of each fixture in shared/fixtures:
 * - inside-report.json: what the plugin's collector sends (written by the plugin tests).
 * - deep-scan-response.json: what the scanner answers to deep_scan (written here, read by the plugin tests).
 *
 * Set WPSDC_WRITE_FIXTURES=1 to write deep-scan-response.json again.
 */
final class SharedFixturesTest extends TestCase
{
    private const CODE = 'SECRETCODE_abc-123';
    private const WP_HTML = '<html><head><title>T</title><meta name="description" content="d">'
        . '<meta name="viewport" content="width=device-width">'
        . '<meta name="generator" content="WordPress 6.7.1"></head>'
        . '<body><h1>Hi</h1><img src="/wp-content/uploads/a.jpg"></body></html>';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sd-contract-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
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

    public static function path(string $name): string
    {
        return dirname(__DIR__, 3) . '/shared/fixtures/' . $name;
    }

    /** @return array<string, mixed> */
    private static function read(string $name): array
    {
        $data = json_decode((string) file_get_contents(self::path($name)), true);
        self::assertIsArray($data, 'shared/fixtures/' . $name . ' is missing');
        return $data;
    }

    /** Keys and value types, not values. A list's shape is the sorted set of its items' shapes. */
    public static function shape(mixed $v): mixed
    {
        if (is_array($v)) {
            if (array_is_list($v)) {
                $items = array_values(array_unique(array_map(
                    static fn (mixed $x): string => (string) json_encode(self::shape($x)),
                    $v
                )));
                sort($items);
                return ['[list]' => $items];
            }
            $out = [];
            foreach ($v as $k => $x) {
                $out[$k] = self::shape($x);
            }
            ksort($out);
            return $out;
        }
        return is_float($v) ? 'float' : gettype($v);
    }

    public function test_plugin_collector_fixture_is_accepted_by_inside_report(): void
    {
        $data = self::read('inside-report.json');
        $r = InsideReport::fromArray($data);
        $this->assertSame($data['wp']['version'], $r->wp['version']);
        $this->assertSame(array_column($data['plugins'], 'slug'), array_column($r->plugins, 'slug'));
        $this->assertSame($data['themes']['parent']['slug'], $r->themes['parent']['slug']);
    }

    public function test_deep_scan_response_matches_shared_fixture(): void
    {
        $body = $this->deepScanBody();
        $path = self::path('deep-scan-response.json');
        if (getenv('WPSDC_WRITE_FIXTURES')) {
            file_put_contents($path, json_encode(json_decode($body, true), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        }
        $fixture = self::read('deep-scan-response.json');
        $fresh = json_decode($body, true);
        $this->assertSame(self::shape($fixture), self::shape($fresh),
            'The deep_scan answer changed shape. Write the fixture again with WPSDC_WRITE_FIXTURES=1 and run the plugin tests.');

        $res = $fresh['result']['structuredContent'];
        $this->assertSame('deep', $res['mode']);
        $this->assertNull($res['error']);
        // The plugin's admin screen reads checked_at as an ISO 8601 string.
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $res['checked_at']);
        $ids = array_column($res['findings'], 'id');
        $this->assertContains('vulnerable_plugin', $ids);
        $this->assertContains('theme_update_waiting', $ids);
        $this->assertStringNotContainsString(self::CODE, $body);
    }

    private function deepScanBody(): string
    {
        $fetcher = new FakeFetcher([
            'GET https://example.com/' => Response::make(200, self::WP_HTML),
            'GET https://example.com/wp-json/site-doctor/v1/report' => Response::make(200, (string) json_encode(self::read('inside-report.json'))),
        ]);
        $scan = new QuickScan(
            $fetcher,
            Catalog::load(dirname(__DIR__, 2) . '/findings.json'),
            new WpLatest($fetcher, $this->dir . '/wp.json'),
            $this->vulns(),
            static fn (string $h): array => ['93.184.216.34'],
            static fn (): string => '2026-12-16T10:00:00Z',
        );
        $server = new Server($scan, new RateLimiter($this->dir . '/rate'), new ResultCache($this->dir . '/cache'),
            new ScanSlots($this->dir . '/slots'), new ConnectorClient($fetcher),
            new RateLimiter($this->dir . '/callback', null, null, null, 20, 40, RateLimiter::NO_LIMIT),
            static fn (string $h): array => ['93.184.216.34']);
        $r = $server->handle('POST', (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'deep_scan', 'arguments' => ['url' => 'https://example.com/', 'code' => self::CODE]]]));
        $this->assertSame(200, $r['status']);
        return $r['body'];
    }

    private function vulns(): VulnChecks
    {
        $e = ['title' => 'Akismet bug', 'from' => '*', 'from_inclusive' => true, 'to' => '5.3', 'to_inclusive' => true,
            'patched' => '5.3.1', 'cvss' => 7.5, 'link' => 'https://www.wordfence.com/threat-intel/vulnerabilities/id/x', 'notice_id' => 0];
        $p = $this->dir . '/index.json';
        file_put_contents($p, json_encode(['built_at' => time(), 'records' => 1, 'notices' => ['Wordfence notice'],
            'core' => [], 'plugin' => ['akismet' => [$e]], 'theme' => []]));
        return new VulnChecks(VulnIndex::load($p));
    }
}
