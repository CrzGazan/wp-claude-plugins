<?php
declare(strict_types=1);

namespace SiteDoctor\Http;

use InvalidArgumentException;

final class CurlFetcher implements FetcherInterface
{
    /** Whole scan, in seconds. After this every request gets a request_budget answer. */
    public const SCAN_DEADLINE = 45;
    public const REQUEST_TIMEOUT = 8;
    public const CONNECT_TIMEOUT = 4;
    private const MAX_BYTES = 2 * 1024 * 1024;
    private const PROBE_MAX_BYTES = 65536;
    private const MAX_REDIRECTS = 5;
    private const USER_AGENT = 'WP-Site-Doctor/0.1 (+https://plugins.vecto.digital/site-doctor)';

    private int $count = 0;
    /** @var callable(): float */
    private $clock;
    private float $deadline;
    /** @var callable|null DNS lookup for UrlGuard, a seam for tests */
    private $resolver;

    public function __construct(private readonly int $maxRequests = 60, ?callable $clock = null, ?callable $resolver = null)
    {
        $this->clock = $clock ?? static fn (): float => microtime(true);
        $this->resolver = $resolver;
        $this->deadline = ($this->clock)() + self::SCAN_DEADLINE;
    }

    /**
     * Run a slow one-off job (such as loading an index) without it using up the scan deadline:
     * the deadline moves later by exactly the time the job took. It never gives a fresh budget.
     * The job must not use this fetcher: a request made inside it would also run outside
     * the deadline. Use it only for local work, such as reading a file.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function outsideDeadline(callable $work): mixed
    {
        $start = ($this->clock)();
        try {
            return $work();
        } finally {
            $this->deadline += max(0.0, ($this->clock)() - $start);
        }
    }

    public function get(string $url, ?array $stayOn = null, array $headers = []): Response
    {
        return $this->fetch('GET', $url, '', '', $stayOn, $headers);
    }

    public function head(string $url, ?array $stayOn = null): Response
    {
        return $this->fetch('HEAD', $url, '', '', $stayOn);
    }

    public function post(string $url, string $body, string $contentType): Response
    {
        return $this->fetch('POST', $url, $body, $contentType);
    }

    public function count(): int
    {
        return $this->count;
    }

    /** Time left for one request: 8 s, or less when the scan deadline is near. */
    public function requestTimeoutMs(): int
    {
        $left = (int) floor(($this->deadline - ($this->clock)()) * 1000);
        return max(0, min(self::REQUEST_TIMEOUT * 1000, $left));
    }

    /**
     * Timeout options for one request with $leftMs of scan time left. Never 0, because
     * curl reads a 0 timeout as "no timeout". A transfer slower than 1 byte a second
     * for 5 seconds is stopped.
     *
     * @return array<int, int>
     */
    public static function timeoutOptions(int $leftMs): array
    {
        $total = max(1, min(self::REQUEST_TIMEOUT * 1000, $leftMs));
        return [
            CURLOPT_TIMEOUT_MS => $total,
            CURLOPT_CONNECTTIMEOUT_MS => min(self::CONNECT_TIMEOUT * 1000, $total),
            CURLOPT_LOW_SPEED_LIMIT => 1,
            CURLOPT_LOW_SPEED_TIME => 5,
        ];
    }

    /** True when the URL's host is in the list. A null list allows any host. */
    public static function staysOn(string $url, ?array $hosts): bool
    {
        if ($hosts === null) {
            return true;
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        return $host !== '' && in_array($host, array_map('strtolower', $hosts), true);
    }

    /**
     * "Name: value" lines for one hop. Empty when the hop is on another host, so a secret
     * header never leaves the original host. Names and values with CR or LF are refused.
     *
     * @param array<string, string> $headers
     * @return list<string>
     */
    public static function headerLines(array $headers, bool $sameHost): array
    {
        $lines = [];
        foreach ($headers as $name => $value) {
            $name = (string) $name;
            $value = (string) $value;
            if (preg_match('/[\r\n]/', $name . $value) === 1) {
                throw new InvalidArgumentException('Header names and values cannot contain line breaks.');
            }
            $lines[] = $name . ': ' . $value;
        }
        return $sameHost ? $lines : [];
    }

    /**
     * True when two URLs share one origin: same scheme, same host (case and a trailing dot
     * ignored) and same port (80 and 443 are the defaults). Userinfo or a bad URL means false.
     */
    public static function sameOrigin(string $original, string $hop): bool
    {
        $a = self::originOf($original);
        $b = self::originOf($hop);
        return $a !== null && $a === $b;
    }

    private static function originOf(string $url): ?string
    {
        $p = parse_url($url);
        if (!is_array($p) || isset($p['user']) || isset($p['pass'])) {
            return null;
        }
        $scheme = strtolower((string) ($p['scheme'] ?? ''));
        $host = rtrim(strtolower((string) ($p['host'] ?? '')), '.');
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }
        $port = (int) ($p['port'] ?? ($scheme === 'https' ? 443 : 80));
        return $scheme . '://' . $host . ':' . $port;
    }

