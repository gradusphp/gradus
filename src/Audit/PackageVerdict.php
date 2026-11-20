<?php

declare(strict_types=1);

namespace LaravelUpgrader\Audit;

use LaravelUpgrader\Project\Dependency;

final class PackageVerdict
{
    /** A compatible release fits the current constraint: `composer update` is enough. */
    public const OK = 'ok';
    /** A compatible release exists but needs a new constraint (usually a major bump). */
    public const BUMP = 'bump';
    /** No compatible release: the upgrade is blocked until the package is replaced. */
    public const BLOCKED = 'blocked';
    /** Compatible today, but no longer maintained. */
    public const ABANDONED = 'abandoned';
    /** Could not be checked automatically. */
    public const UNKNOWN = 'unknown';

    public function __construct(
        public readonly Dependency $dependency,
        public readonly string $status,
        public readonly ?string $bestVersion,
        public readonly string $note,
    ) {
    }
}
