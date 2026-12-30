<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Audit\UpgradePlanner;
use Gradus\Audit\UpgradeStep;
use Gradus\Data\VersionCatalog;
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

    public function testAPhpJustReleasedIsAChoiceUntilPackagesHadTimeForIt(): void
    {
        $laravel = [12 => ['8.2', '8.3', '8.4', '8.5'], 13 => ['8.3', '8.4', '8.5', '8.6']];
        $catalog = new VersionCatalog(
            array_map(static fn (array $php) => ['released' => '2025-01-01', 'bugfix_until' => '2030-01-01', 'security_until' => '2030-01-01', 'php' => $php, 'latest' => '1.0.0'], $laravel),
            array_map(static fn (string $released) => ['released' => $released, 'active_until' => '2030-01-01', 'security_until' => '2030-12-31', 'latest' => '1.0'], ['8.4' => '2024-11-21', '8.5' => '2025-11-20', '8.6' => '2026-11-19']),
            '2026-12-30T00:00:00Z',
        );
        $planner = new UpgradePlanner($catalog);
        $plan = static fn (string $php, ?string $target, string $today) => self::labels($planner->plan(12, $php, 13, targetPhp: $target, today: new \DateTimeImmutable($today)));

        self::assertSame(['Laravel 12 → 13', 'PHP 8.4 → 8.5'], $plan('8.4', null, '2026-12-30'));
        self::assertSame(['Laravel 12 → 13', 'PHP 8.4 → 8.6'], $plan('8.4', '8.6', '2026-12-30'));
        self::assertSame(['Laravel 12 → 13', 'PHP 8.4 → 8.6'], $plan('8.4', null, '2027-05-19'));
        self::assertSame(['Laravel 12 → 13'], $plan('8.6', null, '2026-12-30'), 'never back to an older PHP');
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

    public function testAnAppOlderThanTheCatalogIsToldWhatToDo(): void // this catalog starts at Laravel 9
    {
        $this->expectExceptionMessageMatches('/from Laravel 9 on, and this one is on Laravel 7\. Bring it to Laravel 9 first.*9\.x\/upgrade/');
        $this->planner->plan(7, '7.4', 13);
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
    public function testIntermediateMajorWithoutSecureReleaseIsMergedIntoTheNext(): void
    {
        $steps = $this->planner->plan(10, '8.3', 13, insecureMajors: [10, 11]);

        self::assertSame(['Laravel 10 → 12 (via 11)', 'Laravel 12 → 13', 'PHP 8.3 → 8.5'], self::labels($steps));
        self::assertSame([11], $steps[0]->via);
        self::assertStringContainsString('one commit each', $steps[0]->reason);
    }

    public function testInsecureIntermediateCanBeKeptOnRequest(): void
    {
        $steps = $this->planner->plan(10, '8.3', 13, insecureMajors: [11], allowInsecureIntermediate: true);

        self::assertSame(['Laravel 10 → 11', 'Laravel 11 → 12', 'Laravel 12 → 13', 'PHP 8.3 → 8.5'], self::labels($steps));
        self::assertTrue($steps[0]->insecureTarget);
        self::assertStringContainsString('--no-security-blocking', $steps[0]->reason);
    }

    public function testTheTargetIsNeverSkipped(): void
    {
        self::assertSame(['Laravel 10 → 11', 'PHP 8.3 → 8.4'], self::labels($this->planner->plan(10, '8.3', 11, insecureMajors: [11])));
    }

    public function testInsecureMajorsAreMergedEvenWithoutAPhpForBothEnds(): void
    {
        // Laravel 9 runs PHP ≤ 8.2, 13 needs 8.3: no PHP runs both, yet 10-12 cannot be installed securely. The PHP
        // step goes with the Laravel step (the runner merges them) and says so.
        $steps = $this->planner->plan(9, '8.1', 13, insecureMajors: [10, 11, 12]);

        self::assertSame(['PHP 8.1 → 8.3', 'Laravel 9 → 13 (via 10, 11, 12)', 'PHP 8.3 → 8.5'], self::labels($steps));
        self::assertStringContainsString('deployed together', $steps[0]->reason);
    }
    public function testChosenFinalPhpCapsEveryPhpStep(): void
    {
        $steps = $this->planner->plan(10, '8.1', 13, insecureMajors: [11], targetPhp: '8.4');

        // 10 → 12 needs PHP 8.2+: the overlap with 10 is 8.2–8.3, both ≤ 8.4, so 8.3. Then 8.4, never 8.5.
        self::assertSame(['PHP 8.1 → 8.3', 'Laravel 10 → 12 (via 11)', 'Laravel 12 → 13', 'PHP 8.3 → 8.4'], self::labels($steps));
        self::assertStringContainsString('--target-php', end($steps)->reason);
    }

    public function testTargetPhpMustBeSupportedAndNotEndOfLife(): void
    {
        $this->planner->validateTargetPhp(13, '8.4', new \DateTimeImmutable('2026-11-21'));

        try {
            $this->planner->validateTargetPhp(13, '8.2', new \DateTimeImmutable('2026-11-21'));
            self::fail('8.2 does not run Laravel 13');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('does not support PHP 8.2', $e->getMessage());
        }

        $this->expectExceptionMessage('stopped receiving security fixes');
        $this->planner->validateTargetPhp(13, '8.4', new \DateTimeImmutable('2031-01-01'));
    }
}
