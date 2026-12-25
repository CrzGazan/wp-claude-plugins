<?php
declare(strict_types=1);

namespace SiteDoctor;

use InvalidArgumentException;
use SiteDoctor\Checks\CheckInterface;
use SiteDoctor\Deep\InsideChecks;
use SiteDoctor\Deep\InsideReport;
use SiteDoctor\Checks\SecurityChecks;
use SiteDoctor\Checks\SeoChecks;
use SiteDoctor\Checks\SpeedChecks;
use SiteDoctor\Checks\StabilityChecks;
use SiteDoctor\Checks\UpdatesChecks;
use SiteDoctor\Findings\Catalog;
use SiteDoctor\Findings\Finding;
use SiteDoctor\Http\CheckPage;
use SiteDoctor\Http\FetcherInterface;
use SiteDoctor\Http\Response;
use SiteDoctor\Http\UrlGuard;
use SiteDoctor\Vulns\VulnChecks;

final class QuickScan
{
    private const AREA_ORDER = ['security' => 0, 'updates' => 1, 'speed' => 2, 'stability' => 3, 'seo' => 4];
    private const MAX_EVIDENCE = 200;

    /** @var callable|null */
    private $resolver;
    /** @var callable */
    private $now;

    public function __construct(
        private FetcherInterface $fetcher,
        private Catalog $catalog,
        private WpLatest $latest,
        private VulnChecks|\Closure|null $vulns = null,
        ?callable $resolver = null,
        ?callable $now = null,
    ) {
        $this->resolver = $resolver;
        $this->now = $now ?? static fn (): string => gmdate('Y-m-d\TH:i:s\Z');
    }

    /** The vulnerability checks, built on first use so a rejected call never pays for the index. */
    private function vulns(): ?VulnChecks
    {
        if ($this->vulns instanceof \Closure) {
            $this->vulns = ($this->vulns)();
        }
        return $this->vulns;
    }

