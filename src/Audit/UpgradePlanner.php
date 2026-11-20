<?php

declare(strict_types=1);

namespace LaravelUpgrader\Audit;

use Composer\Semver\VersionParser;
use LaravelUpgrader\Data\VersionCatalog;

/**
 * Orders PHP and Laravel upgrades so that every intermediate state is a
 * supported combination: one Laravel major at a time, and PHP raised only
 * when the next Laravel major requires it (to the highest version both the
 * current and the next major support), then to the target's best PHP.
 */
final class UpgradePlanner
{
    public function __construct(private readonly VersionCatalog $catalog)
    {
    }

    /**
     * The PHP version to assume when the user does not say which one runs in
     * production: the lowest known version the project's constraint allows.
     */
    public function assumedPhp(string $phpConstraint): ?string
    {
        $parser = new VersionParser();
        $allowed = $parser->parseConstraints($phpConstraint);
        foreach ($this->catalog->phpVersions() as $version) {
            // "^8.0.2" allows some 8.0.x release, so 8.0 counts even though 8.0.0 does not satisfy it.
            if ($allowed->matches($parser->parseConstraints("~{$version}.0"))) {
                return $version;
            }
        }

        return null;
    }

    /** @return list<UpgradeStep> */
    public function plan(int $fromLaravel, string $fromPhp, int $toLaravel): array
    {
        if ($toLaravel < $fromLaravel) {
            throw new \InvalidArgumentException("Target Laravel {$toLaravel} is older than the current {$fromLaravel}.");
        }
        foreach ([$fromLaravel, $toLaravel] as $major) {
            if (!$this->catalog->hasLaravel($major)) {
                throw new \InvalidArgumentException("Laravel {$major} is not in the version catalog.");
            }
        }

        $steps = [];
        $php = $fromPhp;

        // The app must run on a supported PHP before touching the framework.
        $current = $this->catalog->phpSupportedBy($fromLaravel);
        if (!in_array($php, $current, true) && version_compare($php, $current[0], '<')) {
            $target = $this->pickWithin($current, $php);
            $steps[] = new UpgradeStep(UpgradeStep::PHP, $php, $target, "Laravel {$fromLaravel} does not support PHP {$php}.");
            $php = $target;
        }

        for ($major = $fromLaravel; $major < $toLaravel; $major++) {
            $next = $major + 1;
            $nextPhp = $this->catalog->phpSupportedBy($next);

            // A PHP newer than the official range is left alone: the planner never downgrades.
            if (!in_array($php, $nextPhp, true) && version_compare($php, end($nextPhp), '<')) {
                $overlap = array_values(array_intersect($this->catalog->phpSupportedBy($major), $nextPhp));
                if ($overlap === []) {
                    throw new \RuntimeException("No PHP version supports both Laravel {$major} and {$next}.");
                }
                $target = end($overlap);
                $steps[] = new UpgradeStep(
                    UpgradeStep::PHP,
                    $php,
                    $target,
                    "Laravel {$next} requires PHP " . $nextPhp[0] . "+; {$target} runs both Laravel {$major} and {$next}.",
                );
                $php = $target;
            }

            $steps[] = new UpgradeStep(UpgradeStep::LARAVEL, (string) $major, (string) $next, "One major at a time, following the official upgrade guide.");
        }

        $finalPhp = $this->catalog->phpSupportedBy($toLaravel);
        $best = end($finalPhp);
        if (version_compare($php, $best, '<')) {
            $steps[] = new UpgradeStep(UpgradeStep::PHP, $php, $best, "Highest PHP supported by Laravel {$toLaravel}: longest security support.");
        }

        return $steps;
    }

    /** Within a supported range, move to the nearest version at or above the current one. */
    private function pickWithin(array $supported, string $php): string
    {
        foreach ($supported as $version) {
            if (version_compare($version, $php, '>=')) {
                return $version;
            }
        }

        return $php;
    }
}
