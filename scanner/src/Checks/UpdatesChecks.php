<?php
declare(strict_types=1);

namespace SiteDoctor\Checks;

use SiteDoctor\Findings\Finding;
use SiteDoctor\SiteContext;
use SiteDoctor\WpLatest;

final class UpdatesChecks implements CheckInterface
{
    private string $status = 'not_checked';
    private ?string $visible = null;

    public function __construct(private WpLatest $latest)
    {
    }

    public function area(): string
    {
        return 'updates';
    }

    public function needsWordPress(): bool
    {
        return true;
    }

    /** The core version the public pages show, after run(). */
    public function visibleVersion(): ?string
    {
        return $this->visible;
    }

    public function status(): string
    {
        return $this->status;
    }

    public function run(SiteContext $ctx): array
    {
        $this->status = 'not_checked';
        $this->visible = null;
        $home = $ctx->home();
        if ($home->error !== null || $home->status >= 400) {
            return [];
        }
        $version = $this->installedVersion($ctx);
        $this->visible = $version;
        if ($version === null) {
            return [];
        }
        $latest = $this->latest->version();
        if ($latest === null) {
            return [];
        }
        $this->status = 'partial';

        $id = self::outdatedId($version, $latest);
        return $id === null ? [] : [new Finding($id, $version . ' (latest ' . $latest . ')')];
    }

    /** Finding id for an installed core version that is behind the latest one, or null. */
    public static function outdatedId(string $installed, string $latest): ?string
    {
        $a = self::parts($installed);
        $b = self::parts($latest);
        if (version_compare(implode('.', $a), implode('.', $b), '>=')) {
            return null;
        }
        // WordPress counts 6.9 -> 7.0 as one release, like 6.8 -> 6.9.
        $releases = ($b[0] * 10 + $b[1]) - ($a[0] * 10 + $a[1]);
        return $releases >= 2 ? 'wp_outdated_major' : 'wp_outdated_minor';
    }

    /** @return array{0:int,1:int,2:int} */
    private static function parts(string $v): array
    {
        $p = array_map('intval', explode('.', $v));
        return [$p[0] ?? 0, $p[1] ?? 0, $p[2] ?? 0];
    }

    private function installedVersion(SiteContext $ctx): ?string
    {
        $v = \SiteDoctor\WpVersion::fromHtml($ctx->html());
        if ($v !== null) {
            return $v;
        }
        $r = $ctx->fetch('/readme.html');
        if ($r->status === 200 && str_contains($r->body, 'WordPress')
            && preg_match('/Version\s+(\d+\.\d+(?:\.\d+)?)/i', $r->body, $m)) {
            return $m[1];
        }
        return null;
    }
}
