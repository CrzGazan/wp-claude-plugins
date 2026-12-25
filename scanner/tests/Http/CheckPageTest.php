<?php
declare(strict_types=1);

namespace SiteDoctor\Tests\Http;

use PHPUnit\Framework\TestCase;
use SiteDoctor\Http\CheckPage;
use SiteDoctor\Http\Response;

final class CheckPageTest extends TestCase
{
    public const IMUNIFY_OLD = '<!doctype html><html><head><meta charset="utf-8"><meta name="robots" content="noindex, nofollow">'
        . '<title>One moment, please...</title></head><body><h1>Please wait while your request is being verified...</h1>'
        . '<form id="wsidchk-form" style="display:none;" action="/z0f7" method="get"><input type="hidden" id="wsidchk" name="wsidchk"/></form>'
        . '<script>(function(){})();</script></body></html>';
    public const IMUNIFY_NEW = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1.0"><title>One moment, please...</title>'
        . '<style>.loader{width:48px}</style></head><body><div class="loader"></div><script>var a=1;</script></body></html>';

    /** @dataProvider checkPages */
    public function test_check_pages_are_found(Response $r): void
    {
        $this->assertTrue(CheckPage::is($r));
    }

    /** @return array<string, array{Response}> */
    public static function checkPages(): array
    {
        $title = static fn (string $t): string => "<html><head><title>$t</title></head><body><script>1</script></body></html>";
        return [
            'imunify360 old' => [Response::make(200, self::IMUNIFY_OLD)],
            'imunify360 new' => [Response::make(200, self::IMUNIFY_NEW)],
            'cloudflare title' => [Response::make(200, $title('Just a moment...'))],
            'cloudflare title 503' => [Response::make(503, $title('Just a moment...'))],
            'cloudflare title, big page' => [Response::make(200, $title('Just a moment...') . str_repeat('<!-- x -->', 5000))],
            'cloudflare header' => [Response::make(200, '<html></html>', ['cf-mitigated' => 'challenge'])],
            'title in capitals with an entity' => [Response::make(200, $title("\n JUST A MOMENT&hellip; "))],
            'checking your browser' => [Response::make(200, $title('Checking your browser before accessing x.com'))],
            'checking your browser, body only' => [Response::make(200, '<html><body><p>Checking your browser before accessing x.com.</p></body></html>')],
            'siteground' => [Response::make(202, '<html><head><meta http-equiv="refresh" content="0;/.well-known/sgcaptcha/?r=%2F"></head></html>')],
            'incapsula script' => [Response::make(200, '<html><head><META NAME="robots" CONTENT="noindex,nofollow"><script src="/_Incapsula_Resource?SWJIYLWA=5"></script></head><body></body></html>')],
            'incapsula text' => [Response::make(200, '<html><body><iframe src="/x">Request unsuccessful. Incapsula incident ID: 1-2</iframe></body></html>')],
            'cf-challenge' => [Response::make(200, '<div id="cf-challenge-running"></div>')],
            'captcha' => [Response::make(200, '<p>Please solve the CAPTCHA</p>')],
        ];
    }

    /** @dataProvider normalPages */
    public function test_normal_pages_are_not_check_pages(Response $r): void
    {
        $this->assertFalse(CheckPage::is($r));
    }

    /** @return array<string, array{Response}> */
    public static function normalPages(): array
    {
        $text = str_repeat('<p>Our bakery makes bread every day.</p>', 40);
        return [
            'article about it' => [Response::make(200, '<title>Why do sites say Just a moment?</title><h1>x</h1>' . $text)],
            'longer title' => [Response::make(200, '<title>One moment, please - our story</title>' . $text)],
            'phrase in a real page' => [Response::make(200, '<title>Help</title>' . $text . '<p>Checking your browser before accessing the shop.</p>')],
            'site behind incapsula' => [Response::make(200, '<title>Shop</title><script src="/_Incapsula_Resource?a=1"></script>' . $text)],
            'cloudflare script on a real page' => [Response::make(200, '<title>Shop</title>' . $text . '<script src="/cdn-cgi/challenge-platform/scripts/jsd/main.js"></script>')],
            'sitemap' => [Response::make(200, '<?xml version="1.0"?><urlset></urlset>')],
            'empty' => [Response::make(200, '')],
            'plain 404' => [Response::make(404, 'Not found')],
        ];
    }
}