    /** Body cap: 2 MB for the home page, 64 KB for probes. */
    public static function maxBytes(?array $stayOn): int
    {
        return $stayOn === null ? self::MAX_BYTES : self::PROBE_MAX_BYTES;
    }

    private function outOfBudget(): bool
    {
        return $this->count >= $this->maxRequests || $this->requestTimeoutMs() <= 0;
    }

    public function certInfo(string $url): ?array
    {
        if ($this->outOfBudget() || !str_starts_with(strtolower($url), 'https://')) {
            return null;
        }
        try {
            $ips = UrlGuard::assertPublic($url, $this->resolver);
        } catch (InvalidArgumentException) {
            return null;
        }
        // DNS can be slow: look at the clock again right before the request.
        $leftMs = $this->requestTimeoutMs();
        if ($leftMs <= 1) {
            return null;
        }
        $this->count++;
        $pin = self::pinFor($url, $ips);
        $ch = curl_init($url);
        curl_setopt_array($ch, self::timeoutOptions($leftMs) + [
            CURLOPT_RESOLVE => $pin['resolve'],
            CURLOPT_PORT => $pin['port'],
            CURLOPT_PROXY => '',
            CURLOPT_NOBODY => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_USERAGENT => self::USER_AGENT,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            // Checks off on purpose: we only read the certificate, we never trust the reply.
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_CERTINFO => true,
            CURLOPT_RETURNTRANSFER => true,
        ]);
        curl_exec($ch);
        $info = curl_getinfo($ch, CURLINFO_CERTINFO);
        curl_close($ch);
        if (!is_array($info) || $info === []) {
            return null;
        }
        return ['valid_to' => self::expiry($info)];
    }

    /** @param list<string>|null $stayOn probe mode: redirects only to these hosts, smaller body cap */
    private function fetch(string $method, string $url, string $body = '', string $contentType = '', ?array $stayOn = null, array $headers = []): Response
    {
        $redirects = 0;
        $origUrl = $url;
        // Once a hop leaves the original origin, no later hop gets the headers.
        $leftOrigin = false;
        while (true) {
            if ($this->outOfBudget()) {
                return new Response(0, [], '', 0.0, 0, $url, $redirects, 'request_budget');
            }
            try {
                $ips = UrlGuard::assertPublic($url, $this->resolver);
            } catch (InvalidArgumentException $e) {
                return new Response(0, [], '', 0.0, 0, $url, $redirects, $e->getMessage());
            }
            // DNS can be slow: look at the clock again right before the request.
            $leftMs = $this->requestTimeoutMs();
            if ($leftMs <= 1) {
                return new Response(0, [], '', 0.0, 0, $url, $redirects, 'request_budget');
            }

            if (!self::sameOrigin($origUrl, $url)) {
                $leftOrigin = true;
            }
            $sameHost = !$leftOrigin;
            $lines = $method === 'GET' ? self::headerLines($headers, $sameHost) : [];

            $this->count++;
            $response = $this->send($method, $url, $body, $contentType, $redirects, $ips, self::maxBytes($stayOn), $leftMs, $lines);

            $location = $response->headers['location'] ?? null;
            $isRedirect = $response->status >= 300 && $response->status < 400 && $location !== null;
            // POST is never replayed on a redirect: hand the 3xx back as is.
            if (!$isRedirect || $method === 'POST') {
                return $response;
            }
            if ($redirects >= self::MAX_REDIRECTS) {
                return new Response($response->status, $response->headers, '', $response->ttfb, 0, $url, $redirects, 'too_many_redirects');
            }
            $next = self::resolveLocation($url, $location);
            if (!self::staysOn($next, $stayOn)) {
                // A probe that leaves the site is not checked.
                return new Response($response->status, $response->headers, '', $response->ttfb, 0, $url, $redirects, 'offsite_redirect');
            }
            $redirects++;
            $url = $next;
            if ($response->status === 301 || $response->status === 302 || $response->status === 303) {
                $method = $method === 'HEAD' ? 'HEAD' : 'GET';
                $body = '';
            }
        }
    }

