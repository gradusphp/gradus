<?php

declare(strict_types=1);

namespace Gradus\Audit;

use Gradus\Project\PackageUsages;
use Gradus\Upgrade\Decision\Decision;
use Gradus\Upgrade\Decision\DecisionCatalog;
use Gradus\Upgrade\PackageReplacement;

use Composer\Semver\VersionParser;
use Gradus\Data\VersionCatalog;
use Gradus\Project\ProjectInspector;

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

    public function audit(string $path, ?string $currentPhp = null, ?int $targetLaravel = null, ?\DateTimeImmutable $today = null, bool $allowInsecureIntermediate = false, ?string $targetPhp = null): AuditResult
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
        if ($targetPhp !== null) {
            $planner->validateTargetPhp($targetLaravel, $targetPhp, $today ?? new \DateTimeImmutable('today'));
        }
        $steps = $planner->plan($project->laravelMajor, $currentPhp, $targetLaravel, $insecureMajors, $allowInsecureIntermediate, $targetPhp, $today);
        if ($allowInsecureIntermediate && $insecureMajors !== []) {
            $notes[] = 'Intermediate Laravel ' . implode(', ', $insecureMajors) . ' kept as separate steps (--allow-insecure-intermediate): install them with `composer update --no-security-blocking`, only in a sandbox copy, and never deploy them.';
        }

        $targetPhpRange = $this->catalog->phpSupportedBy($targetLaravel);
        $chosenPhp = $targetPhp !== null;
        if (!$chosenPhp) {
            $settledPhp = $this->catalog->settledPhpFor($targetLaravel, $today);
            $targetPhp = version_compare($currentPhp, $settledPhp, '>') ? $currentPhp : $settledPhp;
        }

        $latestPhp = $this->catalog->latestPhp();
        $newestForTarget = end($targetPhpRange);
        if (!$chosenPhp && version_compare($targetPhp, $newestForTarget, '<')) {
            $released = $this->catalog->php($newestForTarget)['released'] ?? '?';
            $notes[] = "Laravel {$targetLaravel} also runs on PHP {$newestForTarget}, out since {$released}: some packages do not install on it yet, so the plan ends on PHP {$targetPhp}. To go there: --target-php={$newestForTarget}.";
        } elseif ($chosenPhp && $targetPhp !== $newestForTarget) {
            $until = $this->catalog->php($targetPhp)['security_until'] ?? '?';
            $notes[] = "PHP {$targetPhp} chosen as final version (security fixes until {$until}); Laravel {$targetLaravel} also runs on PHP {$newestForTarget}, a later step whenever you are ready.";
        } elseif ($targetPhp === $newestForTarget && version_compare($latestPhp, $targetPhp, '>')) {
            $notes[] = "PHP {$latestPhp} is out but Laravel {$targetLaravel} does not support it yet; the plan stops at PHP {$targetPhp}.";
        }
        if ($project->usesLegacySkeleton && $targetLaravel >= 11) {
            $notes[] = 'The app uses the pre-Laravel 11 structure (app/Http/Kernel.php). It keeps working after the upgrade; moving to the slim bootstrap/app.php structure is optional.';
        }
        if ($project->autoloadedFileCount > 0) {
            $notes[] = "{$project->autoloadedFileCount} global helper file(s) autoloaded via composer \"files\": check them for functions that now clash with framework helpers.";
        }

        // A package pulled in by another one can cap PHP below the target (seen: phpspreadsheet 1.x via maatwebsite/excel 3).
        $parser = new VersionParser();
        foreach ($project->indirectPhpConstraints as $name => $info) {
            try {
                $allows = $parser->parseConstraints($info['php'])->matches($parser->parseConstraints("~{$targetPhp}.0"));
            } catch (\UnexpectedValueException) {
                continue;
            }
            if (!$allows) {
                $via = $info['requiredBy'] !== [] ? ' (required by ' . implode(', ', $info['requiredBy']) . ')' : '';
                $notes[] = "{$name} {$info['version']}{$via} does not allow PHP {$targetPhp} (php {$info['php']}): Composer must move it to a newer release, which may need a new major of the package that requires it.";
            }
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
        $result->decisions = self::decisionsAhead($result);

        return $result;
    }

    /**
     * Packages the upgrade cannot move on its own (no release for the target, abandoned without a successor it can
     * take): the owner can answer them before the run with --decide, instead of being stopped half way.
     *
     * @return list<Decision>
     */
    private static function decisionsAhead(AuditResult $audit): array
    {
        $replacements = PackageReplacement::all();
        $catalog = new DecisionCatalog();
        $locked = $audit->project->dependencies;
        $decisions = [];
        foreach ($audit->packages as $name => $verdict) {
            if (!$verdict->hasNoRelease()) {
                continue;
            }
            $known = $replacements[$name] ?? null;
            $autoSuccessor = str_contains($verdict->note, 'suggested replacement:') && !($known?->keep ?? false);
            if (($known !== null && !$known->keep && ($known->from === null || $known->from <= $audit->targetLaravel)) || $autoSuccessor) {
                continue; // replaced by Gradus itself
            }
            $installed = ($locked[$name]->installed ?? null) !== null && is_dir("{$audit->project->path}/vendor/{$name}");
            $decisions[] = $catalog->blockedPackage($name, $verdict->note, $audit->targetLaravel, $installed, PackageUsages::find($audit->project->path, $name), null,
                loadsItself: PackageUsages::loadsItself($audit->project->path, $name));
        }

        return $decisions;
    }
}
