<?php

declare(strict_types=1);

namespace LaravelUpgrader\Audit;

use LaravelUpgrader\Data\VersionCatalog;
use LaravelUpgrader\Project\ProjectInspector;

/**
 * Read-only audit: nothing in the project is modified or executed.
 */
final class Auditor
{
    public function __construct(
        private readonly VersionCatalog $catalog,
        private readonly ProjectInspector $inspector,
        private readonly PackageCompatibility $compatibility,
        private readonly ?SecurityScanner $security,
        private readonly ?SecureReleaseChecker $secureReleases = null,
    ) {
    }

    public function audit(string $path, ?string $currentPhp = null, ?int $targetLaravel = null, ?\DateTimeImmutable $today = null, bool $allowInsecureIntermediate = false): AuditResult
    {
        $project = $this->inspector->inspect($path);
        $planner = new UpgradePlanner($this->catalog);
        $notes = [];

        $phpWasAssumed = $currentPhp === null;
        $currentPhp ??= $planner->assumedPhp($project->phpConstraint)
            ?? throw new \RuntimeException("Cannot infer the PHP version from '{$project->phpConstraint}'; pass --php.");

        $targetLaravel ??= $this->catalog->latestLaravelMajor();
        $insecureMajors = [];
        if ($this->secureReleases !== null && $targetLaravel > $project->laravelMajor + 1) {
            try {
                $insecureMajors = $this->secureReleases->majorsWithoutSecureRelease(range($project->laravelMajor + 1, $targetLaravel - 1));
            } catch (\Throwable $e) {
                $notes[] = 'Could not check which Laravel majors still have a secure release (' . $e->getMessage() . '): every major is planned as its own step.';
            }
        }
        $steps = $planner->plan($project->laravelMajor, $currentPhp, $targetLaravel, $insecureMajors, $allowInsecureIntermediate);
        if ($allowInsecureIntermediate && $insecureMajors !== []) {
            $notes[] = 'Intermediate Laravel ' . implode(', ', $insecureMajors) . ' kept as separate steps (--allow-insecure-intermediate): install them with `composer update --no-security-blocking`, only in a sandbox copy, and never deploy them.';
        }

        $targetPhpRange = $this->catalog->phpSupportedBy($targetLaravel);
        $targetPhp = end($targetPhpRange);

        $latestPhp = $this->catalog->latestPhp();
        if (version_compare($latestPhp, $targetPhp, '>')) {
            $notes[] = "PHP {$latestPhp} is out but Laravel {$targetLaravel} does not support it yet; the plan stops at PHP {$targetPhp}.";
        }
        if ($project->usesLegacySkeleton && $targetLaravel >= 11) {
            $notes[] = 'The app uses the pre-Laravel 11 structure (app/Http/Kernel.php). It keeps working after the upgrade; moving to the slim bootstrap/app.php structure is optional.';
        }
        if ($project->autoloadedFileCount > 0) {
            $notes[] = "{$project->autoloadedFileCount} global helper file(s) autoloaded via composer \"files\": check them for functions that now clash with framework helpers.";
        }

        $result = new AuditResult(
            project: $project,
            currentPhp: $currentPhp,
            phpWasAssumed: $phpWasAssumed,
            targetLaravel: $targetLaravel,
            targetPhp: $targetPhp,
            steps: $steps,
            packages: $this->compatibility->check($project->upgradablePackages(), $targetLaravel, $targetPhp),
            security: $this->security?->scan($project->path),
            notes: $notes,
        );
        $result->risk = RiskAssessment::assess($result, $this->catalog, $today ?? new \DateTimeImmutable('today'));

        return $result;
    }
}
