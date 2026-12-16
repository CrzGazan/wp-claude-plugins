<?php
declare(strict_types=1);

namespace SiteDoctor\Checks;

use SiteDoctor\Findings\Finding;
use SiteDoctor\SiteContext;
use SiteDoctor\WpLatest;

final class UpdatesChecks implements CheckInterface
{
    private string $status = 'not_checked';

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

    public function status(): string
    {
        return $this->status;
    }

    public function run(SiteContext $ctx): array
    {
        $this->status = 'not_checked';
        $home = $ctx->home();
        if ($home->error !== null || $home->status >= 400) {
            return [];
        }
        $version = $this->installedVersion($ctx);
        if ($version === null) {
            return [];
        }
        $latest = $this->latest->version();
        if ($latest === null) {
            return [];
        }
        $this->status = 'partial';

        $a = $this->parts($version);
        $b = $this->parts($latest);
        if (version_compare(implode('.', $a), implode('.', $b), '>=')) {
            return [];
        }
        $evidence = $version . ' (latest ' . $latest . ')';
        // WordPress counts 6.9 -> 7.0 as one release, like 6.8 -> 6.9.
        $releases = ($b[0] * 10 + $b[1]) - ($a[0] * 10 + $a[1]);
        if ($releases >= 2) {
            return [new Finding('wp_outdated_major', $evidence)];
        }
        return [new Finding('wp_outdated_minor', $evidence)];
    }

    /** @return array{0:int,1:int,2:int} */
    private function parts(string $v): array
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
