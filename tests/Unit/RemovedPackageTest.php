<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Project\PackageUsages;
use PHPUnit\Framework\TestCase;

final class RemovedPackageTest extends TestCase
{
    public function testCodeThatStillUsesARemovedPackageIsFound(): void
    {
        $dir = sys_get_temp_dir() . '/gradus-removed-' . bin2hex(random_bytes(4));
        mkdir("{$dir}/app", 0777, true);
        mkdir("{$dir}/config", 0777, true);
        file_put_contents("{$dir}/composer.json", '{"require": {"acidjazz/humble": "^3.0"}}');
        file_put_contents("{$dir}/composer.lock", json_encode(['packages' => [['name' => 'acidjazz/humble', 'version' => 'v3.2.0', 'autoload' => ['psr-4' => ['Fumeapp\\Humble\\' => 'src/']], 'extra' => ['laravel' => ['aliases' => ['Humble' => 'X']]]]]]));
        PackageUsages::rememberRemoved($dir, 'acidjazz/humble');
        file_put_contents("{$dir}/composer.lock", '{"packages": []}');
        file_put_contents("{$dir}/config/humble.php", "<?php\nreturn ['m' => \\Fumeapp\\Humble\\Session::class];\n");
        file_put_contents("{$dir}/app/Left.php", "<?php\nuse Fumeapp\\Humble\\Traits\\Humble;\nclass Left {}\n");
        self::assertSame([], PackageUsages::stillUsingRemoved($dir), 'a config file and an unused import call nothing');

        file_put_contents("{$dir}/app/User.php", "<?php\nuse Fumeapp\\Humble\\Traits\\Humble;\nclass User { use Humble; }\n");
        self::assertSame(['acidjazz/humble' => ['app/User.php']], PackageUsages::stillUsingRemoved($dir));
        file_put_contents("{$dir}/app/User.php", "<?php\n\\Humble::message(); // Humble::x()\nMyHumble::a();\n");
        self::assertSame(['acidjazz/humble' => ['app/User.php']], PackageUsages::stillUsingRemoved($dir), 'by its facade alias');
        file_put_contents("{$dir}/config/app.php", "<?php\nreturn ['aliases' => ['Humble' => Other\\Facade::class]];\n");
        self::assertSame([], PackageUsages::stillUsingRemoved($dir), 'the name is of what replaced it now');
        exec('rm -rf ' . escapeshellarg($dir));
    }

    public function testAShortNameGivenInTheAppsConfigCountsToo(): void
    {
        $dir = sys_get_temp_dir() . '/gradus-removed-' . bin2hex(random_bytes(4));
        mkdir("{$dir}/app", 0777, true);
        mkdir("{$dir}/config", 0777, true);
        file_put_contents("{$dir}/composer.json", '{}');
        file_put_contents("{$dir}/composer.lock", json_encode(['packages' => [['name' => 'nexmo/laravel', 'version' => '2.0.0', 'autoload' => ['psr-4' => ['Nexmo\\Laravel\\' => 'src/']]]]]));
        file_put_contents("{$dir}/config/app.php", "<?php\nreturn ['aliases' => ['App' => Illuminate\\Support\\Facades\\App::class, 'Sms' => Nexmo\\Laravel\\Facade\\Nexmo::class]];\n");
        PackageUsages::rememberRemoved($dir, 'nexmo/laravel');
        file_put_contents("{$dir}/composer.lock", '{"packages": []}');
        file_put_contents("{$dir}/config/app.php", "<?php\nreturn ['aliases' => []];\n");
        file_put_contents("{$dir}/app/A.php", "<?php\nclass A { function x() { \\App::y(); } }\n");
        file_put_contents("{$dir}/app/B.php", "<?php\nclass B { function x() { Sms::message(); } }\n");
        self::assertSame(['nexmo/laravel' => ['app/B.php']], PackageUsages::stillUsingRemoved($dir));
        exec('rm -rf ' . escapeshellarg($dir));
    }

    public function testADeferredProviderDoesNothingByItself(): void
    {
        $path = sys_get_temp_dir() . '/gradus-deferred-' . bin2hex(random_bytes(4));
        $provider = static fn (string $name, string $body) => mkdir("{$path}/vendor/acme/{$name}/src", 0777, true)
            && file_put_contents("{$path}/vendor/acme/{$name}/composer.json", '{"extra": {"laravel": {"providers": ["Acme\\\\P"]}}}')
            && file_put_contents("{$path}/vendor/acme/{$name}/src/P.php", "<?php class P extends S { {$body} }");
        $provider('routes', 'function boot() {}');
        $provider('agent', 'protected $defer = true;');
        $provider('tinker', 'protected $defer = true; function boot() { $this->commands([]); }');

        self::assertTrue(\Gradus\Project\PackageUsages::loadsItself($path, 'acme/routes'));
        self::assertFalse(\Gradus\Project\PackageUsages::loadsItself($path, 'acme/agent'));
        self::assertTrue(\Gradus\Project\PackageUsages::loadsItself($path, 'acme/tinker'));
        exec('rm -rf ' . escapeshellarg($path));
    }
}
