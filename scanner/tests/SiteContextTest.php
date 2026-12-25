<?php
declare(strict_types=1);

namespace SiteDoctor\Tests;

use PHPUnit\Framework\TestCase;
use SiteDoctor\Http\Response;
use SiteDoctor\SiteContext;
use SiteDoctor\Tests\Fakes\FakeFetcher;

final class SiteContextTest extends TestCase
{
    public function test_home_may_redirect_anywhere_probes_stay_on_host(): void
    {
        $f = new FakeFetcher();
        $ctx = new SiteContext('https://site.com/', $f);
        $ctx->home();
        $ctx->fetch('/robots.txt');
        $ctx->head('/a');
        $this->assertNull($f->stayOnFor('GET https://site.com/'));
        $this->assertSame(['site.com', 'www.site.com'], $f->stayOnFor('GET https://site.com/robots.txt'));
        $this->assertSame(['site.com', 'www.site.com'], $f->stayOnFor('HEAD https://site.com/a'));
    }

    public function test_www_twin_both_ways(): void
    {
        $f = new FakeFetcher();
        (new SiteContext('https://www.site.com', $f))->fetch('/x');
        $this->assertSame(['www.site.com', 'site.com'], $f->stayOnFor('GET https://www.site.com/x'));
    }

    public function test_wordpress_from_capped_rest_index(): void
    {
        $body = '{"name":"Blog","namespaces":["oembed\\/1.0","wp\\/v2"],"routes":{"\\/":{"namespace":"","methods":["GET"';
        $this->assertNull(json_decode($body, true));
        $f = new FakeFetcher([
            'GET https://s.com/' => Response::make(200, '<html></html>'),
            'GET https://s.com/wp-json/' => Response::make(200, $body, [], ['bytes' => 65536]),
        ]);
        $this->assertTrue((new SiteContext('https://s.com', $f))->isWordPress());
    }

    public function test_not_wordpress_from_other_json(): void
    {
        $f = new FakeFetcher([
            'GET https://s.com/' => Response::make(200, '<html></html>'),
            'GET https://s.com/wp-json/' => Response::make(200, '{"namespaces":["shop\\/v1"],"x":'),
        ]);
        $this->assertFalse((new SiteContext('https://s.com', $f))->isWordPress());
    }

    public function test_subfolder_base_probes_under_the_folder_and_links_from_the_host_root(): void
    {
        $f = new FakeFetcher();
        $ctx = new SiteContext('https://site.com/blog/', $f);
        $ctx->home();
        $ctx->fetch('/wp-json/');
        $ctx->headAt('/blog/2026/hello/');
        $this->assertSame([
            'GET https://site.com/blog/',
            'GET https://site.com/blog/wp-json/',
            'HEAD https://site.com/blog/2026/hello/',
        ], $f->requested());
        $this->assertSame('https://site.com', $ctx->origin());
        $this->assertSame(['site.com', 'www.site.com'], $f->stayOnFor('HEAD https://site.com/blog/2026/hello/'));
    }
}
