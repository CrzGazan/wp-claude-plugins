<?php
declare(strict_types=1);

namespace SiteDoctor;

use InvalidArgumentException;
use SiteDoctor\Checks\CheckInterface;
use SiteDoctor\Checks\SecurityChecks;
use SiteDoctor\Checks\SeoChecks;
use SiteDoctor\Checks\SpeedChecks;
use SiteDoctor\Checks\StabilityChecks;
use SiteDoctor\Checks\UpdatesChecks;
use SiteDoctor\Findings\Catalog;
use SiteDoctor\Findings\Finding;
use SiteDoctor\Http\FetcherInterface;
use SiteDoctor\Http\Response;
use SiteDoctor\Http\UrlGuard;

final class QuickScan
{
    private const AREA_ORDER = ['security' => 0, 'updates' => 1, 'speed' => 2, 'stability' => 3, 'seo' => 4];
    private const MAX_CHALLENGE_BYTES = 20480;
    private const MAX_EVIDENCE = 200;

    /** @var callable|null */
    private $resolver;
    /** @var callable */
    private $now;

    public function __construct(
        private FetcherInterface $fetcher,
        private Catalog $catalog,
        private WpLatest $latest,
        ?callable $resolver = null,
        ?callable $now = null,
    ) {
        $this->resolver = $resolver;
        $this->now = $now ?? static fn (): string => gmdate('Y-m-d\TH:i:s\Z');
    }

    /** @return array<string, mixed> */
    public function run(string $input): array
    {
        $url = '';
        try {
            $url = UrlGuard::normalize($input);
            UrlGuard::assertPublic($url, $this->resolver);
        } catch (InvalidArgumentException $e) {
            return $this->fail($url, $e->getMessage(), false, false, false);
        } catch (\Throwable) {
            return $this->fail('', 'internal_error', false, false, false);
        }

        try {
            return $this->scan($url);
        } catch (\Throwable) {
            return $this->fail($url, 'internal_error', false, false, false);
        }
    }

    /**
     * The result for a scan that stopped before any request, such as on
     * private_address, dns_failed or internal_error. Same shape run() gives.
     *
     * @return array<string, mixed>
     */
    public function failure(string $url, string $code): array
    {
        return $this->fail($url, $code, false, false, false);
    }

    /** @return array<string, mixed> */
    private function scan(string $url): array
    {
        $ctx = new SiteContext($url, $this->fetcher);
        $home = $ctx->home();

        // A broken certificate: say so, and do not hide it behind an http fallback.
        if ($this->isCertError($home)) {
            return $this->certOnly($url, $home);
        }

        if ($this->isTransportError($home) && str_starts_with($url, 'https://')) {
            $httpUrl = 'http://' . substr($url, 8);
            $ctx = new SiteContext($httpUrl, $this->fetcher);
            $home = $ctx->home();
            $url = $httpUrl;
            if ($this->isCertError($home)) {
                return $this->certOnly($url, $home);
            }
        }

        if ($home->status === 0 && ($home->error === 'private_address' || $home->error === 'dns_failed')) {
            return $this->fail($url, 'blocked', true, true, false);
        }
        if ($home->error === 'too_many_redirects') {
            return $this->fail($url, 'redirect_loop', true, false, false);
        }
        if ($home->error !== null || $home->status === 0) {
            return $this->fail($url, 'unreachable', false, false, false);
        }
        if ($this->isBlocked($home)) {
            return $this->fail($url, 'blocked', true, true, false);
        }

        $isWp = $ctx->isWordPress();
        $checks = [
            new SecurityChecks(),
            new UpdatesChecks($this->latest),
            new SpeedChecks(),
            new StabilityChecks(),
            new SeoChecks(),
        ];

        $findings = [];
        $status = [];
        foreach ($checks as $check) {
            if ($check->needsWordPress() && !$isWp) {
                $status[$check->area()] = 'not_checked';
                continue;
            }
            $found = $check->run($ctx);
            $status[$check->area()] = $check->status();
            if ($status[$check->area()] === 'not_checked') {
                continue;
            }
            foreach ($found as $f) {
                $findings[] = $f;
            }
        }

        return $this->result($url, $isWp, $findings, $status);
    }

