<?php
declare(strict_types=1);

namespace SiteDoctor\Mcp;

use InvalidArgumentException;
use SiteDoctor\Deep\ConnectorClient;
use SiteDoctor\Http\UrlGuard;
use SiteDoctor\QuickScan;
use SiteDoctor\RateLimiter;
use SiteDoctor\ResultCache;
use SiteDoctor\ScanSlots;

final class Server
{
    private const MAX_BODY = 65536;
    private const VERSIONS = ['2025-06-18', '2025-03-26'];
    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
    private const DESCRIPTION = 'Check the health of a WordPress website from its public address. '
        . 'Returns a score, area scores and findings.';
    private const TITLE = 'WP Site Doctor quick check';
    private const DEEP_TITLE = 'WP Site Doctor deep check';
    private const DEEP_DESCRIPTION = 'Check a WordPress website from the inside and the outside. '
        . 'The site owner needs the free Diagnora Site Check plugin on the site and a code from it. '
        . 'Returns a score, area scores and findings, including known security problems in plugins and themes.';
    private const MAX_CODE = 100;

    /** @var callable|null */
    private $resolver;

    public function __construct(
        private QuickScan $scan,
        private RateLimiter $limiter,
        private ResultCache $cache,
        private ScanSlots $slots,
        private ConnectorClient $connector,
        private RateLimiter $callbacks,
        ?callable $resolver = null,
    ) {
        $this->resolver = $resolver;
    }

