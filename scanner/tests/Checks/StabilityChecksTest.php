<?php
declare(strict_types=1);

namespace SiteDoctor\Tests\Checks;

use PHPUnit\Framework\TestCase;
use SiteDoctor\Checks\StabilityChecks;
use SiteDoctor\Http\Response;
use SiteDoctor\SiteContext;
use SiteDoctor\Tests\Fakes\FakeFetcher;

final class StabilityChecksTest extends TestCase
{
    /** @return array{0:list<string>,1:StabilityChecks,2:array<string,string>} */
    private function scan(Response $home, string $base = 'https://x'): array
    {
        $fetcher = new FakeFetcher([sprintf('GET %s/', $base) => $home]);
        $check = new StabilityChecks();
        $out = $check->run(new SiteContext($base, $fetcher));
        $ev = [];
        foreach ($out as $x) {
            $ev[$x->id] = $x->evidence;
        }
        return [array_map(fn ($x) => $x->id, $out), $check, $ev];
    }

    public function test_clean(): void
    {
        [$ids, $c] = $this->scan(Response::make(200, '<p>fine</p>'));
        $this->assertSame([], $ids);
        $this->assertSame('checked', $c->status());
        $this->assertSame('stability', $c->area());
        $this->assertFalse($c->needsWordPress());
    }

    public function test_site_error(): void
    {
        [$ids, $c, $ev] = $this->scan(Response::make(500, 'oops'));
        $this->assertSame(['site_error'], $ids);
        $this->assertSame('500', $ev['site_error']);
        $this->assertSame('checked', $c->status());
        $this->assertSame(['site_error'], $this->scan(Response::make(404, ''))[0]);
    }

    public function test_transport_error_is_not_site_error(): void
    {
        [$ids, $c] = $this->scan(Response::make(0, '', [], ['error' => 'dns']));
        $this->assertSame([], $ids);
        $this->assertSame('not_checked', $c->status());
    }

    public function test_php_errors_visible(): void
    {
        $b = '<p><b>Warning</b>: Undefined variable $x in <b>/var/www/a.php</b> on line <b>3</b></p>';
        $this->assertSame(['php_errors_visible'], $this->scan(Response::make(200, $b))[0]);
        $this->assertSame(['php_errors_visible'], $this->scan(Response::make(200, 'Fatal error: boom in /a.php on line 9'))[0]);
        $this->assertSame([], $this->scan(Response::make(200, '<p>Warning: be careful, wet floor.</p>'))[0]);
    }

    public function test_php_error_needs_php_file_and_line(): void
    {
        foreach ([
            '<p>Warning: the road is closed on line 5 of the bus route.</p>',
            '<p>Notice: our office moves. Call us on line 2.</p>',
        ] as $b) {
            $this->assertSame([], $this->scan(Response::make(200, $b))[0], $b);
        }
        $fatal = "<br />\n<b>Fatal error</b>:  Uncaught Error: Call to undefined function foo() in /var/www/wp-content/plugins/x/x.php:12\n"
            . "Stack trace:\n#0 {main}\n  thrown in <b>/var/www/wp-content/plugins/x/x.php</b> on line <b>12</b><br />";
        $this->assertSame(['php_errors_visible'], $this->scan(Response::make(200, $fatal))[0]);
        $dep = '<b>Deprecated</b>:  Creation of dynamic property in <b>/var/www/a.php</b> on line <b>7</b>';
        $this->assertSame(['php_errors_visible'], $this->scan(Response::make(200, $dep))[0]);
    }

    public function test_php_errors_ignored_in_scripts(): void
    {
        $b = '<script>var s = "Warning: x on line 3";</script><p>ok</p>';
        $this->assertSame([], $this->scan(Response::make(200, $b))[0]);
    }

    public function test_php_errors_ignored_in_code_pre_comments(): void
    {
        foreach (['<code>Warning: x on line 5</code>', '<pre class="a">Fatal error: x on line 5</pre>', '<!-- Notice: x on line 5 -->'] as $b) {
            $this->assertSame([], $this->scan(Response::make(200, '<p>post</p>' . $b))[0]);
        }
    }

    public function test_mixed_content(): void
    {
        $this->assertSame(['mixed_content'], $this->scan(Response::make(200, '<script src="http://c.com/a.js"></script>'))[0]);
        $this->assertSame(['mixed_content'], $this->scan(Response::make(200, '<img src=\'http://c.com/a.png\'>'))[0]);
        $this->assertSame(['mixed_content'], $this->scan(Response::make(200, '<link href="http://c.com/a.css" rel="stylesheet">'))[0]);
        $this->assertSame(['mixed_content'], $this->scan(Response::make(200, '<iframe src="http://c.com/f"></iframe>'))[0]);
    }

    public function test_mixed_content_negatives(): void
    {
        $this->assertSame([], $this->scan(Response::make(200, '<a href="http://c.com/">x</a><link rel="canonical" href="http://c.com/">'))[0]);
        $this->assertSame([], $this->scan(Response::make(200, '<script src="https://c.com/a.js"></script>'))[0]);
        $this->assertSame([], $this->scan(Response::make(200, '<script src="http://c.com/a.js"></script>'), 'http://x')[0]);
    }

    public function test_redirect_chain(): void
    {
        $this->assertSame(['redirect_chain'], $this->scan(Response::make(200, 'x', [], ['redirects' => 3]))[0]);
        $this->assertSame([], $this->scan(Response::make(200, 'x', [], ['redirects' => 2]))[0]);
    }
}
