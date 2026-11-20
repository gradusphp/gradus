<?php

declare(strict_types=1);

namespace LaravelUpgrader\Project;

final class Dependency
{
    public function __construct(
        public readonly string $name,
        public readonly string $constraint,
        public readonly ?string $installed,
        public readonly bool $dev,
    ) {
    }
}
