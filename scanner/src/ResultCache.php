<?php

declare(strict_types=1);

namespace SiteDoctor;

/**
 * Caches successful scan results for one hour, keyed by normalized URL.
 */
final class ResultCache
{
    private const TTL = 3600;

    use Sweeps;

    private string $dir;
    /** @var callable */
    private $now;

    public function __construct(string $dir, ?callable $now = null, ?callable $sweepRoll = null)
    {
        $this->sweepRoll = $sweepRoll ?? static fn (): bool => random_int(1, 50) === 1;
        $this->dir = rtrim($dir, '/');
        $this->now = $now ?? 'time';
    }

    public function get(string $url): ?array
    {
        $raw = @file_get_contents($this->path($url));
        if ($raw === false) {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || !isset($data['t']) || !is_int($data['t']) || !is_array($data['result'] ?? null)) {
            return null;
        }
        if ((int) ($this->now)() - $data['t'] >= self::TTL) {
            return null;
        }
        $result = $data['result'];
        $result['cached'] = true;
        return $result;
    }

    public function put(string $url, array $result): void
    {
        if (($result['error'] ?? null) !== null) {
            return;
        }
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
            return;
        }
        $this->sweepMaybe($this->dir, (int) ($this->now)());
        unset($result['cached']);
        $json = json_encode(['t' => (int) ($this->now)(), 'result' => $result], JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            return;
        }
        $tmp = tempnam($this->dir, 'tmp');
        if ($tmp === false) {
            return;
        }
        if (@file_put_contents($tmp, $json) === false) {
            @unlink($tmp);
            return;
        }
        @chmod($tmp, 0664);
        if (!@rename($tmp, $this->path($url))) {
            @unlink($tmp);
        }
    }

    private function path(string $url): string
    {
        return $this->dir . '/' . hash('sha256', $url) . '.json';
    }
}
