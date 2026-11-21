<?php

declare(strict_types=1);

namespace LaravelUpgrader\Tests\Unit;

use LaravelUpgrader\Audit\AuditResult;
use LaravelUpgrader\Audit\PackageVerdict;
use LaravelUpgrader\Audit\UpgradeStep;
use LaravelUpgrader\Estimate\EffortEstimator;
use LaravelUpgrader\Project\Dependency;
use LaravelUpgrader\Project\Project;
use PHPUnit\Framework\TestCase;

final class EffortEstimatorTest extends TestCase
{
    private const CONFIG = [
        'analysis' => [2, 4],
        'baseline' => ['no_tests' => [6, 12], 'few_tests' => [3, 6], 'has_tests' => [1, 2]],
        'php_step' => [2, 4],
        'laravel_major' => ['base' => [4, 8], 'per_100_php_files' => [1, 3]],
        'packages' => ['bump' => [1, 3], 'blocked' => [4, 10], 'abandoned' => [3, 8], 'unknown' => [1, 2]],
        'qa_and_release' => [4, 8],
    ];

    private static function audit(int $phpFiles, int $tests, array $statuses): AuditResult
    {
        $project = new Project('/app', '^8.1', '^10.0', '10.48.0', 10, [], true, true, $phpFiles, $tests, 0);
        $packages = [];
        foreach ($statuses as $i => $status) {
            $packages["v/p{$i}"] = new PackageVerdict(new Dependency("v/p{$i}", '^1.0', '1.0.0', false), $status, null, '');
        }

        return new AuditResult(
            $project, '8.1', false, 11, '8.4',
            [
                new UpgradeStep(UpgradeStep::PHP, '8.1', '8.3', ''),
                new UpgradeStep(UpgradeStep::LARAVEL, '10', '11', ''),
            ],
            $packages, null, [],
        );
    }

    public function testPhasesAndTotals(): void
    {
        $estimate = (new EffortEstimator(self::CONFIG))->estimate(
            self::audit(200, 0, [PackageVerdict::OK, PackageVerdict::BUMP, PackageVerdict::BLOCKED]),
        );

        self::assertSame(
            ['analysis', 'baseline', 'php_step', 'laravel_step', 'packages', 'qa_and_release'],
            array_map(static fn ($p) => $p->key, $estimate->phases),
        );

        $laravel = $estimate->phases[3];
        self::assertSame(6.0, $laravel->minHours);  // 4 + 1 × (200 files / 100)
        self::assertSame(14.0, $laravel->maxHours); // 8 + 3 × 2

        $packages = $estimate->phases[4];
        self::assertSame(2, $packages->params['count'], 'OK packages cost nothing');
        self::assertSame(5.0, $packages->minHours);

        self::assertSame(2 + 6 + 2 + 6 + 5 + 4.0, $estimate->minHours());
    }

    public function testExistingTestsMeanACheaperBaseline(): void
    {
        $estimate = (new EffortEstimator(self::CONFIG))->estimate(self::audit(100, 25, []));

        self::assertSame(1.0, $estimate->phases[1]->minHours);
        self::assertNotContains('packages', array_map(static fn ($p) => $p->key, $estimate->phases));
    }

    public function testShippedConfigIsComplete(): void
    {
        $estimate = EffortEstimator::default()->estimate(
            self::audit(150, 3, [PackageVerdict::BUMP, PackageVerdict::BLOCKED, PackageVerdict::ABANDONED, PackageVerdict::UNKNOWN]),
        );

        self::assertGreaterThan($estimate->minHours(), $estimate->maxHours());
    }
    public function testMergedStepCountsEveryMajorItCrosses(): void
    {
        $project = new Project('/app', '^8.1', '^10.0', '10.48.0', 10, [], true, true, 200, 0, 0);
        $audit = new AuditResult($project, '8.3', false, 12, '8.5', [new UpgradeStep(UpgradeStep::LARAVEL, '10', '12', '', [11])], [], null, []);

        $laravel = (new EffortEstimator(self::CONFIG))->estimate($audit)->phases[2];
        self::assertSame('laravel_step', $laravel->key);
        self::assertSame(12.0, $laravel->minHours); // (4 + 1 × 2) × 2 majors
        self::assertSame(28.0, $laravel->maxHours);
    }
}
