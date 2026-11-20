<?php

declare(strict_types=1);

namespace LaravelUpgrader\Tests\Unit;

use LaravelUpgrader\Data\CatalogSynchronizer;
use LaravelUpgrader\Project\ProjectInspector;
use PHPUnit\Framework\TestCase;

final class ProjectInspectorTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../fixtures/laravel10-minimal';

    public function testReadsALaravel10Project(): void
    {
        $project = (new ProjectInspector())->inspect(self::FIXTURE);

        self::assertSame(10, $project->laravelMajor);
        self::assertSame('10.48.25', $project->laravelInstalled);
        self::assertSame('^8.1', $project->phpConstraint);
        self::assertTrue($project->hasLockFile);
        self::assertTrue($project->usesLegacySkeleton);
        self::assertSame(1, $project->realTestCount, 'ExampleTest must not count as a real test');
        self::assertSame(1, $project->autoloadedFileCount);

        self::assertArrayHasKey('laravel/sanctum', $project->upgradablePackages());
        self::assertArrayNotHasKey('laravel/framework', $project->upgradablePackages());
        self::assertArrayNotHasKey('php', $project->upgradablePackages());
        self::assertTrue($project->dependencies['phpunit/phpunit']->dev);
        self::assertSame('3.3.3', $project->dependencies['laravel/sanctum']->installed);
    }

    public function testRejectsNonLaravelProjects(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new ProjectInspector())->inspect(__DIR__ . '/../..'); // the tool itself is not a Laravel app
    }

    public function testMajorOf(): void
    {
        self::assertSame(10, ProjectInspector::majorOf('^10.0'));
        self::assertSame(10, ProjectInspector::majorOf('10.48.25'));
        self::assertSame(9, ProjectInspector::majorOf('^9.2|^10.0'));
    }

    public function testExpandPhpRange(): void
    {
        self::assertSame(['8.2', '8.3', '8.4', '8.5'], CatalogSynchronizer::expandPhpRange('8.2 - 8.5'));
        self::assertSame(['7.3', '7.4', '8.0', '8.1'], CatalogSynchronizer::expandPhpRange('7.3 - 8.1'));
    }
}
