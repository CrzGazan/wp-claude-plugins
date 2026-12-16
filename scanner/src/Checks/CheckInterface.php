<?php
declare(strict_types=1);

namespace SiteDoctor\Checks;

use SiteDoctor\Findings\Finding;
use SiteDoctor\SiteContext;

interface CheckInterface
{
    /** @return list<Finding> */
    public function run(SiteContext $ctx): array;

    public function area(): string;

    public function needsWordPress(): bool;

    /** 'checked' | 'partial' | 'not_checked'. Valid after run(). */
    public function status(): string;
}