    /**
     * The https home failed because of its certificate. Read the certificate once
     * with checks off, report what is wrong with it, and check nothing else.
     *
     * @return array<string, mixed>
     */
    private function certOnly(string $url, Response $home): array
    {
        $certUrl = $home->finalUrl !== '' ? $home->finalUrl : $url;
        if (!str_starts_with($certUrl, 'https://')) {
            return $this->fail($url, 'unreachable', false, false, false);
        }
        $info = $this->fetcher->certInfo($certUrl);
        $now = strtotime(($this->now)());
        $now = $now === false ? time() : $now;
        $validTo = $info['valid_to'] ?? null;
        if ($info === null) {
            // No handshake on the second try, so we cannot say the certificate is the problem.
            return $this->fail($url, 'unreachable', false, false, false);
        }
        if ($validTo !== null && $validTo < $now) {
            $finding = new Finding('ssl_expired', gmdate('Y-m-d', $validTo));
        } else {
            $finding = new Finding('ssl_invalid', (string) $home->error);
        }
        $status = ['security' => 'partial', 'updates' => 'not_checked', 'speed' => 'not_checked',
            'stability' => 'not_checked', 'seo' => 'not_checked'];
        return $this->result($url, false, [$finding], $status);
    }

    /**
     * @param list<Finding> $findings
     * @param array<string, string> $status
     * @return array<string, mixed>
     */
    private function result(string $url, bool $isWp, array $findings, array $status): array
    {
        $scored = (new Scorer($this->catalog))->score($findings, $status);
        usort($findings, fn (Finding $a, Finding $b): int => $this->rank($a) <=> $this->rank($b));

        $out = [];
        foreach ($findings as $f) {
            $entry = $this->catalog->get($f->id);
            $out[] = [
                'id' => $f->id,
                'area' => $entry['area'],
                'severity' => $entry['severity'],
                'evidence' => mb_substr($f->evidence, 0, self::MAX_EVIDENCE),
                'title' => $entry['title'],
                'meaning' => $entry['meaning'],
                'fix' => $entry['fix'],
            ];
        }

        return [
            'url' => $url,
            'mode' => 'quick',
            'checked_at' => ($this->now)(),
            'reachable' => true,
            'blocked' => false,
            'is_wordpress' => $isWp,
            'score' => $scored['score'],
            'verdict' => $scored['verdict'],
            'areas' => $scored['areas'],
            'findings' => $out,
            'error' => null,
        ];
    }

    /** curl errors that mean the server's certificate failed the check. */
    private const CERT_ERRNOS = [
        60, // CURLE_PEER_FAILED_VERIFICATION (also the old CURLE_SSL_CACERT)
        51, // the old number for a failed peer check in curl before 7.62
    ];

    /**
     * Only a real certificate problem counts. Timeouts, resets and connect errors
     * do not, even when the message or the host name contains "ssl" or "tls".
     */
    private function isCertError(Response $r): bool
    {
        if ($r->status !== 0 || $r->error === null) {
            return false;
        }
        if ($r->errno !== null && in_array($r->errno, self::CERT_ERRNOS, true)) {
            return true;
        }
        return str_starts_with($r->error, 'SSL certificate problem')
            || str_contains($r->error, 'no alternative certificate subject name');
    }

    private function isTransportError(Response $r): bool
    {
        return $r->status === 0 && $r->error !== null
            && !in_array($r->error, ['request_budget', 'private_address', 'dns_failed'], true);
    }

    private function isBlocked(Response $r): bool
    {
        if ($r->status === 401 || $r->status === 403 || $r->status === 429) {
            return true;
        }
        if ($r->status >= 200 && $r->status <= 499 && strlen($r->body) < self::MAX_CHALLENGE_BYTES) {
            return stripos($r->body, 'cf-challenge') !== false || stripos($r->body, 'captcha') !== false;
        }
        return false;
    }

    private function rank(Finding $f): int
    {
        $entry = $this->catalog->get($f->id);
        return ($entry['severity'] === 'red' ? 0 : 10) + self::AREA_ORDER[$entry['area']];
    }

    /** @return array<string, mixed> */
    private function fail(string $url, string $error, bool $reachable, bool $blocked, bool $isWp): array
    {
        return [
            'url' => $url,
            'mode' => 'quick',
            'checked_at' => ($this->now)(),
            'reachable' => $reachable,
            'blocked' => $blocked,
            'is_wordpress' => $isWp,
            'score' => null,
            'verdict' => null,
            'areas' => [],
            'findings' => [],
            'error' => $error,
        ];
    }
}