    /** @return array{status:int, headers:array<string,string>, body:string} */
    public function handle(string $method, string $body): array
    {
        $method = strtoupper($method);
        if ($method === 'OPTIONS') {
            return ['status' => 204, 'headers' => [], 'body' => ''];
        }
        if ($method !== 'POST') {
            return ['status' => 405, 'headers' => ['Allow' => 'POST'], 'body' => ''];
        }
        if (strlen($body) > self::MAX_BODY) {
            return $this->error(null, -32600, 'Request too large');
        }
        try {
            $msg = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->error(null, -32700, 'Parse error');
        }
        if (!is_array($msg) || array_is_list($msg) && $msg !== [] || $msg === []) {
            return $this->error(null, -32600, 'Invalid Request');
        }
        $hasId = array_key_exists('id', $msg);
        $id = $msg['id'] ?? null;
        if ($hasId && !is_int($id) && !is_string($id)) {
            return $this->error(null, -32600, 'Invalid Request');
        }
        if (($msg['jsonrpc'] ?? null) !== '2.0' || !is_string($msg['method'] ?? null)) {
            return $this->error($hasId ? $id : null, -32600, 'Invalid Request');
        }
        if (!$hasId) {
            return ['status' => 202, 'headers' => [], 'body' => ''];
        }
        $params = $msg['params'] ?? [];
        if (!is_array($params)) {
            return $this->error($id, -32602, 'Invalid params');
        }

        switch ($msg['method']) {
            case 'initialize':
                $v = $params['protocolVersion'] ?? null;
                return $this->ok($id, [
                    'protocolVersion' => is_string($v) && in_array($v, self::VERSIONS, true) ? $v : self::VERSIONS[0],
                    'capabilities' => ['tools' => new \stdClass()],
                    'serverInfo' => ['name' => 'wp-site-doctor', 'version' => '0.2.4'],
                ]);
            case 'ping':
                return $this->ok($id, new \stdClass());
            case 'tools/list':
                return $this->ok($id, ['tools' => [[
                    'name' => 'quick_scan',
                    'title' => self::TITLE,
                    'description' => self::DESCRIPTION,
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => ['url' => [
                            'type' => 'string',
                            'description' => 'The website address, like mysite.com',
                        ]],
                        'required' => ['url'],
                    ],
                    'annotations' => [
                        'title' => self::TITLE,
                        'readOnlyHint' => true,
                        'openWorldHint' => true,
                    ],
                ], [
                    'name' => 'deep_scan',
                    'title' => self::DEEP_TITLE,
                    'description' => self::DEEP_DESCRIPTION,
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => [
                            'url' => [
                                'type' => 'string',
                                'description' => 'The website address, like mysite.com',
                            ],
                            'code' => [
                                'type' => 'string',
                                'description' => 'The access code from the Diagnora Site Check plugin on the site',
                            ],
                        ],
                        'required' => ['url', 'code'],
                    ],
                    'annotations' => [
                        'title' => self::DEEP_TITLE,
                        'readOnlyHint' => true,
                        'openWorldHint' => true,
                    ],
                ]]]);
            case 'tools/call':
                return $this->callTool($id, $params);
        }
        return $this->error($id, -32601, 'Method not found');
    }

    /** @param array<string, mixed> $params */
    private function callTool(int|string $id, array $params): array
    {
        $name = $params['name'] ?? null;
        if ($name !== 'quick_scan' && $name !== 'deep_scan') {
            return $this->error($id, -32602, 'Unknown tool');
        }
        $args = $params['arguments'] ?? [];
        $url = is_array($args) ? ($args['url'] ?? null) : null;
        if (!is_string($url) || trim($url) === '') {
            return $this->error($id, -32602, 'Missing url');
        }

        try {
            $normalized = UrlGuard::normalize($url);
        } catch (InvalidArgumentException) {
            return $this->ok($id, $this->toolResult($this->scan->run($url)));
        }

        if ($name === 'deep_scan') {
            try {
                // Keep the folder: WordPress may live in one, like example.com/blog/.
                $base = UrlGuard::normalizeWithPath($url);
            } catch (InvalidArgumentException) {
                return $this->ok($id, $this->toolResult($this->deepFailure('', 'invalid_url')));
            }
            return $this->deepScan($id, $url, $base, is_array($args) ? ($args['code'] ?? null) : null);
        }

        $hit = $this->cache->get($normalized);
        if ($hit !== null) {
            return $this->ok($id, $this->toolResult($hit));
        }

        $host = (string) parse_url($normalized, PHP_URL_HOST);
        $slot = $this->slots->acquire();
        if ($slot === null) {
            return $this->ok($id, $this->toolError('Busy right now. Please try again in a minute.'));
        }
        try {
            try {
                $ips = UrlGuard::assertPublic($normalized, $this->resolver);
            } catch (\Throwable $e) {
                // Stop here: no scan, no request, nothing charged. Running the scan would
                // look up DNS again, and attacker DNS can fail once and then answer.
                $result = $e instanceof InvalidArgumentException
                    ? $this->scan->failure($normalized, $e->getMessage())
                    : $this->scan->failure('', 'internal_error');
                $result['cached'] = false;
                return $this->ok($id, $this->toolResult($result));
            }
            if (!$this->limiter->allow($host, $ips)) {
                return $this->ok($id, $this->toolError($this->refusal($this->limiter)));
            }
            $result = $this->scan->run($url);
            $result['cached'] = false;
            $this->cache->put($normalized, $result);
        } finally {
            $this->slots->release($slot);
        }
        return $this->ok($id, $this->toolResult($result));
    }

    /**
     * The deep check. The code is a secret: it goes only to the connector call, and never
     * into a result, the cache, a log or an exception message. Results are never cached.
     */
    private function deepScan(int|string $id, string $url, string $base, #[\SensitiveParameter] mixed $code): array
    {
        if (!is_string($code) || $code === '' || strlen($code) > self::MAX_CODE
            || preg_match('/^[A-Za-z0-9_-]+\z/', $code) !== 1) {
            return $this->ok($id, $this->toolResult($this->deepFailure($base, 'code_invalid')));
        }

        $host = (string) parse_url($base, PHP_URL_HOST);
        $slot = $this->slots->acquire();
        if ($slot === null) {
            return $this->ok($id, $this->toolError('Busy right now. Please try again in a minute.'));
        }
        try {
            try {
                $ips = UrlGuard::assertPublic($base, $this->resolver);
            } catch (\Throwable $e) {
                return $this->ok($id, $this->toolResult($this->deepFailure(
                    $e instanceof InvalidArgumentException ? $base : '',
                    $e instanceof InvalidArgumentException ? $e->getMessage() : 'internal_error'
                )));
            }
            // Every callback is charged to its own budget, even when the code is wrong.
            if (!$this->callbacks->allow($host, $ips)) {
                return $this->ok($id, $this->toolError($this->refusal($this->callbacks)));
            }
            try {
                $res = $this->connector->fetch($base, $code);
            } catch (\Throwable) {
                return $this->ok($id, $this->toolResult($this->deepFailure($base, 'internal_error')));
            }
            if (!$res['ok'] || $res['report'] === null) {
                return $this->ok($id, $this->toolResult($this->deepFailure($base, (string) ($res['error'] ?? 'connector_error'))));
            }
            if (!$this->limiter->allow($host, $ips)) {
                return $this->ok($id, $this->toolError($this->refusal($this->limiter)));
            }
            $result = $this->scan->run($url, $res['report']);
            $result['cached'] = false;
        } finally {
            $this->slots->release($slot);
        }
        return $this->ok($id, $this->toolResult($result));
    }

    private function refusal(RateLimiter $limiter): string
    {
        return $limiter->lastRefusal() === 'global'
            ? 'Many sites are being checked right now. Please try again later.'
            : 'This site was checked a lot in the last hour. Please try again later.';
    }

    /** @return array<string, mixed> */
    private function deepFailure(string $url, string $error): array
    {
        $result = $this->scan->failure($url, $error);
        $result['cached'] = false;
        return $result;
    }

    /** @param array<string, mixed> $result */
    private function toolResult(array $result): array
    {
        return [
            'content' => [['type' => 'text', 'text' => json_encode($result, self::JSON_FLAGS)]],
            'structuredContent' => $result,
            'isError' => false,
        ];
    }

    private function toolError(string $text): array
    {
        return ['content' => [['type' => 'text', 'text' => $text]], 'isError' => true];
    }

    private function ok(int|string $id, mixed $result): array
    {
        return $this->json(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
    }

    private function error(int|string|null $id, int $code, string $message): array
    {
        return $this->json(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]]);
    }

    private function json(array $payload): array
    {
        return [
            'status' => 200,
            'headers' => ['Content-Type' => 'application/json'],
            'body' => json_encode($payload, self::JSON_FLAGS | JSON_PARTIAL_OUTPUT_ON_ERROR),
        ];
    }
}
