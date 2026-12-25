<?php
declare(strict_types=1);

namespace SiteDoctor\Tests\Deep;

use PHPUnit\Framework\TestCase;
use SiteDoctor\Deep\ConnectorClient;
use SiteDoctor\Http\Response;
use SiteDoctor\Tests\Fakes\FakeFetcher;
use SiteDoctor\Tests\Http\CheckPageTest;

final class ConnectorClientTest extends TestCase
{
    private const BASE = 'https://example.com/';
    private const PRETTY = 'GET https://example.com/wp-json/site-doctor/v1/report';
    private const PLAIN = 'GET https://example.com/?rest_route=/site-doctor/v1/report';
    private const CODE = 'SECRETCODE_abc-123';

    private function json(array $d): string
    {
        return json_encode($d, JSON_THROW_ON_ERROR);
    }

    public function test_ok_report(): void
    {
        $f = new FakeFetcher([self::PRETTY => Response::make(200, $this->json(InsideReportTest::sample()))]);
        $res = (new ConnectorClient($f))->fetch(self::BASE, self::CODE);
        $this->assertTrue($res['ok']);
        $this->assertNull($res['error']);
        $this->assertSame('0.1.0', $res['report']->pluginVersion);
    }

    public function test_sends_code_in_header_not_url(): void
    {
        $f = new FakeFetcher([self::PRETTY => Response::make(404)]);
        $res = (new ConnectorClient($f))->fetch(self::BASE, self::CODE);
        $this->assertSame(self::CODE, $f->headersFor(self::PRETTY)['X-Site-Doctor-Code']);
        $this->assertSame(self::CODE, $f->headersFor(self::PLAIN)['X-Site-Doctor-Code']);
        foreach ($f->requested() as $r) {
            $this->assertStringNotContainsString(self::CODE, $r);
        }
        $this->assertStringNotContainsString(self::CODE, json_encode($res));
        $this->assertContains('example.com', $f->stayOnFor(self::PRETTY));
    }

    public function test_every_call_uses_a_new_random_address(): void
    {
        $f = new FakeFetcher();
        $c = new ConnectorClient($f);
        $c->fetch(self::BASE, self::CODE);
        $c->fetch(self::BASE, self::CODE);
        $this->assertCount(4, $f->rawUrls);
        $this->assertMatchesRegularExpression('~^https://example\.com/wp-json/site-doctor/v1/report\?sdr=[0-9a-f]{32}$~', $f->rawUrls[0]);
        $this->assertMatchesRegularExpression('~^https://example\.com/\?rest_route=/site-doctor/v1/report&sdr=[0-9a-f]{32}$~', $f->rawUrls[1]);
        $this->assertNotSame($f->rawUrls[0], $f->rawUrls[2]);
    }

    public function test_firewall_check_page_gives_blocked(): void
    {
        $page = Response::make(200, CheckPageTest::IMUNIFY_NEW);
        $f = new FakeFetcher([self::PRETTY => $page]);
        $this->assertSame('blocked', (new ConnectorClient($f))->fetch(self::BASE, self::CODE)['error']);
        $this->assertSame([self::PRETTY], $f->requested());
        $f = new FakeFetcher([self::PLAIN => $page]);
        $this->assertSame('blocked', (new ConnectorClient($f))->fetch(self::BASE, self::CODE)['error']);
    }

    public function test_report_that_names_a_captcha_plugin_is_not_a_check_page(): void
    {
        $d = InsideReportTest::sample();
        $d['plugins'][] = ['slug' => 'really-simple-captcha', 'name' => 'Captcha', 'version' => '2.1', 'active' => true, 'update' => null];
        $f = new FakeFetcher([self::PRETTY => Response::make(200, $this->json($d))]);
        $this->assertTrue((new ConnectorClient($f))->fetch(self::BASE, self::CODE)['ok']);
    }

    public function test_falls_back_to_rest_route_on_404(): void
    {
        $f = new FakeFetcher([self::PLAIN => Response::make(200, $this->json(InsideReportTest::sample()))]);
        $res = (new ConnectorClient($f))->fetch(self::BASE, self::CODE);
        $this->assertTrue($res['ok']);
        $this->assertSame([self::PRETTY, self::PLAIN], $f->requested());
    }