    /**
     * Port and CURLOPT_RESOLVE entry that pin a URL to its checked IPs.
     *
     * @param list<string> $ips
     * @return array{port:int, resolve:list<string>}
     */
    public static function pinFor(string $url, array $ips): array
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        $list = array_map(fn (string $ip) => str_contains($ip, ':') ? '[' . trim($ip, '[]') . ']' : $ip, $ips);
        return ['port' => $port, 'resolve' => [$host . ':' . $port . ':' . implode(',', $list)]];
    }

    /**
     * Options that shape the request. CURLOPT_ENCODING '' makes curl send Accept-Encoding for
     * every encoding it supports and decode the body. The content-encoding header stays visible.
     *
     * @return array<int, mixed>
     */
    public static function extraOptions(): array
    {
        return [CURLOPT_ENCODING => ''];
    }

    private function send(string $method, string $url, string $body, string $contentType, int $redirects, array $ips, int $maxBytes, int $leftMs, array $headerLines = []): Response
    {
        $headers = [];
        $data = '';
        $size = 0;

        // Pin the connection to the IP we checked, so DNS cannot change under us.
        $pin = self::pinFor($url, $ips);

        $ch = curl_init($url);
        curl_setopt_array($ch, self::extraOptions() + self::timeoutOptions($leftMs) + [
            CURLOPT_RESOLVE => $pin['resolve'],
            CURLOPT_PORT => $pin['port'],
            CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_USERAGENT => self::USER_AGENT,
            CURLOPT_CERTINFO => true,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$headers): int {
                $pos = strpos($line, ':');
                if ($pos !== false) {
                    $headers[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
                }
                return strlen($line);
            },
            // Stop reading once the cap is hit; the partial body is kept.
            CURLOPT_WRITEFUNCTION => function ($ch, string $chunk) use (&$data, &$size, $maxBytes): int {
                $room = $maxBytes - $size;
                if ($room <= 0) {
                    return 0;
                }
                $data .= substr($chunk, 0, $room);
                $size += min(strlen($chunk), $room);
                return strlen($chunk) > $room ? 0 : strlen($chunk);
            },
        ]);
        if ($headerLines !== []) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headerLines);
        }
        if ($method === 'HEAD') {
            curl_setopt($ch, CURLOPT_NOBODY, true);
        } elseif ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: ' . $contentType]);
        }

        curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $ttfb = (float) curl_getinfo($ch, CURLINFO_STARTTRANSFER_TIME);
        $cert = $this->readCert($ch, $url);
        curl_close($ch);

        // Hitting the body cap is expected, not a failure.
        $capped = $size >= $maxBytes && $errno === CURLE_WRITE_ERROR;
        $err = ($errno !== 0 && !$capped) ? ($error !== '' ? $error : 'curl_error_' . $errno) : null;

        return new Response($status, $headers, $data, $ttfb, $size, $url, $redirects, $err, $cert, $err === null ? null : $errno);
    }

    /** @return array{valid_to:int}|null */
    private function readCert(\CurlHandle $ch, string $url): ?array
    {
        if (!str_starts_with($url, 'https://')) {
            return null;
        }
        $time = self::expiry(curl_getinfo($ch, CURLINFO_CERTINFO));
        return $time === null ? null : ['valid_to' => $time];
    }

    /** Expiry time of the first (site) certificate in a CURLINFO_CERTINFO list. */
    private static function expiry(mixed $info): ?int
    {
        foreach (is_array($info) ? $info : [] as $cert) {
            if (isset($cert['Expire date'])) {
                $time = strtotime($cert['Expire date']);
                return $time === false ? null : $time;
            }
        }
        return null;
    }

    private static function resolveLocation(string $base, string $location): string
    {
        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }
        $parts = parse_url($base);
        $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        if (str_starts_with($location, '//')) {
            return $parts['scheme'] . ':' . $location;
        }
        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }
        $dir = rtrim(dirname($parts['path'] ?? '/'), '/');
        return $origin . $dir . '/' . $location;
    }
}
