<?php
declare(strict_types=1);

namespace SiteDoctor\Tests\Http;

use PHPUnit\Framework\TestCase;
use SiteDoctor\Http\Response;
use SiteDoctor\Tests\Fakes\FakeFetcher;

final class FakeFetcherTest extends TestCase
{
    public function test_routes_records_and_404s(): void
    {
        $f = new FakeFetcher(['GET https://x/a' => Response::make(200, 'hi', ['X-Foo' => 'bar'])]);
        $this->assertSame('hi', $f->get('https://x/a')->body);
        $this->assertSame('bar', $f->get('https://x/a')->headers['x-foo']);
        $this->assertSame(404, $f->head('https://x/a')->status);
        $this->assertSame(['GET https://x/a', 'GET https://x/a', 'HEAD https://x/a'], $f->requested());
        $this->assertSame(3, $f->count());
        $this->assertSame(2, Response::make(200, 'hi')->bytes);
    }

    public function test_fake_fetcher_records_headers(): void
    {
        $f = new FakeFetcher();
        $f->get('https://x/a', null, ['X-Site-Doctor-Code' => 'abc']);
        $f->get('https://x/b');
        $this->assertSame(['X-Site-Doctor-Code' => 'abc'], $f->headersFor('GET https://x/a'));
        $this->assertSame([], $f->headersFor('GET https://x/b'));
        $this->assertSame([], $f->headersFor('GET https://x/none'));
    }
}