    public function test_connector_missing(): void
    {
        $res = (new ConnectorClient(new FakeFetcher()))->fetch(self::BASE, self::CODE);
        $this->assertFalse($res['ok']);
        $this->assertSame('connector_missing', $res['error']);
        $this->assertNull($res['report']);
    }

    public function test_code_invalid(): void
    {
        $f = new FakeFetcher([self::PRETTY => Response::make(401, $this->json(['code' => 'wpsdc_code_invalid']))]);
        $this->assertSame('code_invalid', (new ConnectorClient($f))->fetch(self::BASE, self::CODE)['error']);
    }

    public function test_code_expired(): void
    {
        $f = new FakeFetcher([self::PRETTY => Response::make(401, $this->json(['code' => 'wpsdc_code_expired']))]);
        $this->assertSame('code_expired', (new ConnectorClient($f))->fetch(self::BASE, self::CODE)['error']);
    }

    public function test_rest_blocked_401_without_plugin_code(): void
    {
        $f = new FakeFetcher([self::PRETTY => Response::make(403, 'Forbidden')]);
        $this->assertSame('rest_blocked', (new ConnectorClient($f))->fetch(self::BASE, self::CODE)['error']);
    }

    public function test_site_password_on_401_with_www_authenticate(): void
    {
        $f = new FakeFetcher([self::PRETTY => Response::make(401, '<html>401</html>', ['WWW-Authenticate' => 'Basic realm="HTTP Auth"'])]);
        $res = (new ConnectorClient($f))->fetch(self::BASE, self::CODE);
        $this->assertFalse($res['ok']);
        $this->assertSame('site_password', $res['error']);
    }

    public function test_plugin_code_wins_over_www_authenticate_header(): void
    {
        $f = new FakeFetcher([self::PRETTY => Response::make(401, $this->json(['code' => 'wpsdc_code_invalid']), ['www-authenticate' => 'Bearer'])]);
        $this->assertSame('code_invalid', (new ConnectorClient($f))->fetch(self::BASE, self::CODE)['error']);
    }

    public function test_rest_blocked_on_fallback_url(): void
    {
        $f = new FakeFetcher([self::PLAIN => Response::make(403, '')]);
        $this->assertSame('rest_blocked', (new ConnectorClient($f))->fetch(self::BASE, self::CODE)['error']);
    }

    public function test_connector_error_bad_json(): void
    {
        $f = new FakeFetcher([self::PRETTY => Response::make(200, '<html>not json'), self::PLAIN => Response::make(200, '<html>not json')]);
        $this->assertSame('connector_error', (new ConnectorClient($f))->fetch(self::BASE, self::CODE)['error']);
    }

    public function test_connector_error_transport_and_other_status(): void
    {
        $f = new FakeFetcher([self::PRETTY => Response::make(0, '', [], ['error' => 'timeout'])]);
        $this->assertSame('connector_error', (new ConnectorClient($f))->fetch(self::BASE, self::CODE)['error']);
        $f = new FakeFetcher([self::PRETTY => Response::make(500, 'x')]);
        $this->assertSame('connector_error', (new ConnectorClient($f))->fetch(self::BASE, self::CODE)['error']);
    }

    public function test_connector_error_wrong_schema(): void
    {
        $d = InsideReportTest::sample();
        $d['schema_version'] = 9;
        $f = new FakeFetcher([self::PRETTY => Response::make(200, $this->json($d))]);
        $this->assertSame('connector_error', (new ConnectorClient($f))->fetch(self::BASE, self::CODE)['error']);
    }

    public function test_www_redirect_gives_connector_redirected_and_code_sent_once(): void
    {
        $f = new FakeFetcher([self::PRETTY => Response::make(401, $this->json(['code' => 'wpsdc_code_invalid']), [], [
            'finalUrl' => 'https://www.example.com/wp-json/site-doctor/v1/report', 'redirects' => 1,
        ])]);
        $res = (new ConnectorClient($f))->fetch(self::BASE, self::CODE);
        $this->assertSame('connector_redirected', $res['error']);
        $this->assertSame([self::PRETTY], $f->requested());
    }

    public function test_http_to_https_redirect_gives_connector_redirected(): void
    {
        $f = new FakeFetcher([self::PRETTY => Response::make(200, $this->json(InsideReportTest::sample()), [], [
            'finalUrl' => 'http://example.com/wp-json/site-doctor/v1/report', 'redirects' => 1,
        ])]);
        $this->assertSame('connector_redirected', (new ConnectorClient($f))->fetch(self::BASE, self::CODE)['error']);
    }

