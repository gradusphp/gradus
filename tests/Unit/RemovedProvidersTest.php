<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Audit\UpgradeStep;
use Gradus\Baseline\FormLogin;
use Gradus\Upgrade\Composer;
use Gradus\Upgrade\Rule\RemovedProvidersRule;
use Gradus\Upgrade\StepContext;
use PHPUnit\Framework\TestCase;

final class RemovedProvidersTest extends TestCase
{
    public function testOnlyTheProviderOfAPackageThatLeftGoes(): void
    {
        $dir = sys_get_temp_dir() . '/lu-prov-' . bin2hex(random_bytes(4));
        mkdir("{$dir}/config", 0777, true);
        mkdir("{$dir}/app/Providers", 0777, true);
        mkdir("{$dir}/vendor/composer", 0777, true);
        file_put_contents("{$dir}/app/Providers/AppServiceProvider.php", '<?php');
        file_put_contents("{$dir}/vendor/composer/autoload_psr4.php", "<?php return ['App\\\\' => ['{$dir}/app']];");
        file_put_contents("{$dir}/vendor/composer/autoload_classmap.php", "<?php return ['Old\\Style\\StyleServiceProvider' => 'x'];");
        $list = "<?php return ['providers' => [\n    Illuminate\\Bus\\BusServiceProvider::class,\n    App\\Providers\\AppServiceProvider::class,\n    Old\\Style\\StyleServiceProvider::class,\n%s], 'aliases' => ['Menu' => Nwidart\\Menus\\Facades\\Menu::class]];\n";
        file_put_contents("{$dir}/config/app.php", sprintf($list, "    Nwidart\\Menus\\MenusServiceProvider::class, // menus\n"));
        $step = new UpgradeStep(UpgradeStep::LARAVEL, '8', '12', '');
        $rule = new RemovedProvidersRule();

        self::assertFalse($rule->appliesTo(new StepContext($step, [12], '8.2', '8.2', ['a/a' => '1'], ['a/a' => '2'])));
        $context = new StepContext($step, [12], '8.2', '8.2', ['a/a' => '1', 'nwidart/laravel-menus' => '7'], ['a/a' => '2']);
        self::assertTrue($rule->appliesTo($context));
        $outcome = $rule->apply($dir, $context);
        $code = file_get_contents("{$dir}/config/app.php");
        exec('rm -rf ' . escapeshellarg($dir));

        self::assertSame(['config/app.php'], $outcome->changedFiles);
        self::assertSame(sprintf($list, ''), $code);
        self::assertStringContainsString('Nwidart\\Menus\\MenusServiceProvider', $outcome->notes[0]);
    }

    public function testAPluginTheProjectNeverDecidedAboutIsNamed(): void
    {
        self::assertSame('phpstan/extension-installer', Composer::undecidedPlugin("In PluginManager.php line 855:\n\n  phpstan/extension-installer contains a Composer plugin which is blocked by\n  your allow-plugins config. You may add it"));
        self::assertNull(Composer::undecidedPlugin('Your requirements could not be resolved'));
    }

    public function testTheAppsOwnAddressesAreOpenedWhereTheCopyAnswers(): void
    {
        $m = new \ReflectionMethod(FormLogin::class, 'onCopy');

        self::assertSame('http://127.0.0.1:54752/pages/1?a=b', $m->invoke(null, 'https://127.0.0.1/pages/1?a=b', 'http://127.0.0.1:54752'), 'UNIT3D forces https and drops the port');
        self::assertSame('/home', $m->invoke(null, '/home', 'http://127.0.0.1:54752'));
        self::assertNull($m->invoke(null, 'https://accounts.example.com/login', 'http://127.0.0.1:54752'));
    }
}
