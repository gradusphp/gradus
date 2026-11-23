<?php

declare(strict_types=1);

namespace LaravelUpgrader\Tests\Unit;

use LaravelUpgrader\Upgrade\DeprecationScan;
use LaravelUpgrader\Upgrade\RectorRunner;
use PHPUnit\Framework\TestCase;

final class RectorTest extends TestCase
{
    public function testOnlyCompatibilityRulesUpToTheStepsPhp(): void
    {
        $rector = new RectorRunner();
        $auto = array_column($rector->rulesFor('8.4', true), 'rule');

        self::assertContains('Rector\Php84\Rector\Param\ExplicitNullableParamTypeRector', $auto);
        self::assertContains('Rector\Php82\Rector\Encapsed\VariableInStringInterpolationFixerRector', $auto, 'a deprecation from an earlier PHP goes too');
        self::assertNotContains('Rector\Php85\Rector\ShellExec\ShellExecFunctionCallOverBackticksRector', $auto, 'not before the PHP that deprecates it');
        $proposed = array_column($rector->rulesFor('8.5', false), 'rule');
        self::assertContains('Rector\Php83\Rector\FuncCall\CombineHostPortLdapUriRector', $proposed, 'rules that can change behavior are only proposed');
        self::assertNotContains('Rector\Php83\Rector\FuncCall\CombineHostPortLdapUriRector', array_column($rector->rulesFor('8.5', true), 'rule'));
        $setAccessible = 'Rector\Php81\Rector\MethodCall\RemoveReflectionSetAccessibleCallsRector';
        self::assertNotContains($setAccessible, array_column($rector->rulesFor('8.5', true, '8.0'), 'rule'), 'servers still on PHP 8.0 need setAccessible()');
        self::assertContains($setAccessible, array_column($rector->rulesFor('8.5', true, '8.2'), 'rule'));
    }

    public function testEveryRuleNamesARectorClass(): void
    {
        $data = json_decode((string) file_get_contents(__DIR__ . '/../../data/rector.json'), true);
        foreach ($data['rules'] as $rule) {
            self::assertMatchesRegularExpression('/^Rector\\\\Php\d{2}\\\\Rector\\\\\w+\\\\\w+Rector$/', $rule['rule']);
            self::assertMatchesRegularExpression('/^8\.\d$/', $rule['php']);
        }
    }

    public function testDeprecatedCodeIsFoundWithoutRunningTheApp(): void
    {
        $dir = sys_get_temp_dir() . '/lu-dep-' . bin2hex(random_bytes(4));
        mkdir("{$dir}/app", 0777, true);
        file_put_contents("{$dir}/app/A.php", "<?php\nfunction a(string \$x = null) { return \$x; }\n");
        file_put_contents("{$dir}/app/B.php", "<?php\nfunction b(?string \$x = null) { return \$x; }\n");

        $found = (new DeprecationScan())->scan($dir, PHP_BINARY);
        exec('rm -rf ' . escapeshellarg($dir));

        if (PHP_VERSION_ID < 80400) {
            self::assertSame([], $found);

            return;
        }
        self::assertCount(1, $found);
        self::assertStringStartsWith('app/A.php:2 ', $found[0]);
        self::assertStringContainsString('nullable', $found[0]);
    }

    public function testLaravelRulesAreTheRemovalsOfTheCrossedMajorsOnly(): void
    {
        $rector = new RectorRunner();
        $auto = $rector->laravelRulesFor(8, 12, true);
        $majors = array_unique(array_column($auto, 'laravel'));
        sort($majors);
        self::assertSame([9, 10, 11], $majors, '13 is not crossed; 12 has only proposals');
        self::assertContains('RectorLaravel\Rector\Class_\UnifyModelDatesWithCastsRector', array_column($auto, 'rule'));
        $renames = array_merge(...array_map(static fn ($r) => isset($r['rename_method']) ? [$r['rename_method'][1] . '→' . $r['rename_method'][2]] : [], $auto));
        self::assertNotContains('dispatchNow→dispatchSync', $renames, 'dispatch_now has the tool\'s own rule: dispatchSync() serializes queued jobs');
        self::assertCount(2, $rector->laravelRulesFor(8, 12, false), 'Request::get() → input() is only proposed');
        self::assertSame([], $rector->laravelRulesFor(13, 13, true));
    }

    public function testVendorFilesThatWarnWhenLoadedAreFound(): void
    {
        $dir = sys_get_temp_dir() . '/lu-vdep-' . bin2hex(random_bytes(4));
        mkdir("{$dir}/vendor/acme/safe/lib", 0777, true);
        mkdir("{$dir}/vendor/composer", 0777, true);
        file_put_contents("{$dir}/vendor/acme/safe/lib/functions.php", "<?php\nfunction safe_x(string \$a = null) {}\n");
        file_put_contents("{$dir}/vendor/composer/autoload_files.php", "<?php\nreturn ['x' => " . var_export("{$dir}/vendor/acme/safe/lib/functions.php", true) . "];\n");

        $found = (new DeprecationScan())->vendorAtLoad($dir, PHP_BINARY);
        exec('rm -rf ' . escapeshellarg($dir));

        if (PHP_VERSION_ID < 80400) {
            self::assertSame([], $found);

            return;
        }
        self::assertSame(['acme/safe'], array_keys($found));
    }
}