    public function test_offsite_redirect_error_gives_connector_redirected(): void
    {
        $f = new FakeFetcher([self::PRETTY => Response::make(301, '', [], ['error' => 'offsite_redirect'])]);
        $this->assertSame('connector_redirected', (new ConnectorClient($f))->fetch(self::BASE, self::CODE)['error']);
    }

    public function test_same_origin_final_url_is_fine(): void
    {
        $f = new FakeFetcher([self::PRETTY => Response::make(200, $this->json(InsideReportTest::sample()), [], [
            'finalUrl' => 'https://example.com/wp-json/site-doctor/v1/report', 'redirects' => 1,
        ])]);
        $this->assertTrue((new ConnectorClient($f))->fetch(self::BASE, self::CODE)['ok']);
    }

    public function test_403_does_not_fall_back_and_404_404_makes_two_requests(): void
    {
        $f = new FakeFetcher([self::PRETTY => Response::make(403)]);
        (new ConnectorClient($f))->fetch(self::BASE, self::CODE);
        $this->assertCount(1, $f->requested());
        $f = new FakeFetcher();
        (new ConnectorClient($f))->fetch(self::BASE, self::CODE);
        $this->assertCount(2, $f->requested());
    }

    public function test_html_page_instead_of_json_falls_back_to_rest_route(): void
    {
        // Plain permalinks plus a "send 404 to the home page" plugin: wp-json lands on the home page.
        $f = new FakeFetcher([
            self::PRETTY => Response::make(200, '<html>home</html>', [], ['finalUrl' => 'https://example.com/', 'redirects' => 1]),
            self::PLAIN => Response::make(200, $this->json(InsideReportTest::sample())),
        ]);
        $res = (new ConnectorClient($f))->fetch(self::BASE, self::CODE);
        $this->assertTrue($res['ok']);
        $this->assertSame([self::PRETTY, self::PLAIN], $f->requested());
    }

    public function test_http_address_tries_https_first_and_never_sends_the_code_over_http_when_https_answers(): void
    {
        $f = new FakeFetcher([self::PRETTY => Response::make(200, $this->json(InsideReportTest::sample()))]);
        $res = (new ConnectorClient($f))->fetch('http://example.com/', self::CODE);
        $this->assertTrue($res['ok']);
        $this->assertSame([self::PRETTY], $f->requested());

        // https answers 404 twice: that is an answer, so http is not tried.
        $f = new FakeFetcher();
        $res = (new ConnectorClient($f))->fetch('http://example.com/blog/', self::CODE);
        $this->assertSame('connector_missing', $res['error']);
        foreach ($f->requested() as $r) {
            $this->assertStringStartsWith('GET https://', $r);
        }
    }

    public function test_http_is_used_only_when_https_does_not_answer(): void
    {
        $httpPretty = 'GET http://example.com/wp-json/site-doctor/v1/report';
        $f = new FakeFetcher([
            self::PRETTY => Response::make(0, '', [], ['error' => 'Failed to connect', 'errno' => 7]),
            $httpPretty => Response::make(200, $this->json(InsideReportTest::sample())),
        ]);
        $res = (new ConnectorClient($f))->fetch('http://example.com/', self::CODE);
        $this->assertTrue($res['ok']);
        $this->assertSame([self::PRETTY, $httpPretty], $f->requested());

        // The site sends https back to http on the same host: use http.
        $f = new FakeFetcher([
            self::PRETTY => Response::make(301, '', [], ['finalUrl' => 'http://example.com/wp-json/site-doctor/v1/report', 'redirects' => 1]),
            $httpPretty => Response::make(200, $this->json(InsideReportTest::sample())),
        ]);
        $this->assertTrue((new ConnectorClient($f))->fetch('http://example.com/', self::CODE)['ok']);

        // An https address never falls back to http.
        $f = new FakeFetcher([self::PRETTY => Response::make(0, '', [], ['error' => 'Failed to connect', 'errno' => 7])]);
        $this->assertSame('connector_error', (new ConnectorClient($f))->fetch(self::BASE, self::CODE)['error']);
        $this->assertSame([self::PRETTY], $f->requested());
    }
}
