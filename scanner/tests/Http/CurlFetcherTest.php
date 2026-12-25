<?php
declare(strict_types=1);

namespace SiteDoctor\Tests\Http;

use PHPUnit\Framework\TestCase;
use SiteDoctor\Http\CurlFetcher;

final class CurlFetcherTest extends TestCase
{
    public function test_budget_stops_requests(): void
    {
        $fetcher = new CurlFetcher(0);
        $response = $fetcher->get('https://example.com/');
        $this->assertSame('request_budget', $response->error);
        $this->assertSame(0, $response->status);
        $this->assertSame(0, $fetcher->count());
    }

    public function test_pin_uppercase_https_uses_443(): void
    {
        $pin = CurlFetcher::pinFor('HTTPS://Attacker.TLD/x', ['93.184.216.34']);
        $this->assertSame(443, $pin['port']);
        $this->assertSame(['attacker.tld:443:93.184.216.34'], $pin['resolve']);
    }

    public function test_pin_http_default_and_explicit_port(): void
    {
        $this->assertSame(80, CurlFetcher::pinFor('http://a.com/', ['1.2.3.4'])['port']);
        $this->assertSame(['a.com:80:1.2.3.4'], CurlFetcher::pinFor('http://a.com:80/', ['1.2.3.4'])['resolve']);
    }

    public function test_pin_brackets_ipv6_and_lists_all_ips(): void
    {
        $pin = CurlFetcher::pinFor('https://a.com/', ['93.184.216.34', '2606:2800::1']);
        $this->assertSame(['a.com:443:93.184.216.34,[2606:2800::1]'], $pin['resolve']);
    }

    public function test_accept_encoding_enabled(): void
    {
        $o = \SiteDoctor\Http\CurlFetcher::extraOptions();
        $this->assertArrayHasKey(CURLOPT_ENCODING, $o);
        $this->assertSame('', $o[CURLOPT_ENCODING]);
    }

    public function test_scan_deadline_stops_requests(): void
    {
        $t = 1000.0;
        $fetcher = new CurlFetcher(60, function () use (&$t) { return $t; });
        $t += 45.5;
        $r = $fetcher->get('https://example.com/');
        $this->assertSame('request_budget', $r->error);
        $this->assertSame(0, $r->status);
        $this->assertSame('request_budget', $fetcher->head('https://example.com/')->error);
        $this->assertSame('request_budget', $fetcher->post('https://example.com/x', '', 'text/xml')->error);
        $this->assertNull($fetcher->certInfo('https://example.com/'));
        $this->assertSame(0, $fetcher->count());
    }

    public function test_outside_deadline_removes_only_the_job_time(): void
    {
        $t = 1000.0;
        $fetcher = new CurlFetcher(60, function () use (&$t) { return $t; });
        $t += 30.0; // the callback used 30 s
        $value = $fetcher->outsideDeadline(function () use (&$t) {
            $t += 20.0; // a slow index load
            return 'loaded';
        });
        $this->assertSame('loaded', $value);
        // 45 s budget, 30 s used by the callback: 15 s left, not a fresh 45 s.
        $this->assertSame(8000, $fetcher->requestTimeoutMs());
        $t += 10.0;
        $this->assertSame(5000, $fetcher->requestTimeoutMs());
        $t += 6.0;
        $this->assertSame('request_budget', $fetcher->get('https://example.com/')->error);
    }

    public function test_outside_deadline_counts_the_time_even_when_the_job_throws(): void
    {
        $t = 1000.0;
        $fetcher = new CurlFetcher(60, function () use (&$t) { return $t; });
        try {
            $fetcher->outsideDeadline(function () use (&$t) {
                $t += 40.0;
                throw new \RuntimeException('x');
            });
        } catch (\RuntimeException) {
        }
        $this->assertSame(8000, $fetcher->requestTimeoutMs());
    }

    public function test_timeouts(): void
    {
        $this->assertSame(45, CurlFetcher::SCAN_DEADLINE);
        $this->assertSame(8, CurlFetcher::REQUEST_TIMEOUT);
        $this->assertSame(4, CurlFetcher::CONNECT_TIMEOUT);
        $t = 1000.0;
        $fetcher = new CurlFetcher(60, function () use (&$t) { return $t; });
        $this->assertSame(8000, $fetcher->requestTimeoutMs());
        $t += 40.0;
        $this->assertSame(5000, $fetcher->requestTimeoutMs());
    }

    public function test_stays_on_allowed_hosts(): void
    {
        $hosts = ['a.com', 'www.a.com'];
        $this->assertTrue(CurlFetcher::staysOn('https://www.A.com/x', $hosts));
        $this->assertTrue(CurlFetcher::staysOn('http://a.com/', $hosts));
        $this->assertFalse(CurlFetcher::staysOn('https://cdn.b.com/x', $hosts));
        $this->assertFalse(CurlFetcher::staysOn('https://a.com.evil.net/', $hosts));
        $this->assertTrue(CurlFetcher::staysOn('https://anything.net/', null));
    }

    public function test_probe_body_cap_is_64_kb(): void
    {
        $this->assertSame(2 * 1024 * 1024, CurlFetcher::maxBytes(null));
        $this->assertSame(65536, CurlFetcher::maxBytes(['a.com']));
    }

