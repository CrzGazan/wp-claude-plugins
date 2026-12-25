<?php
declare(strict_types=1);

namespace SiteDoctor\Deep;

use SiteDoctor\Http\CheckPage;
use SiteDoctor\Http\CurlFetcher;
use SiteDoctor\Http\FetcherInterface;
use SiteDoctor\Http\Response;
use Throwable;

/** Calls the Diagnora Site Check plugin on the owner's site. The code goes in a header only. */
final class ConnectorClient
{
    /** @var callable(): string */
    private $random;

    public function __construct(private FetcherInterface $fetcher, ?callable $random = null)
    {
        $this->random = $random ?? static fn (): string => bin2hex(random_bytes(16));
    }

    /**
     * Read the inside report. $baseUrl is the WordPress address with its folder and a
     * trailing slash. For an http address, https is tried first, so the code crosses plain
     * http only when https does not answer at all (or sends us back to http).
     *
     * @return array{ok: bool, error: ?string, report: ?InsideReport}
     */
    public function fetch(string $baseUrl, #[\SensitiveParameter] string $code): array
    {
        if (str_starts_with($baseUrl, 'http://')) {
            $secure = 'https://' . substr($baseUrl, 7);
            [$out, $first] = $this->attempt($secure, $code);
            if (!self::noHttps($first, $secure)) {
                return $out;
            }
        }
        return $this->attempt($baseUrl, $code)[0];
    }

    /**
     * https did not answer: a transport error (no connection, bad certificate, timeout),
     * or the site sent the request back to http on the same host.
     */
    private static function noHttps(Response $first, string $secure): bool
    {
        if ($first->error !== null && $first->error !== 'offsite_redirect') {
            return true;
        }
        $host = strtolower((string) parse_url($secure, PHP_URL_HOST));
        return $first->finalUrl !== '' && str_starts_with(strtolower($first->finalUrl), 'http://')
            && strtolower((string) parse_url($first->finalUrl, PHP_URL_HOST)) === $host;
    }

    /** @return array{0: array{ok: bool, error: ?string, report: ?InsideReport}, 1: Response} the result and the first answer */
    private function attempt(string $baseUrl, #[\SensitiveParameter] string $code): array
    {
        $host = strtolower((string) parse_url($baseUrl, PHP_URL_HOST));
        $twin = str_starts_with($host, 'www.') ? substr($host, 4) : 'www.' . $host;
        $stayOn = [$host, $twin];
        $headers = ['X-Site-Doctor-Code' => $code];

        // Some page caches store REST answers by address and ignore no-store. A new random address
        // for every call means that we never get an old answer, and that nobody can guess the
        // address of a stored one. The random part is not the code.
        $random = ($this->random)();
        $first = $res = $this->fetcher->get($baseUrl . 'wp-json/site-doctor/v1/report?sdr=' . $random, $stayOn, $headers);
        if (self::redirected($res, $baseUrl)) {
            return [self::fail('connector_redirected'), $first];
        }
        if ($res->error === null && CheckPage::is($res)) {
            return [self::fail('blocked'), $first];
        }
        // No pretty permalinks: 404, or a page (often the home page) instead of JSON.
        if ($res->error === null && ($res->status === 404 || ($res->status === 200 && !self::isJsonObject($res->body)))) {
            $res = $this->fetcher->get($baseUrl . '?rest_route=/site-doctor/v1/report&sdr=' . $random, $stayOn, $headers);
            if (self::redirected($res, $baseUrl)) {
                return [self::fail('connector_redirected'), $first];
            }
            if ($res->error === null && CheckPage::is($res)) {
                return [self::fail('blocked'), $first];
            }
            if ($res->error === null && $res->status === 404) {
                return [self::fail('connector_missing'), $first];
            }
        }
        return [$this->interpret($res), $first];
    }

    private static function isJsonObject(string $body): bool
    {
        return is_array(json_decode($body, true, 64));
    }

    /**
     * The code is never sent to another origin, so an answer from one says nothing about the code.
     */
    private static function redirected(Response $res, string $baseUrl): bool
    {
        if ($res->error === 'offsite_redirect') {
            return true;
        }
        return $res->finalUrl !== '' && !CurlFetcher::sameOrigin($baseUrl, $res->finalUrl);
    }

    /** @return array{ok: bool, error: ?string, report: ?InsideReport} */
    private function interpret(Response $res): array
    {
        if ($res->error !== null) {
            return self::fail('connector_error');
        }
        try {
            $data = json_decode($res->body, true, 64, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            $data = null;
        }

        if ($res->status === 401 || $res->status === 403) {
            $pluginCode = is_array($data) && is_string($data['code'] ?? null) ? $data['code'] : '';
            // A server-level password (HTTP Basic Auth) answers before WordPress does.
            $passwordWall = $res->status === 401 && isset($res->headers['www-authenticate']);
            return self::fail(match (true) {
                $pluginCode === 'wpsdc_code_invalid' => 'code_invalid',
                $pluginCode === 'wpsdc_code_expired' => 'code_expired',
                $passwordWall => 'site_password',
                default => 'rest_blocked',
            });
        }
        if ($res->status !== 200 || !is_array($data)) {
            return self::fail('connector_error');
        }
        try {
            return ['ok' => true, 'error' => null, 'report' => InsideReport::fromArray($data)];
        } catch (Throwable) {
            return self::fail('connector_error');
        }
    }

    /** @return array{ok: bool, error: ?string, report: ?InsideReport} */
    private static function fail(string $error): array
    {
        return ['ok' => false, 'error' => $error, 'report' => null];
    }
}