    /** @return array<string, mixed> */
    public function run(string $input, ?InsideReport $inside = null): array
    {
        $url = '';
        try {
            // A deep check keeps the WordPress folder (like /blog/). A quick check uses the host root.
            $url = $inside !== null ? UrlGuard::normalizeWithPath($input) : UrlGuard::normalize($input);
            UrlGuard::assertPublic($url, $this->resolver);
        } catch (InvalidArgumentException $e) {
            return $this->fail($url, $e->getMessage(), false, false, false);
        } catch (\Throwable) {
            return $this->fail('', 'internal_error', false, false, false);
        }

        try {
            return $this->scan($url, $inside);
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
    private function scan(string $url, ?InsideReport $inside): array
    {
        // Load the index before any scan request, so its load time is not part of the scan.
        $this->vulns();
        $ctx = new SiteContext($url, $this->fetcher);
        $home = $ctx->home();

        // A broken certificate: say so, and do not hide it behind an http fallback.
        if ($this->isCertError($home)) {
            return $this->certOnly($url, $home, $inside);
        }

        if ($this->isTransportError($home) && str_starts_with($url, 'https://')) {
            $httpUrl = 'http://' . substr($url, 8);
            $ctx = new SiteContext($httpUrl, $this->fetcher);
            $home = $ctx->home();
            $url = $httpUrl;
            if ($this->isCertError($home)) {
                return $this->certOnly($url, $home, $inside);
            }
        }

        if ($home->status === 0 && ($home->error === 'private_address' || $home->error === 'dns_failed')) {
            return $this->stop($url, $inside, 'blocked', true, true);
        }
        if ($home->error === 'too_many_redirects') {
            return $this->stop($url, $inside, 'redirect_loop', true, false);
        }
        if ($home->error !== null || $home->status === 0) {
            return $this->stop($url, $inside, 'unreachable', false, false);
        }
        if ($this->isBlocked($home)) {
            return $this->stop($url, $inside, 'blocked', true, true);
        }

        $isWp = $ctx->isWordPress();
        $updates = new UpdatesChecks($this->latest);
        $checks = [
            new SecurityChecks(),
            $updates,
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

        if ($inside !== null) {
            return $this->deepResult($url, $findings, $inside, $status, null);
        }
        $ran = false;
        if ($isWp && $this->vulns() !== null) {
            $version = $updates->visibleVersion();
            $ran = $version !== null;
            $findings = array_merge($findings, $this->vulns()->forCore($version));
        }

        return $this->result($url, $isWp, $findings, $status, false, $ran);
    }

    /**
     * A deep result: public findings, inside findings and vulnerability findings together.
     * $publicStatus null means the public side could not be read: then every area is partial.
     *
     * @param list<Finding> $findings
     * @param array<string, string>|null $publicStatus
     * @return array<string, mixed>
     */
    private function deepResult(string $url, array $findings, InsideReport $inside, ?array $publicStatus, ?string $publicError, bool $reachable = true, bool $blocked = false): array
    {
        $in = (new InsideChecks($this->latest))->run($inside);
        // Inside data wins: for an area it replaces the public status, and for a
        // repeated id it replaces the public finding.
        $insideIds = array_map(static fn (Finding $f): string => $f->id, $in['findings']);
        $findings = array_values(array_filter(
            $findings,
            static fn (Finding $f): bool => !in_array($f->id, $insideIds, true)
        ));
        array_push($findings, ...$in['findings']);
        if ($publicStatus === null) {
            $status = array_map(static fn (string $s): string => $s === 'not_checked' ? $s : 'partial', $in['status']);
        } else {
            $status = array_merge($publicStatus, $in['status']);
        }
        [$vulnFindings, $ran] = $this->deepVulns($inside);
        $out = $this->result($url, true, array_merge($findings, $vulnFindings), $status, true, $ran);
        $out['reachable'] = $reachable;
        $out['blocked'] = $blocked;
        if ($publicError !== null) {
            // The public side was not read, so a score would be a guess (and a blocked site
            // could score better than an open one). Findings and area statuses stay.
            $out['public_error'] = $publicError;
            $out['score'] = null;
            $out['verdict'] = null;
        }
        return $out;
    }

    /**
     * The public page could not be read. Without an inside report this is a failure. With one,
     * the result is still a deep result: inside and vulnerability findings, every area partial,
     * and the public problem named in reachable, blocked and public_error.
     *
     * @return array<string, mixed>
     */
    private function stop(string $url, ?InsideReport $inside, string $error, bool $reachable, bool $blocked): array
    {
        if ($inside === null) {
            return $this->fail($url, $error, $reachable, $blocked, false);
        }
        return $this->deepResult($url, [], $inside, null, $error, $reachable, $blocked);
    }

    /** @return array{0: list<Finding>, 1: bool} findings, and whether any lookup really ran */
    private function deepVulns(InsideReport $r): array
    {
        $vulns = $this->vulns();
        if ($vulns === null) {
            return [[], false];
        }
        $core = $r->wp['version'] ?? null;
        $core = is_string($core) && $core !== '' ? $core : null;
        $themes = [];
        $active = $r->themes['active'] ?? null;
        if (is_array($active)) {
            $themes[] = $active;
        }
        if (is_array($r->themes['parent'] ?? null)) {
            $themes[] = $r->themes['parent'];
        }
        foreach (is_array($r->themes['inactive'] ?? null) ? $r->themes['inactive'] : [] as $t) {
            if (is_array($t)) {
                $themes[] = $t;
            }
        }
        $themeItems = [];
        foreach ($themes as $t) {
            $themeItems[] = ['slug' => (string) ($t['slug'] ?? ''), 'version' => (string) ($t['version'] ?? ''),
                'name' => (string) ($t['name'] ?? '')];
        }
        $ran = $core !== null;
        foreach (array_merge($r->plugins, $themeItems) as $item) {
            if ((string) ($item['slug'] ?? '') !== '' && (string) ($item['version'] ?? '') !== '') {
                $ran = true;
                break;
            }
        }
        return [array_merge(
            $vulns->forCore($core),
            $vulns->forSoftware('plugin', $r->plugins),
            $vulns->forSoftware('theme', $themeItems),
        ), $ran];
    }

    /**
     * The https home failed because of its certificate. Read the certificate once
     * with checks off, report what is wrong with it, and check nothing else.
     *
     * @return array<string, mixed>
     */
    private function certOnly(string $url, Response $home, ?InsideReport $inside): array
    {
        $certUrl = $home->finalUrl !== '' ? $home->finalUrl : $url;
        if (!str_starts_with($certUrl, 'https://')) {
            return $this->stop($url, $inside, 'unreachable', false, false);
        }
        $info = $this->fetcher->certInfo($certUrl);
        $now = strtotime(($this->now)());
        $now = $now === false ? time() : $now;
        $validTo = $info['valid_to'] ?? null;
        if ($info === null) {
            // No handshake on the second try, so we cannot say the certificate is the problem.
            return $this->stop($url, $inside, 'unreachable', false, false);
        }
        if ($validTo !== null && $validTo < $now) {
            $finding = new Finding('ssl_expired', gmdate('Y-m-d', $validTo));
        } else {
            $finding = new Finding('ssl_invalid', (string) $home->error);
        }
        $status = ['security' => 'partial', 'updates' => 'not_checked', 'speed' => 'not_checked',
            'stability' => 'not_checked', 'seo' => 'not_checked'];
        if ($inside !== null) {
            return $this->deepResult($url, [$finding], $inside, null, $finding->id);
        }
        return $this->result($url, false, [$finding], $status, false, false);
    }

    /**
     * @param list<Finding> $findings
     * @param array<string, string> $status
     * @return array<string, mixed>
     */
    private function result(string $url, bool $isWp, array $findings, array $status, bool $deep = false, bool $vulnsRan = false): array
    {
        $scored = (new Scorer($this->catalog))->score($findings, $status);
        usort($findings, fn (Finding $a, Finding $b): int => $this->rank($a) <=> $this->rank($b));

        $out = [];
        foreach ($findings as $f) {
            $entry = $this->catalog->get($f->id);
            $row = [
                'id' => $f->id,
                'area' => $entry['area'],
                'severity' => $entry['severity'],
                'evidence' => mb_substr($f->evidence, 0, self::MAX_EVIDENCE),
                'title' => $entry['title'],
                // Some texts hold a {date} that depends on the site, such as the end of PHP support.
                'meaning' => strtr($entry['meaning'], ['{date}' => $f->meta['date'] ?? 'a later date']),
                'fix' => $entry['fix'],
            ];
            if (isset($f->meta['link']) && $f->meta['link'] !== '') {
                $row['source'] = [
                    'name' => 'Wordfence Intelligence',
                    'link' => $f->meta['link'],
                    'notice' => $f->meta['notice'] ?? '',
                ];
            }
            $out[] = $row;
        }

        return [
            'url' => $url,
            'mode' => $deep ? 'deep' : 'quick',
            'deep' => $deep,
            'vulns' => $vulnsRan && $this->vulns() !== null && $this->vulns()->checked() ? 'checked' : 'not_checked',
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
        return CheckPage::is($r);
    }

    private function rank(Finding $f): int
    {
        $entry = $this->catalog->get($f->id);
        if (($entry['points'] ?? null) === 0) {
            return 20 + self::AREA_ORDER[$entry['area']]; // a note, not a problem: always last
        }
        return ($entry['severity'] === 'red' ? 0 : 10) + self::AREA_ORDER[$entry['area']];
    }

    /** @return array<string, mixed> */
    private function fail(string $url, string $error, bool $reachable, bool $blocked, bool $isWp): array
    {
        return [
            'url' => $url,
            'mode' => 'quick',
            'deep' => false,
            'vulns' => 'not_checked',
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
