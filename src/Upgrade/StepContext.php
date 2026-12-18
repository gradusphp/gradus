<?php

declare(strict_types=1);

namespace Gradus\Upgrade;

use Gradus\Audit\UpgradeStep;

/** What a rule needs to know about the step being applied. */
final class StepContext
{
    /**
     * @param list<int> $majorsReached Laravel majors this step arrives at, in order (e.g. [11, 12] for 10 → 12 via 11)
     * @param array<string, string> $lockedBefore package => version before the step's composer update
     * @param array<string, string> $lockedAfter package => version after it
     */
    public function __construct(
        public readonly UpgradeStep $step,
        public readonly array $majorsReached,
        public readonly string $phpBefore,
        public readonly string $phpAfter,
        public readonly array $lockedBefore = [],
        public readonly array $lockedAfter = [],
        public readonly string $phpBinary = 'php',
    ) {
    }

    public function reachesLaravel(int $major): bool
    {
        return in_array($major, $this->majorsReached, true);
    }

    public function reachesPhp(string $minor): bool
    {
        return version_compare($this->phpBefore, $minor, '<') && version_compare($this->phpAfter, $minor, '>=');
    }

    /** True when the package's locked major goes from below $major to $major or above in this step. */
    public function packageReachesMajor(string $package, int $major): bool
    {
        $before = self::majorOf($this->lockedBefore[$package] ?? null);
        $after = self::majorOf($this->lockedAfter[$package] ?? null);

        return $before !== null && $after !== null && $before < $major && $after >= $major;
    }

    /** True when the package is installed before the step and no longer after it. */
    public function packageLeaves(string $package): bool
    {
        return isset($this->lockedBefore[$package]) && $this->lockedAfter !== [] && !isset($this->lockedAfter[$package]);
    }

    private static function majorOf(?string $version): ?int
    {
        return $version !== null && preg_match('/^v?(\d+)\./', $version, $m) ? (int) $m[1] : null;
    }
}
