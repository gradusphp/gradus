<?php

declare(strict_types=1);

namespace Gradus\Audit;

use Composer\Semver\VersionParser;
use Gradus\Data\VersionCatalog;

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

    /**
     * @param list<int> $insecureMajors majors with no release free of known advisories (Composer blocks them)
     * @param bool $allowInsecureIntermediate keep such majors as their own steps instead of merging them into the next one
     * @param string|null $targetPhp stop PHP at this version instead of the newest the target supports (see validateTargetPhp())
     * @return list<UpgradeStep>
     */
    public function plan(int $fromLaravel, string $fromPhp, int $toLaravel, array $insecureMajors = [], bool $allowInsecureIntermediate = false, ?string $targetPhp = null): array
    {
        if ($toLaravel < $fromLaravel) {
            throw new \InvalidArgumentException("Target Laravel {$toLaravel} is older than the current {$fromLaravel}.");
        }
        foreach ([$fromLaravel, $toLaravel] as $major) {
            if (!$this->catalog->hasLaravel($major)) {
                $oldest = min(array_map('intval', $this->catalog->laravelMajors()));
                throw new \InvalidArgumentException($major < $oldest
                    ? "Gradus upgrades apps from Laravel {$oldest} on, and this one is on Laravel {$major}. Bring it to Laravel {$oldest} first, following the official upgrade guide (https://laravel.com/docs/{$oldest}.x/upgrade); Gradus takes it from there."
                    : "Laravel {$major} is not in the version catalog: run gradus data:sync, or update Gradus with gradus self-update.");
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

        $major = $fromLaravel;
        while ($major < $toLaravel) {
            $next = $major + 1;
            // An intermediate major Composer will not install securely is crossed in the same step as the next one,
            // provided one PHP version runs both ends of the jump.
            $via = [];
            // Even when no PHP runs both ends (Laravel 8 → 12): the PHP step before it then goes with it (the runner
            // merges it, since no secure set of dependencies runs the old major on that PHP either).
            while (!$allowInsecureIntermediate && $next < $toLaravel && in_array($next, $insecureMajors, true)) {
                $via[] = $next;
                $next++;
            }
            $nextPhp = $this->catalog->phpSupportedBy($next);

            // A PHP newer than the official range is left alone: the planner never downgrades.
            if (!in_array($php, $nextPhp, true) && version_compare($php, end($nextPhp), '<')) {
                $overlap = array_values(array_intersect($this->catalog->phpSupportedBy($major), $nextPhp));
                if ($overlap === [] && $via === []) {
                    throw new \RuntimeException("No PHP version supports both Laravel {$major} and {$next}.");
                }
                $together = $overlap === [];
                if ($together) {
                    // Crossing insecure majors: the lowest PHP the target major runs, deployed together with it.
                    $overlap = [$nextPhp[0]];
                }
                // With a chosen final PHP, intermediate steps do not overshoot it: the highest version up to it, else the lowest needed.
                $withinTarget = $targetPhp === null ? $overlap : array_values(array_filter($overlap, static fn (string $v) => version_compare($v, $targetPhp, '<=')));
                $target = $withinTarget !== [] ? end($withinTarget) : $overlap[0];
                $steps[] = new UpgradeStep(
                    UpgradeStep::PHP,
                    $php,
                    $target,
                    $together
                        ? "Laravel {$next} requires PHP " . $nextPhp[0] . "+, which Laravel {$major} does not run: PHP {$target} comes with the Laravel {$next} step, deployed together."
                        : "Laravel {$next} requires PHP " . $nextPhp[0] . "+; {$target} runs both Laravel {$major} and {$next}.",
                );
                $php = $target;
            }

            if ($via !== []) {
                $skipped = 'Laravel ' . implode(', ', $via);
                $reason = "{$skipped} " . (count($via) > 1 ? 'have' : 'has') . " no release without known vulnerabilities, so Composer will not install it: crossed in this step. Code changes are still applied one major at a time, one commit each.";
            } elseif ($next < $toLaravel && in_array($next, $insecureMajors, true)) {
                $reason = "Laravel {$next} has no release without known vulnerabilities: installing it needs `composer update --no-security-blocking`. Only in a sandbox, never deployed.";
            } else {
                $reason = 'One major at a time, following the official upgrade guide.';
            }
            $steps[] = new UpgradeStep(UpgradeStep::LARAVEL, (string) $major, (string) $next, $reason, $via,
                in_array($next, $insecureMajors, true));
            $major = $next;
        }

        $finalPhp = $this->catalog->phpSupportedBy($toLaravel);
        $best = $targetPhp ?? end($finalPhp);
        if (version_compare($php, $best, '<')) {
            $steps[] = new UpgradeStep(UpgradeStep::PHP, $php, $best, $targetPhp === null
                ? "Highest PHP supported by Laravel {$toLaravel}: longest security support."
                : "PHP {$best} chosen with --target-php (supported by Laravel {$toLaravel}, still receiving security fixes).");
        }

        return $steps;
    }

    /**
     * A final PHP chosen by the user must run the target Laravel and still get security fixes:
     * the point of the upgrade is to end on a supported stack.
     */
    public function validateTargetPhp(int $toLaravel, string $targetPhp, \DateTimeImmutable $today): void
    {
        $supported = $this->catalog->phpSupportedBy($toLaravel);
        if (!in_array($targetPhp, $supported, true)) {
            throw new \InvalidArgumentException("Laravel {$toLaravel} does not support PHP {$targetPhp} (supported: " . implode(', ', $supported) . ').');
        }
        $until = $this->catalog->php($targetPhp)['security_until'] ?? null;
        if (is_string($until) && new \DateTimeImmutable($until) <= $today) {
            throw new \InvalidArgumentException("PHP {$targetPhp} stopped receiving security fixes on {$until}: choose a supported version (" . implode(', ', $supported) . ').');
        }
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
