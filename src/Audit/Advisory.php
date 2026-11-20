<?php

declare(strict_types=1);

namespace LaravelUpgrader\Audit;

final class Advisory
{
    public function __construct(
        public readonly string $package,
        public readonly string $title,
        public readonly ?string $cve,
        public readonly string $severity,
        public readonly ?string $link,
    ) {
    }
}
