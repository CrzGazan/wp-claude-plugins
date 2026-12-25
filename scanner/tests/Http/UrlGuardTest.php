<?php
declare(strict_types=1);

namespace SiteDoctor\Tests\Http;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SiteDoctor\Http\UrlGuard;

final class UrlGuardTest extends TestCase
{
    public function test_normalize_adds_https_and_drops_path(): void
    {
        $this->assertSame('https://www.site.com/', UrlGuard::normalize('WWW.Site.com/about?x=1'));
    }

    public function test_normalize_strips_trailing_dot(): void
    {
        $this->assertSame('https://example.com/', UrlGuard::normalize('example.com.'));
    }

    public function test_normalize_keeps_http_if_given(): void
    {
        $this->assertSame('http://site.com/', UrlGuard::normalize('http://site.com/a'));
    }

    public function test_normalize_rejects_ftp(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_url');
        UrlGuard::normalize('ftp://site.com/');
    }

    public function test_normalize_rejects_empty(): void
    {
        $this->expectExceptionMessage('invalid_url');
        UrlGuard::normalize('   ');
    }

    /** @return array<string, array{string}> */
    public static function privateIps(): array
    {
        $ips = ['127.0.0.1', '10.1.2.3', '192.168.0.5', '172.16.0.1', '169.254.169.254', '::1', 'fd00::1',
            '::ffff:127.0.0.1', '::ffff:7f00:1', '::127.0.0.1', '64:ff9b::7f00:1', '2002:7f00:1::', 'fec0::1', 'fe80::1',
            '0.0.0.0', '100.100.100.200', '198.18.0.1', '224.0.0.1', '240.0.0.1'];
        return array_combine($ips, array_map(fn ($i) => [$i], $ips));
    }

    #[DataProvider('privateIps')]
    public function test_assert_public_rejects(string $ip): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('private_address');
        UrlGuard::assertPublic('https://evil.example/', fn () => [$ip]);
    }

    public function test_assert_public_rejects_if_any_ip_private(): void
    {
        $this->expectExceptionMessage('private_address');
        UrlGuard::assertPublic('https://x.example/', fn () => ['93.184.216.34', '10.0.0.1']);
    }

    public function test_assert_public_rejects_port_8080(): void
    {
        $this->expectExceptionMessage('private_address');
        UrlGuard::assertPublic('https://site.com:8080/', fn () => ['93.184.216.34']);
    }

    public function test_assert_public_allows_public_ip(): void
    {
        UrlGuard::assertPublic('https://site.com/', fn () => ['93.184.216.34']);
        $this->addToAssertionCount(1);
    }

    public function test_dns_failed(): void
    {
        $this->expectExceptionMessage('dns_failed');
        UrlGuard::assertPublic('https://nope.example/', fn () => false);
    }

    public function test_ipv6_literal_url_rejected(): void
    {
        $this->expectExceptionMessage('private_address');
        UrlGuard::assertPublic('http://[::1]/');
    }

    public function test_decimal_host_rejected_with_real_resolver(): void
    {
        $this->expectExceptionMessage('private_address');
        UrlGuard::assertPublic('http://2130706433/');
    }

    public function test_mixed_list_with_private_v6_rejected(): void
    {
        $this->expectExceptionMessage('private_address');
        UrlGuard::assertPublic('https://x.example/', fn () => ['93.184.216.34', 'fd00::1']);
    }

    public function test_aaaa_only_public_host_passes_and_returns_ips(): void
    {
        $ips = UrlGuard::assertPublic('https://x.example/', fn () => ['2606:2800:220:1:248:1893:25c8:1946']);
        $this->assertSame(['2606:2800:220:1:248:1893:25c8:1946'], $ips);
    }

    public function test_public_embedded_ipv4_allowed(): void
    {
        $this->assertSame(['::ffff:5db8:d822'], UrlGuard::assertPublic('https://x.example/', fn () => ['::ffff:5db8:d822']));
    }

    public function test_normalize_with_path_keeps_the_wordpress_folder(): void
    {
        $this->assertSame('https://example.com/', UrlGuard::normalizeWithPath('Example.com'));
        $this->assertSame('https://example.com/blog/', UrlGuard::normalizeWithPath('example.com/blog'));
        $this->assertSame('https://example.com/blog/', UrlGuard::normalizeWithPath('https://EXAMPLE.com/blog/?x=1#top'));
        $this->assertSame('http://example.com/a/b/', UrlGuard::normalizeWithPath('http://example.com//a///b'));
        $this->assertSame('https://example.com/Blog/', UrlGuard::normalizeWithPath('https://example.com/Blog'));
        $this->assertSame('https://example.com/my%20site/', UrlGuard::normalizeWithPath('https://example.com/my%20site/'));
    }

    /** @return array<string, array{string}> */
    public static function badPaths(): array
    {
        return [
            'dot dot' => ['https://example.com/blog/../wp-admin/'],
            'dot' => ['https://example.com/./blog/'],
            'encoded dot dot' => ['https://example.com/%2e%2e/x/'],
            'space' => ['https://example.com/my site/'],
            'backslash' => ['https://example.com/a\\b/'],
            'too long' => ['https://example.com/' . str_repeat('a', 300) . '/'],
            'ftp' => ['ftp://example.com/blog/'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badPaths')]
    public function test_normalize_with_path_rejects_odd_paths(string $url): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_url');
        UrlGuard::normalizeWithPath($url);
    }
}
