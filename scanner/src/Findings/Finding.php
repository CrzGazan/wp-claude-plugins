<?php

declare(strict_types=1);

namespace SiteDoctor\Findings;

final class Finding
{
    public function __construct(
        public readonly string $id,
        public readonly string $evidence = '',
        /** @var array<string, string> keys used: link, notice, date */
        public readonly array $meta = [],
    ) {
    }
}
