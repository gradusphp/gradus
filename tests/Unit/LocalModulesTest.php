<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Audit\PackageCompatibility;
use Gradus\Project\AppFolders;
use Gradus\Project\LocalModules;
use Gradus\Project\ProjectInspector;
use PHPUnit\Framework\TestCase;

final class LocalModulesTest extends TestCase
{
    private string $app;

    protected function setUp(): void
    {
        $this->app = sys_get_temp_dir() . '/gradus-modules-' . bin2hex(random_bytes(4));
        mkdir("{$this->app}/packages/backend/src", 0777, true);
        mkdir("{$this->app}/packages/acme/old", 0777, true);
        $this->json('composer.json', ['repositories' => ['0' => ['type' => 'path', 'url' => './packages/*'], 'local-packages-acme-old' => ['type' => 'path', 'url' => 'packages/acme/old']],
            'require' => ['php' => '^8.0', 'laravel/framework' => '^9.2', 'shop/backend' => '@dev']]);
        $this->json('packages/acme/old/composer.json', ['name' => 'acme/old', 'version' => '1.2.0', 'require' => ['illuminate/support' => '^9.0']]);
        file_put_contents("{$this->app}/packages/backend/composer.json", <<<'JSON'
            {
              "name": "shop/backend",
              "suggest": {"intervention/image": "for pictures"},
              "require": {
                "illuminate/support": "^9.0",
                "intervention/image": "^2.5",
                "acme/gone": "^1.0"
              },
              "autoload": {"psr-4": {"Shop\\": "src/"}}
            }
            JSON);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->app));
    }

    public function testTheAppsOwnPackagesAreItsCodeAndNotDependenciesToReplace(): void
    {
        self::assertSame(['shop/backend' => 'packages/backend'], LocalModules::all($this->app));
        self::assertSame(['packages/backend'], AppFolders::modules($this->app));

        $project = (new ProjectInspector())->inspect($this->app);
        self::assertArrayNotHasKey('shop/backend', $project->dependencies);
        self::assertSame('^2.5', $project->dependencies['intervention/image']->constraint);
        // A part of the framework: never looked up on its own (its release 1.1 asks for no Laravel, so it looked compatible).
        self::assertArrayNotHasKey('illuminate/support', $project->upgradablePackages());
        self::assertSame(['illuminate/support'], array_keys($project->frameworkParts()));
    }

    public function testConstraintsMoveWhereTheyAreWritten(): void
    {
        $moved = LocalModules::write($this->app, ['laravel/framework' => '^12.0', 'intervention/image' => '^3.0', 'other/package' => '^1.0']);
        LocalModules::remove($this->app, ['acme/gone']);

        self::assertEqualsCanonicalizing(['intervention/image', 'illuminate/support'], $moved);
        $text = (string) file_get_contents("{$this->app}/packages/backend/composer.json");
        self::assertSame(['illuminate/support' => '^12.0', 'intervention/image' => '^3.0'], json_decode($text, true)['require']);
        self::assertStringContainsString('"suggest": {"intervention/image": "for pictures"}', $text);
        self::assertStringContainsString('^9.0', (string) file_get_contents("{$this->app}/packages/acme/old/composer.json"));
    }

    public function testComposersFailureNamesWhatTheModuleRequires(): void
    {
        $output = <<<'TXT'
              Problem 1
                - Root composer.json requires shop/backend @dev -> satisfiable by shop/backend[dev-a, dev-main].
                - arcanedev/support[9.0.0, ..., 9.0.1] require illuminate/support ^9.0 -> satisfiable by x.
                - shop/backend[dev-a, dev-main] require arcanedev/log-viewer ^9.0 -> satisfiable by arcanedev/log-viewer[9.0.0].
            TXT;

        $read = LocalModules::asRequiredByTheApp($this->app, $output);
        self::assertStringContainsString('- Root composer.json requires arcanedev/log-viewer ^9.0 -> ', $read);
        self::assertStringNotContainsString('shop/backend', $read);
        self::assertStringContainsString('- arcanedev/support[9.0.0, ..., 9.0.1] require illuminate/support', $read);
    }

    public function testComposersMergePluginFilesAreTheAppsRequirementsToo(): void
    {
        mkdir("{$this->app}/modules/Shop", 0777, true);
        $this->json('composer.json', ['require' => ['laravel/framework' => '^10.0'], 'extra' => ['merge-plugin' => ['require' => ['modules/*/composer.json']]]]);
        $this->json('modules/Shop/composer.json', ['name' => 'modules/shop', 'require' => ['predis/predis' => '^2.2'], 'require-dev' => ['pestphp/pest' => '^2.24']]);

        self::assertSame('^2.2', LocalModules::requirements($this->app)['predis/predis']);
        LocalModules::write($this->app, ['predis/predis' => '^3.0', 'pestphp/pest' => '^4.0']);
        self::assertSame('^4.0', json_decode((string) file_get_contents("{$this->app}/modules/Shop/composer.json"), true)['require-dev']['pestphp/pest']);
        self::assertSame('^3.0', json_decode((string) file_get_contents("{$this->app}/modules/Shop/composer.json"), true)['require']['predis/predis']);
        self::assertContains('modules/Shop/composer.json', LocalModules::files($this->app));
    }

    public function testAFolderNamedWithAnotherCaseGetsTheDisksName(): void
    {
        mkdir("{$this->app}/modules/Agent", 0777, true);

        self::assertSame('modules/Agent', \Gradus\Project\AppFolders::realCase($this->app, 'Modules/Agent'));
        self::assertSame('packages/backend', \Gradus\Project\AppFolders::realCase($this->app, 'packages/backend'));
        if (is_dir("{$this->app}/Modules")) { // a disk that ignores case, as a Mac's
            self::assertSame(['app', 'modules', 'packages/backend'], \Gradus\Project\AppFolders::with($this->app, ['app', 'modules', 'Modules']), 'one modules folder, plus the app\'s own package');
        }
    }

    public function testABranchIsNoCaretConstraint(): void
    {
        self::assertSame('dev-develop', PackageCompatibility::caret('dev-develop'));
        self::assertSame('^4.0', PackageCompatibility::caret('v4.2.1'));
    }

    /** @param array<string, mixed> $data */
    public function testAForkChangedInPackagesIsCopiedIntoVendorAgain(): void
    {
        foreach (['packages', 'vendor'] as $folder) {
            @mkdir("{$this->app}/{$folder}/acme/old/src", 0777, true);
            file_put_contents("{$this->app}/{$folder}/acme/old/src/Old.php", '<?php class Old {}');
        }
        $this->json('vendor/acme/old/composer.json', ['name' => 'acme/old']);
        mkdir("{$this->app}/packages/acme/old/tests");
        file_put_contents("{$this->app}/packages/acme/old/tests/OldTest.php", '<?php // left out of the release');

        self::assertSame([], LocalModules::changedForks($this->app));
        file_put_contents("{$this->app}/packages/acme/old/src/Fixed.php", '<?php class Fixed {}');
        self::assertSame(['acme/old'], LocalModules::changedForks($this->app));
        copy("{$this->app}/packages/acme/old/src/Fixed.php", "{$this->app}/vendor/acme/old/src/Fixed.php");
        file_put_contents("{$this->app}/packages/acme/old/src/Old.php", '<?php class Old extends Base {}');
        self::assertSame(['acme/old'], LocalModules::changedForks($this->app));

        copy("{$this->app}/packages/acme/old/src/Old.php", "{$this->app}/vendor/acme/old/src/Old.php");
        self::assertSame([], LocalModules::changedForks($this->app));
        unlink("{$this->app}/packages/acme/old/src/Fixed.php");
        self::assertSame(['acme/old'], LocalModules::changedForks($this->app), 'taken back: it must leave vendor/ too');
        unlink("{$this->app}/vendor/acme/old/src/Fixed.php");
        mkdir("{$this->app}/packages/acme/old/src/Vendor");
        file_put_contents("{$this->app}/packages/acme/old/src/Vendor/list.json", '{}');
        self::assertSame(['acme/old'], LocalModules::changedForks($this->app), 'a folder of the code that is only named so');
    }

    private function json(string $file, array $data): void
    {
        file_put_contents("{$this->app}/{$file}", json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
}
