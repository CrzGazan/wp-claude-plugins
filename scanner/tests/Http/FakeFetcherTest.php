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
}
