<?php
declare(strict_types=1);

namespace SiteDoctor\Vulns;

/** Read side of the vulnerability index written by bin/update-vulns.php. */
final class VulnIndex
{
    private const MAX_AGE = 7 * 86400;

    /** @var callable */
    private $now;

    /** @var array<string, array<string, list<array<string, mixed>>>> */
    private array $shards = [];

    /** @param array<string, mixed> $data */
    private function __construct(private array $data, callable $now, private ?string $dir = null)
    {
        $this->now = $now;
    }

    public static function load(string $path, ?callable $now = null): self
    {
        $now ??= 'time';
        if (is_dir($path)) {
            $raw = @file_get_contents($path . '/meta.json');
            $meta = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($meta) || !isset($meta['built_at']) || !is_int($meta['built_at'])) {
                return new self([], $now);
            }
            return new self($meta, $now, rtrim($path, '/'));
        }
        $raw = is_file($path) ? @file_get_contents($path) : false;
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data) || !isset($data['built_at']) || !is_int($data['built_at'])) {
            return new self([], $now);
        }
        return new self($data, $now);
    }

    public function isFresh(): bool
    {
        if (!isset($this->data['built_at'])) {
            return false;
        }
        $age = ($this->now)() - $this->data['built_at'];
        return $age >= -300 && $age <= self::MAX_AGE;
    }

    /** @return list<array<string, mixed>> */
    public function lookup(string $type, string $slug, string $version): array
    {
        $hits = [];
        $v = self::normalize($version);
        foreach ($this->entries($type, $slug) as $e) {
            if ($e['from'] !== '*') {
                $c = version_compare($v, self::normalize($e['from']));
                if ($c < 0 || ($c === 0 && !$e['from_inclusive'])) {
                    continue;
                }
            }
            if ($e['to'] !== '*') {
                $c = version_compare($v, self::normalize($e['to']));
                if ($c > 0 || ($c === 0 && !$e['to_inclusive'])) {
                    continue;
                }
            }
            $e['notice'] = $this->data['notices'][$e['notice_id'] ?? -1] ?? '';
            unset($e['notice_id']);
            $hits[] = $e;
        }
        return $hits;
    }

    /** Shard file name (without .json) for a type and slug. */
    public static function shardName(string $type, string $slug): string
    {
        return $type . '-' . substr(md5(strtolower($slug)), 0, 2);
    }

    /** @return list<array<string, mixed>> */
    private function entries(string $type, string $slug): array
    {
        if ($this->dir === null) {
            return $this->data[$type][$slug] ?? [];
        }
        $name = self::shardName($type, $slug);
        if (!isset($this->shards[$name])) {
            $raw = @file_get_contents($this->dir . '/' . $name . '.json');
            $shard = is_string($raw) ? json_decode($raw, true) : null;
            $this->shards[$name] = is_array($shard) ? $shard : [];
        }
        $list = $this->shards[$name][$slug] ?? [];
        return is_array($list) ? $list : [];
    }

    /** Trim, drop a leading "v", strip trailing ".0" segments (keep at least one segment). */
    public static function normalize(string $v): string
    {
        $v = ltrim(trim($v), 'vV');
        $n = preg_replace('/(\.0+)+$/', '', $v);
        return $n === null || $n === '' ? $v : $n;
    }
}
