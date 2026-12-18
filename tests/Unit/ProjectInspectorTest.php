<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Data\CatalogSynchronizer;
use Gradus\Project\ProjectInspector;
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
    public function testIndirectPackagesKeepTheirPhpConstraintAndWhoRequiresThem(): void
    {
        $dir = sys_get_temp_dir() . '/lu-indirect-' . bin2hex(random_bytes(4));
        mkdir("{$dir}/app", 0777, true);
        file_put_contents("{$dir}/composer.json", json_encode(['require' => ['php' => '^8.3', 'laravel/framework' => '^13.0', 'maatwebsite/excel' => '^3.1']]));
        file_put_contents("{$dir}/composer.lock", json_encode(['packages' => [
            ['name' => 'laravel/framework', 'version' => 'v13.43.0', 'require' => ['php' => '^8.3']],
            ['name' => 'maatwebsite/excel', 'version' => '3.1.70', 'require' => ['php' => '^7.0||^8.0', 'phpoffice/phpspreadsheet' => '^1.30.5']],
            ['name' => 'phpoffice/phpspreadsheet', 'version' => '1.30.8', 'require' => ['php' => '>=7.4.0 <8.5.0']],
            ['name' => 'psr/log', 'version' => '3.0.2'],
        ]]));

        $indirect = (new ProjectInspector())->inspect($dir)->indirectPhpConstraints;

        self::assertSame(['phpoffice/phpspreadsheet'], array_keys($indirect), 'direct requirements and packages without a PHP constraint are left out');
        self::assertSame(['version' => '1.30.8', 'php' => '>=7.4.0 <8.5.0', 'requiredBy' => ['maatwebsite/excel']], $indirect['phpoffice/phpspreadsheet']);
    }

    public function testPackagesFromTheAppsOwnRepositoriesAreNotJudgedOnPackagist(): void
    {
        $dir = sys_get_temp_dir() . '/lu-local-' . bin2hex(random_bytes(4));
        mkdir("{$dir}/packages/vendor/forked", 0777, true);
        file_put_contents("{$dir}/packages/vendor/forked/composer.json", json_encode(['name' => 'vendor/forked']));
        file_put_contents("{$dir}/composer.json", json_encode([
            'require' => ['laravel/framework' => '^10.0', 'vendor/forked' => '^1.0', 'vendor/inline' => '1.0', 'vendor/public' => '^2.0'],
            'repositories' => [
                ['type' => 'path', 'url' => 'packages/*/*'],
                ['type' => 'package', 'package' => ['name' => 'vendor/inline', 'version' => '1.0']],
                ['type' => 'vcs', 'url' => 'https://example.invalid/fork.git'],
                ['type' => 'vcs', 'url' => 'https://github.com/me/their-package'],
            ],
        ]));
        file_put_contents("{$dir}/composer.lock", json_encode(['packages' => [
            ['name' => 'their/package', 'version' => 'dev-main', 'source' => ['type' => 'git', 'url' => 'git@github.com:Me/their-package.git']],
            ['name' => 'vendor/public', 'version' => '2.0.0', 'source' => ['type' => 'git', 'url' => 'https://github.com/vendor/public.git']],
        ]]));

        $project = (new ProjectInspector())->inspect($dir);
        exec('rm -rf ' . escapeshellarg($dir));

        self::assertSame(['vendor/forked', 'vendor/inline', 'their/package'], $project->localPackages);
        self::assertSame(['vendor/public'], array_keys($project->upgradablePackages()));
    }
}
