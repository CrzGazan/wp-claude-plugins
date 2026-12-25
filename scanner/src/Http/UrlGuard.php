<?php
declare(strict_types=1);

namespace SiteDoctor\Http;

use InvalidArgumentException;

final class UrlGuard
{
    /** Turn loose input into "scheme://host/". Https is the default. */
    public static function normalize(string $input): string
    {
        $input = trim($input);
        if ($input === '') {
            throw new InvalidArgumentException('invalid_url');
        }
        if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $input)) {
            $input = 'https://' . $input;
        }
        $parts = parse_url($input);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = rtrim(strtolower((string) ($parts['host'] ?? '')), '.');
        if (($scheme !== 'http' && $scheme !== 'https') || $host === '') {
            throw new InvalidArgumentException('invalid_url');
        }
        return $scheme . '://' . $host . '/';
    }

    private const MAX_PATH = 200;

    /**
     * Like normalize(), but keep the folder: "scheme://host/folder/". Used by the deep check,
     * where WordPress may live in a folder such as /blog/. Query and fragment are dropped,
     * repeated slashes are joined and a trailing slash is added. A path with "." or ".."
     * parts, spaces, backslashes, bad escapes or odd characters is refused as invalid_url.
     */
    public static function normalizeWithPath(string $input): string
    {
        $root = self::normalize($input);
        $input = trim($input);
        if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $input)) {
            $input = 'https://' . $input;
        }
        $path = (string) (parse_url($input, PHP_URL_PATH) ?? '');
        $path = (string) preg_replace('#/+#', '/', '/' . $path . '/');
        if ($path === '/') {
            return $root;
        }
        $decoded = rawurldecode($path);
        if (strlen($path) > self::MAX_PATH
            || preg_match('#^[A-Za-z0-9._~!$&\'()*+,;=:@%/-]+$#', $path) !== 1
            || preg_match('/%(?![0-9A-Fa-f]{2})/', $path) === 1
            || preg_match('#(^|/)\.{1,2}(/|$)#', $decoded) === 1
            || preg_match('#[\x00-\x1f\x7f\\\\]#', $decoded) === 1) {
            throw new InvalidArgumentException('invalid_url');
        }
        return rtrim($root, '/') . $path;
    }

    /**
     * Refuse private, loopback, link-local and reserved addresses and odd ports.
     * Returns the list of approved IPs (v4 and v6) so the caller can pin one.
     *
     * @param callable(string): (array<int, string>|false)|null $resolver
     * @return list<string>
     */
    public static function assertPublic(string $url, ?callable $resolver = null): array
    {
        $parts = parse_url($url);
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if ($host === '') {
            throw new InvalidArgumentException('invalid_url');
        }
        $port = $parts['port'] ?? null;
        if ($port !== null && $port !== 80 && $port !== 443) {
            throw new InvalidArgumentException('private_address');
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $ips = [$host];
        } elseif (preg_match('/^(0x[0-9a-f]+|\d+)(\.(0x[0-9a-f]+|\d+))*$/', $host)) {
            // Decimal, octal or hex IPv4 tricks such as 2130706433. Never a real site.
            throw new InvalidArgumentException('private_address');
        } else {
            $ips = ($resolver ?? [self::class, 'resolve'])($host);
        }
        if (!is_array($ips) || $ips === []) {
            throw new InvalidArgumentException('dns_failed');
        }
        $approved = [];
        foreach ($ips as $ip) {
            if (!self::isPublicIp((string) $ip)) {
                throw new InvalidArgumentException('private_address');
            }
            $approved[] = (string) $ip;
        }
        return $approved;
    }

    /** @return list<string>|false A and AAAA addresses */
    public static function resolve(string $host): array|false
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (!is_array($records)) {
            return false;
        }
        $ips = [];
        foreach ($records as $r) {
            if (isset($r['ip'])) {
                $ips[] = $r['ip'];
            } elseif (isset($r['ipv6'])) {
                $ips[] = $r['ipv6'];
            }
        }
        return $ips;
    }

    /** IPv4 ranges that are not public. */
    private const BLOCKED_V4 = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16',
        '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.168.0.0/16', '198.18.0.0/15',
        '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
    ];

    private static function isPublicIp(string $ip): bool
    {
        $packed = filter_var($ip, FILTER_VALIDATE_IP) !== false ? inet_pton($ip) : false;
        if ($packed === false) {
            return false;
        }
        if (strlen($packed) === 4) {
            return self::isPublicV4($packed);
        }

        $zeroPrefix10 = substr($packed, 0, 10) === str_repeat("\0", 10);
        $mid = substr($packed, 10, 2);
        // ::ffff:a.b.c.d (mapped) and ::a.b.c.d (compatible, also :: and ::1)
        if ($zeroPrefix10 && ($mid === "\xff\xff" || $mid === "\0\0")) {
            return self::isPublicV4(substr($packed, 12, 4));
        }
        // 64:ff9b::/96 NAT64: judge the embedded IPv4
        if (substr($packed, 0, 12) === "\x00\x64\xff\x9b" . str_repeat("\0", 8)) {
            return self::isPublicV4(substr($packed, 12, 4));
        }
        // 2002::/16 6to4: judge the embedded IPv4
        if (substr($packed, 0, 2) === "\x20\x02") {
            return self::isPublicV4(substr($packed, 2, 4));
        }
        $first = ord($packed[0]);
        $second = ord($packed[1]);
        if (($first & 0xFE) === 0xFC) {                          // fc00::/7 unique local
            return false;
        }
        if ($first === 0xFE && ($second & 0xC0) !== 0) {         // fe80::/10 and fec0::/10
            return false;
        }
        if ($first === 0xFF) {                                    // multicast
            return false;
        }
        if (substr($packed, 0, 4) === "\x20\x01\x0d\xb8") {      // 2001:db8::/32 documentation
            return false;
        }
        return true;
    }

    private static function isPublicV4(string $packed): bool
    {
        $ip = inet_ntop($packed);
        foreach (self::BLOCKED_V4 as $cidr) {
            if (self::inCidr($ip, $cidr)) {
                return false;
            }
        }
        return true;
    }

    private static function inCidr(string $ip, string $cidr): bool
    {
        [$net, $bits] = explode('/', $cidr);
        $mask = $bits === '0' ? 0 : (~0 << (32 - (int) $bits)) & 0xFFFFFFFF;
        return (ip2long($ip) & $mask) === (ip2long($net) & $mask);
    }
}
