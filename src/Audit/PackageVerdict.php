<?php

declare(strict_types=1);

namespace Gradus\Audit;

use Gradus\Project\Dependency;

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
        /** Constraint to write in composer.json for the target, or null when the current one is right. */
        public readonly ?string $suggestedConstraint = null,
        /** Newest stable release compatible with the target, even outside the current constraint. */
        public readonly ?string $latestCompatible = null,
    ) {
    }

    /** No release to move to. An abandoned package that still has one works: it stays, with a line in the review. */
    public function hasNoRelease(): bool
    {
        return $this->status === self::BLOCKED || ($this->status === self::ABANDONED && $this->bestVersion === null);
    }
}
