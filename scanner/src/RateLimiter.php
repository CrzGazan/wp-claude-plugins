<?php

declare(strict_types=1);

namespace SiteDoctor;

/**
 * Fresh scans per rolling hour: 5 per target host, 10 per target IP, 300 in total.
 * Other limits can be set, and the total can be switched off with NO_LIMIT.
 * Only hashes of hosts and IPs are stored. No caller IP is read or stored.
 */
final class RateLimiter
{
    private const HOST_LIMIT = 5;
    private const IP_LIMIT = 10;
    private const GLOBAL_LIMIT = 300;
    private const WINDOW = 3600;

    /** Pass as $globalLimit for no total limit: only the host and IP limits apply. */
    public const NO_LIMIT = false;

    use Sweeps;

    private string $dir;
    /** @var callable */
    private $now;
    /** @var callable(string): mixed */
    private $log;
    private bool $logged = false;
    private ?string $lastRefusal = null;

    private int $hostLimit;
    private int $ipLimit;
    /** @var int|false false means no total limit */
    private int|false $globalLimit;

    /**
     * Limits are per rolling hour. They default to the scan limits (null means the default).
     * $globalLimit NO_LIMIT (false) means no total limit: no global counter is read or written.
     */
    public function __construct(
        string $dir,
        ?callable $now = null,
        ?callable $sweepRoll = null,
        ?callable $log = null,
        ?int $hostLimit = null,
        ?int $ipLimit = null,
        int|false|null $globalLimit = null,
    ) {
        $this->hostLimit = $hostLimit ?? self::HOST_LIMIT;
        $this->ipLimit = $ipLimit ?? self::IP_LIMIT;
        $this->globalLimit = $globalLimit ?? self::GLOBAL_LIMIT;
        $this->sweepRoll = $sweepRoll ?? static fn (): bool => random_int(1, 50) === 1;
        $this->dir = rtrim($dir, '/');
        $this->now = $now ?? 'time';
        $this->log = $log ?? 'error_log';
    }

    /**
     * Charge one scan to the host, each of its IPs and the global counter.
     * A refused scan charges nothing.
     *
     * @param list<string> $ips the target's resolved IPs
     */
    public function allow(string $host, array $ips = []): bool
    {
        $this->lastRefusal = null;
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
            return $this->failOpen();
        }

        // file name => counter kind. Sorted so every process locks in the same order.
        $counters = [hash('sha256', strtolower($host)) => 'host'];
        foreach (array_unique(array_map('strtolower', $ips)) as $ip) {
            $counters[hash('sha256', 'ip:' . $ip)] = 'ip';
        }
        if ($this->globalLimit !== false) {
            $counters['global'] = 'global';
        }
        ksort($counters);
        $limits = ['host' => $this->hostLimit, 'ip' => $this->ipLimit, 'global' => (int) $this->globalLimit];

        $handles = [];
        try {
            foreach (array_keys($counters) as $name) {
                $fp = @fopen($this->dir . '/' . $name . '.json', 'c+');
                if ($fp === false || !flock($fp, LOCK_EX)) {
                    if ($fp !== false) {
                        fclose($fp);
                    }
                    return $this->failOpen();
                }
                $handles[$name] = $fp;
            }

            $now = (int) ($this->now)();
            $this->sweepMaybe($this->dir, $now);
            $stamps = [];
            foreach ($handles as $name => $fp) {
                $stamps[$name] = $this->read($fp, $now);
            }
            // Report the most specific reason: host, then ip, then global.
            foreach (['host', 'ip', 'global'] as $kind) {
                foreach ($stamps as $name => $list) {
                    if ($counters[$name] === $kind && count($list) >= $limits[$kind]) {
                        $this->lastRefusal = $kind;
                        return false;
                    }
                }
            }
            foreach ($handles as $name => $fp) {
                $stamps[$name][] = $now;
                ftruncate($fp, 0);
                rewind($fp);
                fwrite($fp, json_encode($stamps[$name]));
                fflush($fp);
            }
            return true;
        } finally {
            foreach ($handles as $fp) {
                flock($fp, LOCK_UN);
                fclose($fp);
            }
        }
    }

    /** Why the last allow() said no: host, ip or global. Null when it said yes. */
    public function lastRefusal(): ?string
    {
        return $this->lastRefusal;
    }

    /** @param resource $fp @return list<int> */
    private function read($fp, int $now): array
    {
        $raw = stream_get_contents($fp);
        $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
        $stamps = [];
        if (is_array($data)) {
            foreach ($data as $ts) {
                if (is_int($ts) && $ts > $now - self::WINDOW) {
                    $stamps[] = $ts;
                }
            }
        }
        return $stamps;
    }

    /** Cannot store counters: allow the scan, and say so once in the error log. */
    private function failOpen(): bool
    {
        if (!$this->logged) {
            $this->logged = true;
            ($this->log)('WP Site Doctor: rate limit storage is not writable, limits are off: ' . $this->dir);
        }
        return true;
    }
}
