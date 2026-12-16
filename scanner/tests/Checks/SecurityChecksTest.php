<?php
declare(strict_types=1);

namespace SiteDoctor\Tests\Checks;

use PHPUnit\Framework\TestCase;
use SiteDoctor\Checks\SecurityChecks;
use SiteDoctor\Http\Response;
use SiteDoctor\SiteContext;
use SiteDoctor\Tests\Fakes\FakeFetcher;

final class SecurityChecksTest extends TestCase
{
    private const NOW = 1800000000;
    private const GOOD = [
        'strict-transport-security' => 'max-age=1',
        'x-content-type-options' => 'nosniff',
        'referrer-policy' => 'same-origin',
        'x-frame-options' => 'DENY',
    ];

    /** @return list<string> */
    private function ids(array $routes, string $base = 'https://x', ?Response $home = null): array
    {
        $routes['GET ' . $base . '/'] ??= $home ?? Response::make(200, '<link href="/wp-content/a.css">', self::GOOD);
        $fetcher = new FakeFetcher($routes);
        $check = new SecurityChecks(fn () => self::NOW);
        $out = $check->run(new SiteContext($base, $fetcher));
        return array_map(fn ($x) => $x->id, $out);
    }

    public function test_version_visible_content_before_name(): void
    {
        $ids = $this->ids([], 'https://x', Response::make(200, '<link href="/wp-content/a.css"><meta content="WordPress 6.4.2" name="generator">', self::GOOD));
        $this->assertContains('wp_version_visible', $ids);
    }

    public function test_clean_site_has_no_findings(): void
    {
        $this->assertSame([], $this->ids([]));
    }

    public function test_status_is_partial_and_area(): void
    {
        $c = new SecurityChecks();
        $this->assertSame('partial', $c->status());
        $this->assertSame('security', $c->area());
    }

    public function test_ssl_missing_on_http(): void
    {
        $ids = $this->ids([], 'http://x');
        $this->assertContains('ssl_missing', $ids);
        $this->assertNotContains('hsts_missing', $ids);
    }

    public function test_ssl_missing_on_https_error(): void
    {
        $this->assertContains('ssl_missing', $this->ids([], 'https://x', Response::make(0, '', self::GOOD, ['error' => 'ssl'])));
    }

    public function test_ssl_expired_and_expiring(): void
    {
        $mk = fn (int $t) => Response::make(200, '', self::GOOD, ['cert' => ['valid_to' => $t]]);
        $this->assertContains('ssl_expired', $this->ids([], 'https://x', $mk(self::NOW - 10)));
        $ids = $this->ids([], 'https://x', $mk(self::NOW + 10 * 86400));
        $this->assertContains('ssl_expiring_soon', $ids);
        $this->assertNotContains('ssl_expired', $ids);
        $this->assertSame([], $this->ids([], 'https://x', $mk(self::NOW + 60 * 86400)));
    }

    public function test_hsts_missing(): void
    {
        $h = self::GOOD;
        unset($h['strict-transport-security']);
        $this->assertContains('hsts_missing', $this->ids([], 'https://x', Response::make(200, '', $h)));
    }

    public function test_security_headers_missing_lists_which(): void
    {
        $fetcher = new FakeFetcher(['GET https://x/' => Response::make(200, '', ['strict-transport-security' => 'a'])]);
        $out = (new SecurityChecks(fn () => self::NOW))->run(new SiteContext('https://x', $fetcher));
        $ev = '';
        foreach ($out as $f) {
            if ($f->id === 'security_headers_missing') {
                $ev = $f->evidence;
            }
        }
        $this->assertSame('x-content-type-options, referrer-policy, x-frame-options', $ev);
    }

    public function test_csp_frame_ancestors_counts_as_frame_protection(): void
    {
        $h = self::GOOD;
        unset($h['x-frame-options']);
        $h['content-security-policy'] = "frame-ancestors 'self'";
        $this->assertSame([], $this->ids([], 'https://x', Response::make(200, '', $h)));
        unset($h['content-security-policy']);
        $this->assertContains('security_headers_missing', $this->ids([], 'https://x', Response::make(200, '', $h)));
    }

