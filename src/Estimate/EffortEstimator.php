<?php

declare(strict_types=1);

namespace LaravelUpgrader\Estimate;

use LaravelUpgrader\Audit\AuditResult;
use LaravelUpgrader\Audit\PackageVerdict;
use LaravelUpgrader\Audit\UpgradeStep;

/**
 * Turns an audit into an indicative effort range per phase, from tunable
 * coefficients (data/estimate.json). It is a starting point for a quote,
 * not a commitment: the person quoting reviews and adjusts it.
 */
final class EffortEstimator
{
    /** @param array<string, mixed> $config */
    public function __construct(private readonly array $config)
    {
    }

    public static function default(): self
    {
        return self::fromFile(dirname(__DIR__, 2) . '/data/estimate.json');
    }

    public static function fromFile(string $path): self
    {
        if (!is_file($path)) {
            throw new \InvalidArgumentException("Estimate config not found: {$path}");
        }

        return new self(json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR));
    }

    public function estimate(AuditResult $audit): Estimate
    {
        $c = $this->config;
        $project = $audit->project;
        $phases = [];

        $phases[] = new EstimatePhase('analysis', [], ...$c['analysis']);

        $baselineKey = match (true) {
            $project->realTestCount === 0 => 'no_tests',
            $project->realTestCount < 10 => 'few_tests',
            default => 'has_tests',
        };
        $phases[] = new EstimatePhase('baseline', ['tests' => $project->realTestCount], ...$c['baseline'][$baselineKey]);

        $sizeFactor = $project->phpFileCount / 100;
        foreach ($audit->steps as $step) {
            if ($step->kind === UpgradeStep::PHP) {
                $phases[] = new EstimatePhase('php_step', ['from' => $step->from, 'to' => $step->to], ...$c['php_step']);
            } else {
                [$baseMin, $baseMax] = $c['laravel_major']['base'];
                [$sizeMin, $sizeMax] = $c['laravel_major']['per_100_php_files'];
                // A step that crosses several majors at once still carries the code changes of each of them.
                $majors = 1 + count($step->via);
                $phases[] = new EstimatePhase(
                    'laravel_step',
                    ['from' => $step->from, 'to' => $step->to],
                    ($baseMin + $sizeMin * $sizeFactor) * $majors,
                    ($baseMax + $sizeMax * $sizeFactor) * $majors,
                );
            }
        }

        $packageMin = $packageMax = 0.0;
        $packageCount = 0;
        foreach ($audit->packages as $verdict) {
            if ($verdict->status === PackageVerdict::OK) {
                continue;
            }
            [$min, $max] = $c['packages'][$verdict->status];
            $packageMin += $min;
            $packageMax += $max;
            $packageCount++;
        }
        if ($packageCount > 0) {
            $phases[] = new EstimatePhase('packages', ['count' => $packageCount], $packageMin, $packageMax);
        }

        $phases[] = new EstimatePhase('qa_and_release', [], ...$c['qa_and_release']);

        return new Estimate($phases);
    }
}
