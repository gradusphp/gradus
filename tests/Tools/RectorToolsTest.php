<?php

declare(strict_types=1);

namespace Gradus\Tests\Tools;

use Gradus\Upgrade\RectorRunner;
use Gradus\Upgrade\Shell;
use PHPUnit\Framework\TestCase;

/**
 * The Rector of data/rector/composer.lock, really installed and run (network, about a minute): every rule of
 * data/rector.json must exist in it and run on Gradus's lowest PHP. CI runs it on every change, and on the
 * pull requests Dependabot opens when Rector or rector-laravel publish a release. Not in the default suite:
 * vendor/bin/phpunit --testsuite Tools
 */
final class RectorToolsTest extends TestCase
{
    private string $dir;
    private string|false $cache;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/gradus-tools-' . bin2hex(random_bytes(4));
        mkdir("{$this->dir}/app/app", 0777, true);
        // An installed app, as Rector expects (it reads the app's installed packages).
        mkdir("{$this->dir}/app/vendor/composer", 0777, true);
        file_put_contents("{$this->dir}/app/vendor/composer/installed.json", '{"packages": []}');
        mkdir("{$this->dir}/cache");
        $this->cache = getenv('XDG_CACHE_HOME');
        putenv("XDG_CACHE_HOME={$this->dir}/cache");
    }

    protected function tearDown(): void
    {
        $this->cache === false ? putenv('XDG_CACHE_HOME') : putenv("XDG_CACHE_HOME={$this->cache}");
        (new Shell())->run(['rm', '-rf', $this->dir], sys_get_temp_dir());
    }

    public function testEveryRuleOfTheDataRunsOnTheLockedRector(): void
    {
        file_put_contents("{$this->dir}/app/app/Legacy.php", "<?php\nnamespace App;\nfunction greet(string \$name = null) { return \"Hello \${name}\"; }\n");
        $data = json_decode((string) file_get_contents(__DIR__ . '/../../data/rector.json'), true);
        $rector = new RectorRunner();

        // Every rule at once, applied or only proposed: an unknown class or option makes Rector refuse the config.
        $all = [...$data['rules'], ...$data['laravel'], ...array_filter($data['packages'] ?? [], static fn ($r) => !isset($r['rename_namespace']))];
        $result = $rector->run("{$this->dir}/app", $all, true, '8.5');
        self::assertSame(0, $result['errors'] ?? 0);

        // And they do what they say.
        self::assertSame(['app/Legacy.php'], $result['files']);
        self::assertArrayHasKey('ExplicitNullableParamTypeRector', $result['rules']);
        self::assertArrayHasKey('VariableInStringInterpolationFixerRector', $result['rules']);
        self::assertStringContainsString('?string $name = null', $result['diffs']['app/Legacy.php']);
        self::assertStringContainsString('{$name}', $result['diffs']['app/Legacy.php']);
    }

    public function testFilamentsOwnRulesRunForEachMajor(): void
    {
        file_put_contents("{$this->dir}/app/app/PostResource.php", "<?php\nnamespace App;\nuse Filament\\Forms\\Form;\nuse Filament\\Resources\\Resource;\nclass PostResource extends Resource {\n    public static function form(Form \$form): Form { return \$form; }\n}\n");
        $filament = new \Gradus\Upgrade\FilamentUpgrade();

        self::assertSame(['app/PostResource.php'], $filament->run("{$this->dir}/app", 4));
        self::assertStringContainsString('Filament\Schemas\Schema', (string) file_get_contents("{$this->dir}/app/app/PostResource.php"));
        self::assertSame([], $filament->run("{$this->dir}/app", 5), 'nothing left to change, and the rules load');

        mkdir("{$this->dir}/app/resources/views", 0777, true);
        file_put_contents("{$this->dir}/app/resources/views/page.blade.php", "<x-filament::page><x-heroicon-o-x /></x-filament::page>");
        file_put_contents("{$this->dir}/app/app/PostResource.php", "<?php\nnamespace App;\nclass PostResource extends \\Filament\\Resources\\Resource { protected static ?string \$navigationIcon = 'heroicon-o-collection'; protected static ?string \$other = 'heroicon-o-collection-extra'; }\n");
        $filament->run("{$this->dir}/app", 3);
        self::assertStringContainsString("'heroicon-o-rectangle-stack'", (string) file_get_contents("{$this->dir}/app/app/PostResource.php"));
        self::assertStringContainsString("'heroicon-o-collection-extra'", (string) file_get_contents("{$this->dir}/app/app/PostResource.php"));
        self::assertSame('<x-filament-panels::page><x-heroicon-o-x-mark /></x-filament-panels::page>', file_get_contents("{$this->dir}/app/resources/views/page.blade.php"));
    }

    public function testTheLockInstallsOnGradussLowestPhp(): void
    {
        $lock = json_decode((string) file_get_contents(__DIR__ . '/../../data/rector/composer.lock'), true);
        $json = json_decode((string) file_get_contents(__DIR__ . '/../../data/rector/composer.json'), true);
        self::assertSame('8.3.0', $json['config']['platform']['php'], 'the lock is resolved for PHP 8.3, the lowest Gradus runs on');
        $names = array_column($lock['packages'], 'name');
        self::assertContains('rector/rector', $names);
        self::assertContains('driftingly/rector-laravel', $names);
    }
}