    public function test_exposed_readme(): void
    {
        $this->assertContains('exposed_readme', $this->ids(['GET https://x/readme.html' => Response::make(200, 'WordPress Version 6')]));
        $this->assertNotContains('exposed_readme', $this->ids(['GET https://x/readme.html' => Response::make(200, 'hello')]));
        $this->assertNotContains('exposed_readme', $this->ids([]));
    }

    public function test_exposed_debug_log(): void
    {
        $this->assertContains('exposed_debug_log', $this->ids(['GET https://x/wp-content/debug.log' => Response::make(200, '[x] PHP Notice')]));
        $this->assertNotContains('exposed_debug_log', $this->ids(['GET https://x/wp-content/debug.log' => Response::make(200, 'nope')]));
    }

    public function test_exposed_config_backup(): void
    {
        $this->assertContains('exposed_config_backup', $this->ids(['GET https://x/wp-config.old' => Response::make(200, "define('DB_NAME'")]));
        $this->assertNotContains('exposed_config_backup', $this->ids(['GET https://x/wp-config.old' => Response::make(200, 'x')]));
        $this->assertNotContains('exposed_config_backup', $this->ids([]));
    }

    public function test_exposed_git_runs_on_any_site(): void
    {
        $home = Response::make(200, '<p>plain</p>', self::GOOD);
        $this->assertContains('exposed_git', $this->ids(['GET https://x/.git/HEAD' => Response::make(200, 'ref: refs/heads/main')], 'https://x', $home));
        $this->assertNotContains('exposed_git', $this->ids(['GET https://x/.git/HEAD' => Response::make(200, '<html>')]));
    }

    public function test_uploads_listing(): void
    {
        $this->assertContains('uploads_listing', $this->ids(['GET https://x/wp-content/uploads/' => Response::make(200, '<h1>Index of /uploads</h1>')]));
        $this->assertNotContains('uploads_listing', $this->ids(['GET https://x/wp-content/uploads/' => Response::make(403)]));
    }

    public function test_users_exposed_rest(): void
    {
        $this->assertContains('users_exposed_rest', $this->ids(['GET https://x/wp-json/wp/v2/users' => Response::make(200, '[{"id":1}]')]));
        $this->assertNotContains('users_exposed_rest', $this->ids(['GET https://x/wp-json/wp/v2/users' => Response::make(200, '[]')]));
        $this->assertNotContains('users_exposed_rest', $this->ids(['GET https://x/wp-json/wp/v2/users' => Response::make(401, '{"code":"x"}')]));
    }

    public function test_users_exposed_author(): void
    {
        $this->assertContains('users_exposed_author', $this->ids(['GET https://x/?author=1' => Response::make(200, '', [], ['finalUrl' => 'https://x/author/admin/', 'redirects' => 1])]));
        $this->assertNotContains('users_exposed_author', $this->ids(['GET https://x/?author=1' => Response::make(200, '', [], ['finalUrl' => 'https://x/?author=1'])]));
    }

    public function test_xmlrpc_open(): void
    {
        $this->assertContains('xmlrpc_open', $this->ids(['POST https://x/xmlrpc.php' => Response::make(200, '<methodResponse>')]));
        $this->assertNotContains('xmlrpc_open', $this->ids(['POST https://x/xmlrpc.php' => Response::make(405)]));
    }

    public function test_wp_version_visible(): void
    {
        $html = '<link href="/wp-content/a.css"><meta name="generator" content="WordPress 6.4.2" />';
        $fetcher = new FakeFetcher(['GET https://x/' => Response::make(200, $html, self::GOOD)]);
        $out = (new SecurityChecks(fn () => self::NOW))->run(new SiteContext('https://x', $fetcher));
        $this->assertSame('wp_version_visible', $out[0]->id);
        $this->assertSame('6.4.2', $out[0]->evidence);
        $this->assertNotContains('wp_version_visible', $this->ids([]));
    }

