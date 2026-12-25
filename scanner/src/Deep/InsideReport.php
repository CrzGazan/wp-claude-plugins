<?php
declare(strict_types=1);

namespace SiteDoctor\Deep;

use InvalidArgumentException;

/** The validated health report sent by the Diagnora Site Check plugin. */
final readonly class InsideReport
{
    private const MAX_PLUGINS = 400;
    private const MAX_STRING = 200;
    private const MAX_ITEMS = 100;
    private const MAX_DEPTH = 3;

    /**
     * @param array<string, mixed> $wp
     * @param array<string, mixed> $php
     * @param list<array<string, mixed>> $plugins
     * @param array<string, mixed> $themes
     * @param array<string, mixed> $users
     * @param array<string, mixed> $flags
     * @param list<mixed> $siteHealth
     * @param array<string, mixed> $db
     * @param array<string, mixed>|null $errors
     */
    private function __construct(
        public string $pluginVersion,
        public array $wp,
        public array $php,
        public array $plugins,
        public array $themes,
        public array $users,
        public array $flags,
        public array $siteHealth,
        public array $db,
        public bool $objectCache,
        public bool $woocommerce,
        public ?array $errors,
        public bool $backupPlugin,
        public ?int $diskFreeMb,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        if (($data['schema_version'] ?? null) !== 1) {
            throw new InvalidArgumentException('connector_error');
        }
        foreach (['wp', 'php', 'themes', 'users', 'flags', 'db'] as $key) {
            if (!isset($data[$key]) || !is_array($data[$key]) || array_is_list($data[$key]) && $data[$key] !== []) {
                throw new InvalidArgumentException('connector_error');
            }
        }
        foreach (['plugins', 'site_health'] as $key) {
            if (!isset($data[$key]) || !is_array($data[$key]) || !array_is_list($data[$key])) {
                throw new InvalidArgumentException('connector_error');
            }
        }

        // An empty JSON object decodes to [] with assoc decoding, so [] is accepted as an object.
        // Readers must use ?? defaults for every key.
        $rawInactive = $data['themes']['inactive'] ?? null;
        $data['themes']['inactive'] = [];
        foreach (is_array($rawInactive) ? $rawInactive : [] as $t) {
            if (is_array($t) && isset($t['slug']) && is_string($t['slug']) && $t['slug'] !== '') {
                $data['themes']['inactive'][] = $t;
            }
        }
        $rawParent = $data['themes']['parent'] ?? null;
        unset($data['themes']['parent']);
        $themes = self::sanitize($data['themes']);
        $themes['parent'] = null;
        if (is_array($rawParent) && isset($rawParent['slug']) && is_string($rawParent['slug']) && $rawParent['slug'] !== '') {
            $themes['parent'] = [
                'slug' => self::clamp($rawParent['slug']),
                'name' => self::clamp($rawParent['name'] ?? ''),
                'version' => self::clamp($rawParent['version'] ?? ''),
                'update' => isset($rawParent['update']) && is_string($rawParent['update']) ? self::clamp($rawParent['update']) : null,
            ];
        }
        if (!isset($themes['active']) || !is_array($themes['active'])) {
            throw new InvalidArgumentException('connector_error');
        }

        $plugins = [];
        foreach ($data['plugins'] as $p) {
            if (!is_array($p) || !isset($p['slug']) || !is_string($p['slug']) || $p['slug'] === '') {
                continue;
            }
            $plugins[] = [
                'slug' => self::clamp($p['slug']),
                'name' => self::clamp($p['name'] ?? ''),
                'version' => self::clamp($p['version'] ?? ''),
                'active' => ($p['active'] ?? false) === true,
                'update' => isset($p['update']) && is_string($p['update']) ? self::clamp($p['update']) : null,
            ];
            if (count($plugins) >= self::MAX_PLUGINS) {
                break;
            }
        }

        $errors = isset($data['errors']) && is_array($data['errors']) ? self::sanitize($data['errors']) : null;
        $disk = $data['disk_free_mb'] ?? null;

        return new self(
            self::clamp($data['plugin_version'] ?? ''),
            self::sanitize($data['wp']),
            self::sanitize($data['php']),
            $plugins,
            $themes,
            self::sanitize($data['users']),
            self::sanitize($data['flags']),
            array_values(self::sanitize($data['site_health'])),
            self::sanitize($data['db']),
            ($data['object_cache'] ?? false) === true,
            ($data['woocommerce'] ?? false) === true,
            $errors,
            ($data['backup_plugin'] ?? false) === true,
            is_int($disk) || is_float($disk) ? (int) $disk : null,
        );
    }

    private static function clamp(mixed $value): string
    {
        return is_string($value) ? mb_strcut($value, 0, self::MAX_STRING, 'UTF-8') : '';
    }

    /**
     * Keep only scalars and arrays, to a depth of 3, at most 100 items per array, strings cut to 200 bytes.
     *
     * @return array<int|string, mixed>
     */
    private static function sanitize(array $value, int $depth = 1): array
    {
        $out = [];
        foreach ($value as $k => $v) {
            if (count($out) >= self::MAX_ITEMS) {
                break;
            }
            $key = is_string($k) ? mb_strcut($k, 0, self::MAX_STRING, 'UTF-8') : $k;
            if (is_array($v)) {
                if ($depth < self::MAX_DEPTH) {
                    $out[$key] = self::sanitize($v, $depth + 1);
                }
            } elseif (is_string($v)) {
                $out[$key] = self::clamp($v);
            } elseif (is_int($v) || is_float($v) || is_bool($v) || $v === null) {
                $out[$key] = $v;
            }
        }
        return $out;
    }
}