    public function test_deadline_passed_during_dns_gives_request_budget_and_no_curl_call(): void
    {
        $t = 1000.0;
        $resolver = function (string $host) use (&$t): array {
            $t += 45.5; // slow DNS uses up the rest of the scan
            return ['93.184.216.34'];
        };
        $fetcher = new CurlFetcher(60, function () use (&$t) { return $t; }, $resolver);
        $r = $fetcher->get('https://deadline.example/');
        $this->assertSame('request_budget', $r->error);
        $this->assertSame(0, $r->status);
        $this->assertSame(0, $fetcher->count());
    }

    public function test_one_ms_left_after_dns_gives_request_budget(): void
    {
        $t = 1000.0;
        $resolver = function (string $host) use (&$t): array {
            $t = 1000.0 + 45 - 0.0005;
            return ['93.184.216.34'];
        };
        $fetcher = new CurlFetcher(60, function () use (&$t) { return $t; }, $resolver);
        $this->assertSame('request_budget', $fetcher->head('https://deadline.example/')->error);
        $this->assertSame(0, $fetcher->count());
    }

    public function test_cert_info_deadline_passed_during_dns_is_null_and_no_curl_call(): void
    {
        $t = 1000.0;
        $resolver = function (string $host) use (&$t): array {
            $t += 45.5;
            return ['93.184.216.34'];
        };
        $fetcher = new CurlFetcher(60, function () use (&$t) { return $t; }, $resolver);
        $this->assertNull($fetcher->certInfo('https://deadline.example/'));
        $this->assertSame(0, $fetcher->count());
    }

    public function test_timeout_options_never_hold_a_zero_timeout(): void
    {
        foreach ([-5000, -1, 0, 1, 2, 3, 500, 3999, 4000, 4001, 7999, 8000, 8001, 60000] as $left) {
            $o = CurlFetcher::timeoutOptions($left);
            $this->assertGreaterThan(0, $o[CURLOPT_TIMEOUT_MS], (string) $left);
            $this->assertGreaterThan(0, $o[CURLOPT_CONNECTTIMEOUT_MS], (string) $left);
            $this->assertLessThanOrEqual(8000, $o[CURLOPT_TIMEOUT_MS], (string) $left);
            $this->assertLessThanOrEqual(4000, $o[CURLOPT_CONNECTTIMEOUT_MS], (string) $left);
            $this->assertLessThanOrEqual($o[CURLOPT_TIMEOUT_MS], $o[CURLOPT_CONNECTTIMEOUT_MS], (string) $left);
            $this->assertSame(1, $o[CURLOPT_LOW_SPEED_LIMIT]);
            $this->assertSame(5, $o[CURLOPT_LOW_SPEED_TIME]);
            $this->assertArrayNotHasKey(CURLOPT_CONNECTTIMEOUT, $o);
            $this->assertArrayNotHasKey(CURLOPT_TIMEOUT, $o);
        }
        $this->assertSame([CURLOPT_TIMEOUT_MS => 8000, CURLOPT_CONNECTTIMEOUT_MS => 4000, CURLOPT_LOW_SPEED_LIMIT => 1, CURLOPT_LOW_SPEED_TIME => 5],
            CurlFetcher::timeoutOptions(60000));
        $o = CurlFetcher::timeoutOptions(2500);
        $this->assertSame(2500, $o[CURLOPT_TIMEOUT_MS]);
        $this->assertSame(2500, $o[CURLOPT_CONNECTTIMEOUT_MS]);
    }

    public function test_header_lines_same_host(): void
    {
        $this->assertSame(
            ['X-Site-Doctor-Code: abc', 'Accept: x'],
            CurlFetcher::headerLines(['X-Site-Doctor-Code' => 'abc', 'Accept' => 'x'], true)
        );
    }

    public function test_header_lines_dropped_cross_host(): void
    {
        $this->assertSame([], CurlFetcher::headerLines(['X-Site-Doctor-Code' => 'abc'], false));
    }

    public function test_header_lines_reject_crlf(): void
    {
        foreach ([["X-A\r\nB" => 'v'], ['X-A' => "v\nInjected: 1"], ['X-A' => "v\r"]] as $bad) {
            try {
                CurlFetcher::headerLines($bad, true);
                $this->fail('expected InvalidArgumentException');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        // Rejected even when the headers would be dropped.
        $this->expectException(\InvalidArgumentException::class);
        CurlFetcher::headerLines(['X-A' => "v\n"], false);
    }

    public function test_same_origin_cases(): void
    {
        $o = 'https://site.com/a';
        $yes = ['https://site.com/b', 'HTTPS://SITE.com/b', 'https://site.com./b', 'https://site.com:443/b'];
        foreach ($yes as $hop) {
            $this->assertTrue(CurlFetcher::sameOrigin($o, $hop), $hop);
        }
        $no = [
            'https://www.site.com/', 'http://site.com/', 'https://site.com:8443/',
            'https://site.com@evil.com/', 'https://user:pw@site.com/', '//evil.com/x',
            'not a url', '', 'https://evil.com/',
        ];
        foreach ($no as $hop) {
            $this->assertFalse(CurlFetcher::sameOrigin($o, $hop), $hop);
        }
        $this->assertTrue(CurlFetcher::sameOrigin('http://site.com/', 'http://site.com:80/x'));
        $this->assertFalse(CurlFetcher::sameOrigin('http://site.com/', 'https://site.com/'));
        $this->assertFalse(CurlFetcher::sameOrigin('https://site.com@evil.com/', 'https://site.com@evil.com/'));
    }
}
