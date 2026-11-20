<?php

declare(strict_types=1);

namespace LaravelUpgrader\Tests\Unit;

use LaravelUpgrader\Audit\UpgradePlanner;
use LaravelUpgrader\Audit\UpgradeStep;
use LaravelUpgrader\Data\VersionCatalog;
use PHPUnit\Framework\TestCase;

final class UpgradePlannerTest extends TestCase
{
    private UpgradePlanner $planner;

    protected function setUp(): void
    {
        $this->planner = new UpgradePlanner(self::catalog());
    }

    /** Laravel → PHP ranges as published for Laravel 9–13. */
    public static function catalog(): VersionCatalog
    {
        $laravel = [];
        foreach ([9 => ['8.0', '8.1', '8.2'], 10 => ['8.1', '8.2', '8.3'], 11 => ['8.2', '8.3', '8.4'], 12 => ['8.2', '8.3', '8.4', '8.5'], 13 => ['8.3', '8.4', '8.5']] as $major => $php) {
            $laravel[(string) $major] = ['released' => '2020-01-01', 'bugfix_until' => '2020-01-01', 'security_until' => '2020-01-01', 'php' => $php, 'latest' => "{$major}.0.0"];
        }
        $php = [];
        foreach (['8.0', '8.1', '8.2', '8.3', '8.4', '8.5', '8.6'] as $version) {
            $php[$version] = ['released' => '2020-01-01', 'active_until' => '2030-01-01', 'security_until' => '2030-01-01', 'latest' => "{$version}.0"];
        }

        return new VersionCatalog($laravel, $php, '2026-11-20T00:00:00Z');
    }

    /** @param list<UpgradeStep> $steps */
    private static function labels(array $steps): array
    {
        return array_map(static fn (UpgradeStep $s) => $s->label(), $steps);
    }

    public function testRaisesPhpOnlyWhenTheNextMajorRequiresIt(): void
    {
        $steps = $this->planner->plan(10, '8.1', 13);

        self::assertSame([
            'PHP 8.1 → 8.3',        // highest version running both Laravel 10 and 11
            'Laravel 10 → 11',
            'Laravel 11 → 12',
            'Laravel 12 → 13',
            'PHP 8.3 → 8.5',        // best PHP for the target
        ], self::labels($steps));
    }

    public function testNoPhpStepWhenAlreadyCompatibleAllTheWay(): void
    {
        self::assertSame(['Laravel 12 → 13'], self::labels($this->planner->plan(12, '8.5', 13)));
    }

    public function testFromLaravel9(): void
    {
        self::assertSame([
            'PHP 8.0 → 8.2',
            'Laravel 9 → 10',
            'Laravel 10 → 11',
            'Laravel 11 → 12',
            'PHP 8.2 → 8.5',        // Laravel 13 needs 8.3+; 8.5 runs both 12 and 13
            'Laravel 12 → 13',
        ], self::labels($this->planner->plan(9, '8.0', 13)));
    }

    public function testNeverDowngradesPhp(): void
    {
        // Running PHP newer than officially supported: leave it, do not plan a downgrade.
        $steps = $this->planner->plan(10, '8.4', 11);

        self::assertSame(['Laravel 10 → 11'], self::labels($steps));
    }

    public function testAlreadyOnTarget(): void
    {
        self::assertSame([], $this->planner->plan(13, '8.5', 13));
    }

    public function testTargetOlderThanCurrentIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->planner->plan(12, '8.3', 11);
    }

    public function testAssumedPhpIsTheLowestTheConstraintAllows(): void
    {
        self::assertSame('8.1', $this->planner->assumedPhp('^8.1'));
        self::assertSame('8.0', $this->planner->assumedPhp('^8.0.2'));
        self::assertSame('8.2', $this->planner->assumedPhp('>=8.2'));
    }
}
