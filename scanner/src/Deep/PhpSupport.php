<?php
declare(strict_types=1);

namespace SiteDoctor\Deep;

/** Which PHP branches still get fixes. Dates are in UTC and inclusive. */
final class PhpSupport
{
    public const UPDATED = '2026-12-16';

    /** @var array<string, array{0:string,1:string}> branch => [active until, security until] */
    private const TABLE = [
        '7.4' => ['2021-11-28', '2022-11-28'],
        '8.0' => ['2022-11-26', '2023-11-26'],
        '8.1' => ['2023-11-25', '2025-12-31'],
        '8.2' => ['2024-12-31', '2026-12-31'],
        '8.3' => ['2025-12-31', '2027-12-31'],
        '8.4' => ['2026-12-31', '2028-12-31'],
        '8.5' => ['2027-12-31', '2029-12-31'],
    ];

    /** @return 'active'|'security'|'eol'|'unknown' */
    public static function status(string $version, int $now): string
    {
        if (preg_match('/^\s*(\d+)\.(\d+)/', $version, $m) !== 1) {
            return 'unknown';
        }
        $major = (int) $m[1];
        $minor = (int) $m[2];
        $branch = $major . '.' . $minor;
        if (!isset(self::TABLE[$branch])) {
            if ($major < 7 || ($major === 7 && $minor < 4)) {
                return 'eol';
            }
            if ($major > 8 || ($major === 8 && $minor > 5)) {
                return 'active';
            }
            return 'unknown';
        }
        [$active, $security] = self::TABLE[$branch];
        if ($now < self::endOfDay($active)) {
            return 'active';
        }
        return $now < self::endOfDay($security) ? 'security' : 'eol';
    }

    /** The last day with security fixes, like "31 December 2027". Null for a branch we do not know. */
    public static function securityUntil(string $version): ?string
    {
        if (preg_match('/^\s*(\d+\.\d+)/', $version, $m) !== 1 || !isset(self::TABLE[$m[1]])) {
            return null;
        }
        return gmdate('j F Y', (int) strtotime(self::TABLE[$m[1]][1] . ' 00:00:00 UTC'));
    }

    private static function endOfDay(string $date): int
    {
        return (int) strtotime($date . ' 00:00:00 UTC') + 86400;
    }
}