    public function test_skips_wp_checks_on_non_wp_site(): void
    {
        $fetcher = new FakeFetcher(['GET https://x/' => Response::make(200, '<p>hi</p>', self::GOOD)]);
        $out = (new SecurityChecks(fn () => self::NOW))->run(new SiteContext('https://x', $fetcher));
        $this->assertSame([], $out);
        $req = implode("\n", $fetcher->requested());
        $this->assertStringNotContainsString('readme.html', $req);
        $this->assertStringNotContainsString('POST', $req);
        $this->assertContains('GET https://x/.git/HEAD', $fetcher->requested());
    }

    public function test_context_caches_requests(): void
    {
        $fetcher = new FakeFetcher();
        $ctx = new SiteContext('https://x/', $fetcher);
        $ctx->home();
        $ctx->home();
        $ctx->fetch('/a');
        $ctx->fetch('/a');
        $ctx->head('/a');
        $ctx->head('/a');
        $this->assertSame(['GET https://x/', 'GET https://x/a', 'HEAD https://x/a'], $fetcher->requested());
    }

    public function test_wordpress_detected_via_wp_json(): void
    {
        $fetcher = new FakeFetcher(['GET https://x/wp-json/' => Response::make(200, '{"namespaces":["wp/v2"]}')]);
        $this->assertTrue((new SiteContext('https://x', $fetcher))->isWordPress());
        $this->assertFalse((new SiteContext('https://x', new FakeFetcher()))->isWordPress());
    }

    public function test_users_rest_ignores_error_objects_and_non_json(): void
    {
        foreach (['{"code":"rest_forbidden","message":"no"}', 'not json', '["a"]'] as $b) {
            $this->assertNotContains('users_exposed_rest', $this->ids(['GET https://x/wp-json/wp/v2/users' => Response::make(200, $b)]));
        }
    }

    public function test_xmlrpc_fault_is_not_open(): void
    {
        $this->assertNotContains('xmlrpc_open', $this->ids(['POST https://x/xmlrpc.php' => Response::make(200, '<methodResponse><fault>x</fault></methodResponse>')]));
    }

    public function test_error_home_skips_header_findings(): void
    {
        foreach ([Response::make(0, '', [], ['error' => 'timeout']), Response::make(403), Response::make(503)] as $h) {
            $this->assertSame([], $this->ids([], 'https://x', $h));
        }
    }

    public function test_ssl_missing_only_for_tls_errors(): void
    {
        foreach (['SSL certificate problem', 'TLS handshake failed', 'bad Certificate'] as $e) {
            $this->assertContains('ssl_missing', $this->ids([], 'https://x', Response::make(0, '', [], ['error' => $e])));
        }
        foreach (['Operation timed out', 'Could not resolve host', 'Connection refused'] as $e) {
            $this->assertNotContains('ssl_missing', $this->ids([], 'https://x', Response::make(0, '', [], ['error' => $e])));
        }
    }

    public function test_cert_null_fires_no_expiry(): void
    {
        $ids = $this->ids([]);
        $this->assertNotContains('ssl_expired', $ids);
        $this->assertNotContains('ssl_expiring_soon', $ids);
    }

    public function test_readme_soft_404_does_not_fire(): void
    {
        $this->assertNotContains('exposed_readme', $this->ids(['GET https://x/readme.html' => Response::make(200, 'Powered by WordPress')]));
    }

    public function test_author_cross_host_or_no_redirect_does_not_fire(): void
    {
        $this->assertNotContains('users_exposed_author', $this->ids(['GET https://x/?author=1' => Response::make(200, '', [], ['finalUrl' => 'https://evil.com/author/a/', 'redirects' => 1])]));
        $this->assertNotContains('users_exposed_author', $this->ids(['GET https://x/?author=1' => Response::make(200, '', [], ['finalUrl' => 'https://x/author/a/', 'redirects' => 0])]));
    }

    public function test_context_post(): void
    {
        $fetcher = new FakeFetcher();
        (new SiteContext('https://x/', $fetcher))->post('/p', 'b', 'text/xml');
        $this->assertSame(['POST https://x/p'], $fetcher->requested());
    }
}
