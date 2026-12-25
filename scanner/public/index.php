<?php
declare(strict_types=1);

ini_set('display_errors', '0');

// WP Site Doctor MCP endpoint. Stateless JSON-RPC over HTTP POST.
// This file never reads the caller's IP address.

$root = dirname(__DIR__);
if (is_file($root . '/vendor/autoload.php')) {
    require $root . '/vendor/autoload.php';
} else {
    spl_autoload_register(static function (string $class) use ($root): void {
        if (str_starts_with($class, 'SiteDoctor\\')) {
            $file = $root . '/src/' . str_replace('\\', '/', substr($class, 11)) . '.php';
            if (is_file($file)) {
                require $file;
            }
        }
    });
}

use SiteDoctor\Deep\ConnectorClient;
use SiteDoctor\Findings\Catalog;
use SiteDoctor\Http\CurlFetcher;
use SiteDoctor\Mcp\Server;
use SiteDoctor\QuickScan;
use SiteDoctor\RateLimiter;
use SiteDoctor\ResultCache;
use SiteDoctor\ScanSlots;
use SiteDoctor\Vulns\VulnChecks;
use SiteDoctor\Vulns\VulnIndex;
use SiteDoctor\WpLatest;

try {
    $var = $root . '/var';
    $fetcher = new CurlFetcher();
    $body = (string) file_get_contents('php://input', false, null, 0, 65538);

    // The vulnerability index costs a lot of memory to load, so it loads only when a scan
    // really runs (after the limiter says yes). The load time is not counted against the scan deadline, which also covers the callback.
    // var/config.php (wordfence_api_key) is for the updater only and is not read here.
    $vulns = static function () use ($var, $fetcher): VulnChecks {
        return $fetcher->outsideDeadline(
            static fn (): VulnChecks => new VulnChecks(VulnIndex::load(is_dir($var . '/vulns/current') ? $var . '/vulns/current' : $var . '/vulns/index.json'))
        );
    };

    $server = new Server(
        new QuickScan($fetcher, Catalog::load($root . '/findings.json'), new WpLatest($fetcher, $var . '/wp-latest.json'), $vulns),
        new RateLimiter($var . '/rate'),
        new ResultCache($var . '/cache'),
        new ScanSlots($var . '/slots'),
        new ConnectorClient($fetcher),
        // Callbacks to owners' sites are charged here, even when the code is wrong:
        // 20 per site and 40 per site IP an hour. No total cap, so one person cannot
        // switch off deep checks for everyone (see docs/DEPLOY.md, deep check limits).
        new RateLimiter($var . '/callback', null, null, null, 20, 40, RateLimiter::NO_LIMIT),
    );

    $response = $server->handle((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), $body);

    http_response_code($response['status']);
    foreach ($response['headers'] as $name => $value) {
        header($name . ': ' . $value);
    }
    echo $response['body'];
} catch (\Throwable $e) {
    error_log('WP Site Doctor: ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    http_response_code(200);
    header('Content-Type: application/json');
    echo '{"jsonrpc":"2.0","id":null,"error":{"code":-32603,"message":"Internal error"}}';
}
