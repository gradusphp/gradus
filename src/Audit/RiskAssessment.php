<?php

declare(strict_types=1);

namespace LaravelUpgrader\Audit;

use LaravelUpgrader\Data\VersionCatalog;

/**
 * Two separate scores, because they answer different questions:
 *  - urgency:    how exposed the app is today if nothing changes;
 *  - difficulty: how likely the upgrade is to break something.
 * Each is 0–100 with the reasons that produced it.
 */
final class RiskAssessment
{
    /**
     * @param list<string> $urgencyReasons
     * @param list<string> $difficultyReasons
     */
    public function __construct(
        public readonly int $urgency,
        public readonly array $urgencyReasons,
        public readonly int $difficulty,
        public readonly array $difficultyReasons,
    ) {
    }

    public static function level(int $score): string
    {
        return match (true) {
            $score >= 60 => 'high',
            $score >= 30 => 'medium',
            default => 'low',
        };
    }

    public static function assess(AuditResult $audit, VersionCatalog $catalog, \DateTimeImmutable $today): self
    {
        $project = $audit->project;
        $urgency = 0;
        $urgencyReasons = [];
        $difficulty = 0;
        $difficultyReasons = [];

        $laravel = $catalog->laravel($project->laravelMajor);
        if (new \DateTimeImmutable($laravel['security_until']) < $today) {
            $urgency += 30;
            $urgencyReasons[] = "Laravel {$project->laravelMajor} stopped receiving security fixes on {$laravel['security_until']}.";
        }

        $php = $catalog->php($audit->currentPhp);
        if ($php !== null && new \DateTimeImmutable($php['security_until']) < $today) {
            $urgency += 20;
            $urgencyReasons[] = "PHP {$audit->currentPhp} stopped receiving security fixes on {$php['security_until']}.";
        }

        if ($audit->security !== null) {
            // Dev-only packages (test tools, debug helpers) are not deployed: they do not make production urgent.
            $counts = $audit->security->production($project->devOnlyPackages)->countBySeverity();
            $urgency += min(40, $counts['critical'] * 15) + min(20, $counts['high'] * 2) + min(10, $counts['medium']);
            if ($counts['critical'] + $counts['high'] > 0) {
                $urgencyReasons[] = "{$counts['critical']} critical and {$counts['high']} high-severity known vulnerabilities in production packages.";
            }
        }

        $majors = $audit->targetLaravel - $project->laravelMajor;
        if ($majors > 0) {
            $difficulty += $majors * 10;
            $difficultyReasons[] = "{$majors} Laravel major version(s) to cross.";
        }

        $phpSteps = count(array_filter($audit->steps, static fn (UpgradeStep $s) => $s->kind === UpgradeStep::PHP));
        if ($phpSteps > 0) {
            $difficulty += $phpSteps * 5;
            $difficultyReasons[] = "{$phpSteps} PHP upgrade step(s) along the way.";
        }

        $byStatus = array_count_values(array_map(static fn (PackageVerdict $v) => $v->status, $audit->packages));
        if ($blocked = $byStatus[PackageVerdict::BLOCKED] ?? 0) {
            $difficulty += $blocked * 15;
            $difficultyReasons[] = "{$blocked} package(s) have no release compatible with the target: they must be replaced.";
        }
        if ($abandoned = $byStatus[PackageVerdict::ABANDONED] ?? 0) {
            $difficulty += $abandoned * 8;
            $difficultyReasons[] = "{$abandoned} abandoned package(s).";
        }
        if ($bumps = $byStatus[PackageVerdict::BUMP] ?? 0) {
            $difficulty += $bumps * 2;
            $difficultyReasons[] = "{$bumps} package(s) need a new major version, each with its own breaking changes.";
        }

        if ($project->realTestCount === 0) {
            $difficulty += 20;
            $difficultyReasons[] = 'No real tests (only Laravel\'s ExampleTest): regressions would go unnoticed without a behavioral baseline.';
        } elseif ($project->realTestCount < 10) {
            $difficulty += 10;
            $difficultyReasons[] = "Only {$project->realTestCount} test file(s).";
        }

        if (!$project->hasLockFile) {
            $difficulty += 10;
            $difficultyReasons[] = 'No composer.lock: the exact installed versions are unknown.';
        }

        return new self(min(100, $urgency), $urgencyReasons, min(100, $difficulty), $difficultyReasons);
    }
}
