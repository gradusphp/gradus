<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Upgrade\UpgradeRunner;
use PHPUnit\Framework\TestCase;

final class NewerMajorTest extends TestCase
{
    public function testAForkAcceptsThePartsReleasedWithThePackageThatMoves(): void
    {
        $with = new \ReflectionMethod(UpgradeRunner::class, 'releasedTogether');
        $installed = ['filament/filament' => '4.17.7', 'filament/notifications' => '4.17.7', 'filament/upgrade' => '4.1.0', 'acme/log' => '4.17.7'];

        self::assertSame(['filament/notifications' => '^5.0'], $with->invoke(null, ['filament/filament' => '^5.0'], array_keys($installed), $installed));
        self::assertSame([], $with->invoke(null, [], array_keys($installed), $installed));
    }

    public function testAMajorKeptForThePluginsIsLeftOnlyWhenThatOneIsVulnerable(): void
    {
        $left = static fn (string $problem) => (new \ReflectionMethod(UpgradeRunner::class, 'settledButVulnerable'))->invoke(null, "Problem 1 {$problem}", ['a/host' => '^6.0']);
        $refused = 'but these were not loaded, because they are affected by security advisories ("PKSA-1").';

        self::assertSame(['a/host'], $left("- Root composer.json requires a/host ^6.0, found a/host[6.0.0, ..., 6.1.0] {$refused}"));
        self::assertSame(['a/host'], $left("- Root composer.json requires a/host ^6.0 -> satisfiable by a/host[6.1.0]. - a/host 6.1.0 requires x/lib ^2.0 -> found x/lib[2.0.0, 2.1.0] {$refused}"), 'what it needs there');
        self::assertSame([], $left("- Root composer.json requires a/host ^6.0 -> satisfiable by a/host[6.1.0]. - c/old 1.0.0 requires a/host ^5.0 -> found a/host[5.0.0, 5.5.0] {$refused}"), 'another major, asked for by another package');
        self::assertSame([], $left('- Root composer.json requires a/host ^6.0 -> satisfiable by a/host[6.1.0]. - a/host 6.1.0 requires x/lib ^2.0 -> satisfiable by x/lib[2.1.0].'));
    }

    public function testWhoHoldsAnOldLogIsReadFromTheInstalledPackageWhenComposerDoesNotSay(): void
    {
        $dir = sys_get_temp_dir() . '/lu-log-' . bin2hex(random_bytes(4));
        mkdir("{$dir}/vendor/acme/pay", 0777, true);
        file_put_contents("{$dir}/vendor/acme/pay/composer.json", '{"require": {"psr/log": "^1.0.0"}}');
        file_put_contents("{$dir}/composer.lock", '{"packages": [{"name": "acme/pay", "version": "1.14.0"}]}');
        $flat = "Problem 1 - Root composer.json requires laravel/framework ^12.0 -> satisfiable by laravel/framework[v12.77.0, v12.78.0]. - Root composer.json requires acme/pay ^1.14 -> satisfiable by acme/pay[1.14.0]. - Conclusion: don't install psr/log 3.0.2 (conflict analysis result)";
        $held = static fn (string $text) => array_map(static fn (array $f) => [$f[1], $f[2]], (new \ReflectionMethod(UpgradeRunner::class, 'silentlyOnOldLog'))->invoke(null, $dir, $text));

        self::assertSame([['acme/pay', '^1.0.0']], $held($flat));
        self::assertSame([], $held(str_replace('[1.14.0]', '[1.14.0, 2.0.0]', $flat)), 'a newer release may ask for a newer log');
        self::assertSame([], $held(str_replace("don't install psr/log 3.0.2", 'something else', $flat)));
        (new \Gradus\Upgrade\Shell())->run(['rm', '-rf', $dir], sys_get_temp_dir());
    }

    public function testBelowOneTheMinorIsTheMajor(): void
    {
        $m = new \ReflectionMethod(UpgradeRunner::class, 'newerMajor');

        self::assertSame('^0.5', $m->invoke(null, '^0.4', 'v0.5.0'), 'vectorface/whip 0.4 → 0.5 is a major in semver');
        self::assertNull($m->invoke(null, '^0.4', 'v0.4.9'));
        self::assertSame('^3.0', $m->invoke(null, '^2.0', 'v3.1.0'));
        self::assertNull($m->invoke(null, '^2.0', 'v2.9.0'));
        self::assertSame('^1.0', $m->invoke(null, '^0.9', '1.2.0'));
        self::assertSame('^7.4', $m->invoke(null, '~7.4.1', '7.19.0'), 'held on one minor');
        self::assertSame('^1.24', $m->invoke(null, '1.24', '1.30.1'), 'one exact release');
        self::assertSame('^3.3', $m->invoke(null, 'v3.3.0', '3.3.4'), 'a later patch');
        self::assertNull($m->invoke(null, 'v3.3.4', '3.3.4'));
        self::assertNull($m->invoke(null, '^7.4', '7.19.0'));
        self::assertNull($m->invoke(null, '~7.4', '7.19.0'));
    }

    public function testACaretBelowOneKeepsTheMinor(): void
    {
        self::assertSame('^0.14', \Gradus\Audit\PackageCompatibility::caret('0.14.8'), 'brick/math: ^0.0 allows no release');
        self::assertSame('^4.0', \Gradus\Audit\PackageCompatibility::caret('v4.2.1'));
    }

    public function testAPackageOfAPackageCanNeedANewerPhp(): void
    {
        $m = new \ReflectionMethod(UpgradeRunner::class, 'indirectPhpNeeds');
        $output = 'Problem 1 - Root composer.json requires saloonphp/xml-wrangler ^1.2 -> satisfiable by saloonphp/xml-wrangler[v1.2.0, ..., v1.5.1]. '
            . '- veewee/xml[3.2.0, ..., 3.3.0] require azjezz/psl ^3.0 -> found azjezz/psl[3.0.0, ..., 3.3.0] but these were not loaded, because they are affected by security advisories ("PKSA-x"). '
            . '- veewee/xml[3.4.0, ..., 3.8.0] require php ~8.3.0 || ~8.4.0 || ~8.5.0 -> your php version (8.2.35; overridden via config.platform) does not satisfy that requirement. '
            . '- illuminate/support[v5.6.0] require php ^7.1.3 -> your php version (8.2.35) does not satisfy that requirement.';

        self::assertSame(['saloonphp/xml-wrangler' => ['veewee/xml', '8.3']], $m->invoke(null, $output, ['saloonphp/xml-wrangler', 'laravel/framework'], '8.2', '8.5'));
        self::assertSame([], $m->invoke(null, $output, ['saloonphp/xml-wrangler'], '8.3', '8.5'), 'already there');
    }

    public function testAnIndirectPackageWhoseEveryReleaseNeedsANewerPhp(): void
    {
        $needs = static fn (string $flat) => (new \ReflectionMethod(UpgradeRunner::class, 'indirectPhpNeeds'))->invoke(null, $flat, ['lychee-org/phpstan-lychee'], '8.2', '8.5');
        $problem = 'Problem 1 - Root composer.json requires lychee-org/phpstan-lychee ^2.0 -> satisfiable by lychee-org/phpstan-lychee[v2.0.0, ..., 2.0.6]. - lychee-org/phpstan-lychee[v2.0.0, ..., 2.0.6] require slam/phpstan-extensions ^6.6 -> satisfiable by slam/phpstan-extensions[v6.6.0, ..., v6.10.0].'
            . ' - slam/phpstan-extensions v6.10.0 requires php ~8.5.0 || ~8.6.0 -> your php version (8.2.35; overridden via config.platform, same as actual) does not satisfy that requirement.'
            . ' - slam/phpstan-extensions v6.6.0 requires php ~8.3.0 || ~8.4.0 -> your php version (8.2.35; overridden via config.platform, same as actual) does not satisfy that requirement.';

        self::assertSame(['lychee-org/phpstan-lychee' => ['slam/phpstan-extensions', '8.3']], $needs($problem));
        self::assertSame([], $needs($problem . ' - acme/x 1.0 requires acme/y ^1 -> found acme/y[1.0] but it conflicts with your root composer.json require (^2).'), 'a newer PHP would not be enough');
    }

    public function testAForkAcceptsTheMajorAnotherPackageAsksFor(): void
    {
        $newer = static fn (string $flat, array $forks) => (new \ReflectionMethod(UpgradeRunner::class, 'newerForForks'))->invoke(null, $flat, $forks);
        $problem = 'Problem 1 - Root composer.json requires laravel/fortify ^1.20 -> satisfiable by laravel/fortify[v1.45.0, 1.x-dev]. '
            . '- laravel/fortify[v1.45.0, ..., 1.x-dev] require bacon/bacon-qr-code ^3.0 -> satisfiable by bacon/bacon-qr-code[v3.0.0, ..., v3.1.1]. '
            . '- simplesoftwareio/simple-qrcode 4.2.0 requires bacon/bacon-qr-code ^2.0 -> satisfiable by bacon/bacon-qr-code[2.0.0, ..., 2.0.8]. '
            . '- You can only install one version of a package, so only one of these can be installed: bacon/bacon-qr-code[2.0.0, ..., 2.0.8, v3.0.0, ..., v3.1.1].';

        self::assertSame(['bacon/bacon-qr-code' => '^3.0'], $newer($problem, ['simplesoftwareio/simple-qrcode']));
        self::assertSame([], $newer($problem, []), 'not a fork: its authors decide what it accepts');
        self::assertSame([], $newer($problem, ['laravel/fortify']), 'never back to an older major');
    }

    public function testWhatAForkAsksForOnlyInVulnerableReleasesIsFound(): void
    {
        $unsafe = static fn (string $flat, array $forks) => (new \ReflectionMethod(UpgradeRunner::class, 'unsafeForForks'))->invoke(null, $flat, $forks);
        $problem = 'Problem 1 - Root composer.json requires ankitpokhrel/tus-php ^2.3 -> satisfiable by ankitpokhrel/tus-php[2.3.0]. '
            . '- ankitpokhrel/tus-php 2.3.0 requires nesbot/carbon ^1.26.3 || ^2.0 -> found nesbot/carbon[1.26.3, ..., 1.39.1, 2.0.0, ..., 2.73.0] '
            . 'but these were not loaded, because they are affected by security advisories ("PKSA-4m8w-st5d-6d84").';

        self::assertSame(['nesbot/carbon' => '^1.26.3 || ^2.0'], $unsafe($problem, ['ankitpokhrel/tus-php']));
        self::assertSame([], $unsafe($problem, []), 'not a fork: a decision for the user');
        self::assertSame([], $unsafe($problem, ['ankitpokhrel/tus-php', 'nesbot/carbon']));
    }

    public function testWhatAForkAsksForThatHoldsAnOlderMajorIsFound(): void
    {
        $behind = static fn (string $flat, array $forks) => (new \ReflectionMethod(UpgradeRunner::class, 'behindForks'))->invoke(null, $flat, $forks);
        $problem = 'Problem 1 - enlightn/enlightn 2.10.0 requires phpstan/phpstan-deprecation-rules ^1.1 -> satisfiable by phpstan/phpstan-deprecation-rules[1.1.0, ..., 1.2.1]. '
            . '- larastan/larastan v3.16.0 requires phpstan/phpstan ^2.4.0 -> satisfiable by phpstan/phpstan[2.4.0, 2.4.1]. '
            . '- phpstan/phpstan-deprecation-rules[1.1.2, ..., 1.1.3] require phpstan/phpstan ^1.10 -> satisfiable by phpstan/phpstan[1.10.0, ..., 1.12.34]. '
            . '- You can only install one version of a package, so only one of these can be installed: phpstan/phpstan[1.9.3, ..., 2.4.1].';

        self::assertSame(['phpstan/phpstan-deprecation-rules' => '^1.1'], $behind($problem, ['enlightn/enlightn']));
        self::assertSame([], $behind($problem, []), 'not a fork: a decision for the user');
        self::assertSame([], $behind($problem, ['enlightn/enlightn', 'larastan/larastan']));
    }

    public function testWhatAForkAsksForCanBeWidened(): void
    {
        $as = static fn (string $constraint) => (new \ReflectionMethod(UpgradeRunner::class, 'forkConstraint'))->invoke(null, $constraint, 'v2.10.3');

        self::assertSame('^2.10.3', $as('self.version'), '"self.version || ^3.0" is no constraint');
        self::assertSame('^2.0.0', $as('2.0.0'), 'bacon-qr-code 2.0.0 refuses PHP 8, 2.0.8 does not');
        self::assertSame('^5.0 || ^6.0', $as('^5.0 || ^6.0'));
        self::assertSame('1.*', $as('1.*'));
    }

    public function testTwoRequirementsThatAskForTwoMajorsOfAThirdPackage(): void
    {
        $apart = (new \ReflectionMethod(UpgradeRunner::class, 'majorsApart'))->invoke(null, 'Problem 1 - laravel/cashier[v16.12.0, ..., 16.x-dev] require moneyphp/money ^4.0 -> satisfiable by moneyphp/money[v4.0.0-beta1, ..., v4.10.1]. '
            . '- scottlaurent/accounting v0.4.0 requires moneyphp/money ^3.3.3 -> satisfiable by moneyphp/money[v3.3.3, 3.x-dev]. - You can only install one version of a package.');

        self::assertSame([['scottlaurent/accounting', 'moneyphp/money', '^3.3.3', '^4.0', 'laravel/cashier']], $apart);
    }

    /** Without /u, \R also matches the byte 0x85, which is half of a letter in UTF-8 (the Chinese 配, Å): files came out broken. */
    public function testNoPatternSplitsALetterInTwo(): void
    {
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (preg_match('/\\\\R(?![a-zA-Z])/', (string) file_get_contents($file->getPathname()))) {
                $found[] = $file->getFilename();
            }
        }

        self::assertSame([], $found, 'write (?>\r\n|\n|\r) instead');
    }

    public function testAPackageKeptAsALocalForkIsNotMovedToANewerMajor(): void
    {
        $dir = sys_get_temp_dir() . '/lu-fork-' . bin2hex(random_bytes(4));
        mkdir("{$dir}/packages/acme/admin", 0777, true);
        file_put_contents("{$dir}/composer.json", (string) json_encode(['require' => ['laravel/framework' => '^10.0', 'acme/admin' => '^3.0', 'acme/other' => '^1.0']]));
        $versions = [['version' => '5.0.0', 'require' => ['php' => '^8.1']]];
        $http = new \Symfony\Component\HttpClient\MockHttpClient(static function (string $method, string $url) use ($versions) {
            $name = substr((string) parse_url($url, PHP_URL_PATH), 4, -5);

            return new \Symfony\Component\HttpClient\Response\MockResponse((string) json_encode(['packages' => [$name => $versions]]));
        });
        $runner = (new \ReflectionClass(UpgradeRunner::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($runner, 'compatibility'))->setValue($runner, new \Gradus\Audit\PackageCompatibility($http));
        (new \ReflectionProperty($runner, 'skeleton'))->setValue($runner, ['_symfony' => []]);
        $output = "\n  Problem 1\n    - Root composer.json requires acme/admin ^3.0, it conflicts\n    - Root composer.json requires acme/other ^1.0, it conflicts\n";

        $bumps = (new \ReflectionMethod($runner, 'securityBumps'))->invoke($runner, (new \Gradus\Project\ProjectInspector())->inspect($dir), $output, 12, '8.2', []);

        self::assertSame(['acme/other' => '^5.0'], $bumps);
        (new \Gradus\Upgrade\Shell())->run(['rm', '-rf', $dir], sys_get_temp_dir());
    }

    public function testAStepThatIsUndoneLeavesNothingChangedForTheResume(): void
    {
        $dir = sys_get_temp_dir() . '/lu-undone-' . bin2hex(random_bytes(4));
        mkdir("{$dir}/public/js/filament", 0777, true);
        $shell = new \Gradus\Upgrade\Shell();
        $shell->mustRun(['git', 'init', '-q'], $dir);
        $files = ['composer.json', 'composer.lock', 'public/js/filament/app.js'];
        foreach ($files as $file) {
            file_put_contents("{$dir}/{$file}", "{}\n");
        }
        $git = new \Gradus\Upgrade\GitWorkspace($dir, $shell);
        $git->commit('start', $files);
        foreach ($files as $file) {
            file_put_contents("{$dir}/{$file}", "{\"new\": 1}\n");
        }
        $runner = (new \ReflectionClass(UpgradeRunner::class))->newInstanceWithoutConstructor();
        foreach (['path' => $dir, 'shell' => $shell, 'git' => $git] as $name => $value) {
            (new \ReflectionProperty($runner, $name))->setValue($runner, $value);
        }

        (new \ReflectionMethod($runner, 'restoreComposerFiles'))->invoke($runner);
        $left = trim($shell->run(['git', 'status', '--porcelain'], $dir)->output);
        $shell->run(['rm', '-rf', $dir], sys_get_temp_dir());

        self::assertSame('', $left);
    }

    public function testAResumedUpgradeSaysTheLaravelItStartedFrom(): void
    {
        $php = new \Gradus\Audit\UpgradeStep('php', '8.2', '8.5', '', [], false);
        $laravel = new \Gradus\Audit\UpgradeStep('laravel', '12', '13', '', [], false);
        $state = static fn (array $steps) => new \Gradus\Upgrade\UpgradeState('gradus/laravel-13', 'main', '8.2', 13, false, $steps);

        self::assertSame('12', $state([$php, $laravel])->startedFromLaravel());
        self::assertNull($state([$php])->startedFromLaravel());
    }

    public function testTheFilesARuleMakesAreInItsCommit(): void
    {
        $dir = sys_get_temp_dir() . '/lu-new-' . bin2hex(random_bytes(4));
        mkdir("{$dir}/app/Http/Livewire", 0777, true);
        mkdir("{$dir}/config");
        $shell = new \Gradus\Upgrade\Shell();
        file_put_contents("{$dir}/app/Http/Livewire/A.php", "<?php\nclass A {}\n");
        foreach ([['init', '-q'], ['add', '.'], ['-c', 'user.name=t', '-c', 'user.email=t@example.invalid', 'commit', '-qm', 'x']] as $git) {
            $shell->mustRun(['git', ...$git], $dir);
        }
        $runner = (new \ReflectionClass(UpgradeRunner::class))->newInstanceWithoutConstructor();
        $set = static fn (string $name, mixed $value) => (new \ReflectionProperty($runner, $name))->setValue($runner, $value);
        $set('path', $dir);
        $set('shell', $shell);
        $set('git', new \Gradus\Upgrade\GitWorkspace($dir, $shell));
        $set('io', new \Symfony\Component\Console\Style\SymfonyStyle(new \Symfony\Component\Console\Input\ArrayInput([]), new \Symfony\Component\Console\Output\NullOutput()));
        $step = new \Gradus\Upgrade\StepContext(new \Gradus\Audit\UpgradeStep('laravel', '10', '12', ''), [11, 12], '8.2', '8.2', ['livewire/livewire' => 'v2.12.0'], ['livewire/livewire' => 'v3.6.0']);

        (new \ReflectionMethod($runner, 'applyRules'))->invoke($runner, [new \Gradus\Upgrade\Rule\LivewireConfigRule()], $step);

        self::assertSame('config/livewire.php', trim($shell->run(['git', 'show', '--name-only', '--format=', 'HEAD'], $dir)->output));
        self::assertSame([], (new \Gradus\Upgrade\GitWorkspace($dir, $shell))->newFiles());
        $shell->run(['rm', '-rf', $dir], sys_get_temp_dir());
    }

    public function testAFileARuleBreaksGoesBackAsItWas(): void
    {
        $dir = sys_get_temp_dir() . '/lu-guard-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $shell = new \Gradus\Upgrade\Shell();
        file_put_contents("{$dir}/a.php", "<?php\n\$a = 1;\n");
        file_put_contents("{$dir}/b.php", "<?php\n\$b = 1;\n");
        foreach ([['init', '-q'], ['add', '.'], ['-c', 'user.name=t', '-c', 'user.email=t@example.invalid', 'commit', '-qm', 'x']] as $git) {
            $shell->mustRun(['git', ...$git], $dir);
        }
        file_put_contents("{$dir}/a.php", "<?php\n\$a = ;\n");
        file_put_contents("{$dir}/b.php", "<?php\n\$b = 2;\n");
        $runner = (new \ReflectionClass(UpgradeRunner::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($runner, 'path'))->setValue($runner, $dir);
        (new \ReflectionProperty($runner, 'shell'))->setValue($runner, $shell);

        $kept = (new \ReflectionMethod($runner, 'withoutBrokenFiles'))->invoke($runner, new \Gradus\Upgrade\Rule\LoopLineBreaksRule(), ['a.php', 'b.php']);

        self::assertSame(['b.php'], $kept);
        self::assertSame("<?php\n\$a = 1;\n", file_get_contents("{$dir}/a.php"));
        self::assertStringContainsString('a.php: the rule laravel10-loop-line-breaks', (new \ReflectionProperty($runner, 'toReview'))->getValue($runner)[0]);
        $shell->run(['rm', '-rf', $dir], sys_get_temp_dir());
    }

    public function testCompanionsOfAPackageThatMovesAreFound(): void
    {
        $dir = sys_get_temp_dir() . '/lu-held-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents("{$dir}/composer.lock", (string) json_encode(['packages' => [['name' => 'a/free', 'require' => ['pestphp/pest' => '^3.0|^4.0|^5.0']]], 'packages-dev' => [
            ['name' => 'pestphp/pest', 'require' => ['php' => '^8.2']],
            ['name' => 'pestphp/pest-plugin-laravel', 'require' => ['pestphp/pest' => '^3.8.2']],
            ['name' => 'pestphp/together', 'require' => ['pestphp/pest' => 'self.version']],
        ]]));

        self::assertSame(['pestphp/pest-plugin-laravel', 'pestphp/together'], (new \ReflectionMethod(UpgradeRunner::class, 'heldTo'))->invoke(null, $dir, ['pestphp/pest' => '^5.0']));
        (new \Gradus\Upgrade\Shell())->run(['rm', '-rf', $dir], sys_get_temp_dir());
    }

    public function testAForkWithKnownVulnerabilitiesIsNamed(): void
    {
        $output = "Problem 1\n - Root composer.json requires dcat/laravel-admin ^1.7, found dcat/laravel-admin[1.7.9] but these\n were not loaded, because they are affected by security advisories (\"PKSA-a\", \"PKSA-b\").\n - x requires acme/y ^1 -> found acme/y[1.0] but these were not loaded, because they are affected by security advisories (\"PKSA-c\").";

        self::assertSame(['dcat/laravel-admin' => 'PKSA-a, PKSA-b'], (new \ReflectionMethod(UpgradeRunner::class, 'vulnerableForks'))->invoke(null, $output, ['/app/packages/dcat/laravel-admin']));
    }

    public function testADependencyMovesNoFurtherThanThePackageThatNeedsItTakes(): void
    {
        $asked = new \ReflectionMethod(UpgradeRunner::class, 'constraintsAsked');
        $limit = new \ReflectionMethod(UpgradeRunner::class, 'noNewerThanAsked');
        $problem = ' - Root composer.json requires stripe/stripe-php ^10.13 -> satisfiable by stripe/stripe-php[v10.13.0]. - laravel/cashier[v16.0.0, ..., v16.5.0] require stripe/stripe-php ^17.4|^18.0|^21.0 -> found stripe/stripe-php[v17.4.0, ..., v21.1.0] but it conflicts with your root composer.json require (^10.13).';

        self::assertSame(['^17.4|^18.0|^21.0'], $asked->invoke(null, $problem, 'stripe/stripe-php'));
        self::assertSame('21.0.0', $limit->invoke(null, '24.1.0', ['^17.4|^18.0|^21.0']));
        self::assertSame('21.3.0', $limit->invoke(null, '21.3.0', ['^17.4|^21.0']), 'accepted as it is');
        self::assertSame('4.2.0', $limit->invoke(null, '4.2.0', []), 'nobody asks');
        self::assertSame('2.5.0', $limit->invoke(null, '4.0.0', ['>=1.2 <3.0', '~2.5.3']), 'an upper bound is not a version to take');
    }

    public function testARequirementHeldToOldLaravelComponentsByItsOwnPackage(): void
    {
        $problem = 'Problem 1 - Root composer.json requires arcanedev/log-viewer ^11.0 -> satisfiable by arcanedev/log-viewer[11.0.0, 11.0.1]. - arcanedev/log-viewer[11.0.0, ..., 11.0.1] require arcanedev/support ^11.0 -> satisfiable by arcanedev/support[11.0.0].'
            . ' - arcanedev/support 11.0.0 requires illuminate/contracts ^11.0 -> satisfiable by illuminate/contracts[v11.0.0, ..., 11.x-dev]. - Only one of these can be installed: illuminate/contracts[v11.0.0], laravel/framework[v12.77.0]. laravel/framework replaces illuminate/contracts and thus cannot coexist with it.';
        $held = static fn (int $laravel, array $direct) => (new \ReflectionMethod(UpgradeRunner::class, 'heldToOldLaravel'))->invoke(null, $problem, $laravel, $direct);

        self::assertSame(['arcanedev/log-viewer' => 'arcanedev/support'], $held(12, ['arcanedev/log-viewer']));
        self::assertSame([], $held(11, ['arcanedev/log-viewer']), 'it accepts this Laravel');
        self::assertSame([], $held(12, ['acme/other']));
    }

    public function testAForkAcceptsTheNewMajorOfWhatItExtends(): void
    {
        $dir = sys_get_temp_dir() . '/lu-forks-' . bin2hex(random_bytes(4));
        mkdir("{$dir}/packages/acme/testing", 0777, true);
        mkdir("{$dir}/packages/acme/own", 0777, true);
        $requires = ['inertiajs/inertia-laravel' => '^0.3 || ^1.3', 'php' => '>=8.0'];
        file_put_contents("{$dir}/packages/acme/testing/composer.json", json_encode(['name' => 'acme/testing', 'version' => '2.2.5', 'require' => $requires]));
        file_put_contents("{$dir}/packages/acme/own/composer.json", json_encode(['name' => 'acme/own', 'require' => $requires]));
        file_put_contents("{$dir}/composer.lock", json_encode(['packages' => [['name' => 'acme/testing', 'require' => $requires], ['name' => 'acme/own', 'require' => $requires]]]));
        $m = new \ReflectionMethod(UpgradeRunner::class, 'widenForksFor');

        $changed = $m->invoke(null, $dir, ['inertiajs/inertia-laravel' => '^3.0']);
        $fork = json_decode((string) file_get_contents("{$dir}/packages/acme/testing/composer.json"), true);
        $own = json_decode((string) file_get_contents("{$dir}/packages/acme/own/composer.json"), true);
        exec('rm -rf ' . escapeshellarg($dir));

        self::assertSame(['acme/testing'], $changed, 'a package of the app itself is not a fork of Gradus');
        self::assertSame('^0.3 || ^1.3 || ^3.0', $fork['require']['inertiajs/inertia-laravel']);
        self::assertSame($requires, $own['require']);
    }

    public function testWhatAForkAsksForMovesOrIsForkedWithIt(): void
    {
        $dir = sys_get_temp_dir() . '/lu-parts-' . bin2hex(random_bytes(4));
        mkdir("{$dir}/packages/acme/admin", 0777, true);
        $laravel = ['illuminate/support' => '^12.0'];
        file_put_contents("{$dir}/packages/acme/admin/composer.json", json_encode(['name' => 'acme/admin', 'version' => '2.1.0', 'require' => ['acme/sortable' => '3.*|4.*', 'acme/support' => '^9.0', 'acme/fine' => '^1.0', 'acme/plain' => '^1.0']]));
        file_put_contents("{$dir}/composer.lock", json_encode(['packages' => [
            ['name' => 'acme/sortable', 'version' => '4.5.2', 'require' => $laravel], ['name' => 'acme/support', 'version' => '9.0.1', 'require' => $laravel],
            ['name' => 'acme/fine', 'version' => '1.0.0', 'require' => $laravel], ['name' => 'acme/plain', 'version' => '1.0.0', 'require' => []],
        ]]));
        $release = static fn (string $version, string $support) => ['version' => $version, 'require' => ['illuminate/support' => $support]];
        $packages = [
            'laravel/framework' => [['version' => 'v13.0.0', 'require' => ['php' => '^8.3']]],
            'acme/sortable' => [$release('5.1.1', '^12.0|^13.0'), $release('4.5.2', '^12.0')],
            'acme/support' => [$release('11.0.0', '^11.0'), $release('9.0.1', '^9.0')],
            'acme/fine' => [$release('1.2.0', '^12.0|^13.0')],
        ];
        $asked = [];
        $http = new \Symfony\Component\HttpClient\MockHttpClient(static function (string $method, string $url) use ($packages, &$asked) {
            preg_match('#p2/(.+?)(?:~dev)?\.json#', $url, $m);
            $asked[] = $m[1];

            return new \Symfony\Component\HttpClient\Response\MockResponse((string) json_encode(['packages' => [$m[1] => $packages[$m[1]] ?? []]]));
        });

        $parts = (new \ReflectionMethod(UpgradeRunner::class, 'partsOfForks'))->invoke(null, new \Gradus\Audit\PackageCompatibility($http), $dir, 13, '8.3', []);
        exec('rm -rf ' . escapeshellarg($dir));

        self::assertSame([['acme/sortable' => '^5.0'], ['acme/support' => 'acme/admin']], $parts);
        self::assertNotContains('acme/plain', $asked, 'it says nothing about Laravel');
    }

    public function testOnlyAPackageWithALoggerOfItsOwnStaysOnTheOldPsrLog(): void
    {
        $dir = sys_get_temp_dir() . '/lu-logger-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $m = new \ReflectionMethod(UpgradeRunner::class, 'implementsLogger');
        $says = static function (string $code) use ($dir, $m): bool {
            file_put_contents("{$dir}/a.php", "<?php\n{$code}\n");

            return $m->invoke(null, $dir);
        };

        self::assertFalse($says('class A { public function __construct(private LoggerInterface $log) {} }'));
        self::assertFalse($says('use Psr\Log\LogLevel; class A { const X = LogLevel::ERROR; }'));
        self::assertFalse($says('class A { public function logger(): LoggerInterface { return $this->log; } }'));
        self::assertTrue($says("class A implements LoggerInterface\n{\n}"));
        self::assertTrue($says('class A extends \Psr\Log\AbstractLogger {}'));
        self::assertTrue($says('class A { use LoggerTrait; }'));
        exec('rm -rf ' . escapeshellarg($dir));
    }

    public function testExtensionsThatComeWithPhpDoNotHoldTheOldOne(): void
    {
        $m = new \ReflectionMethod(UpgradeRunner::class, 'extensionsHeldTo');
        $require = ['php' => '^7.4', 'ext-curl' => '^7.4', 'ext-gd' => '*', 'ext-mbstring' => '^7.4 || ^8.0', 'ext-redis' => '^5.3', 'ext-zip' => '>=7.2'];

        self::assertSame(['ext-curl'], $m->invoke(null, $require, '7.4', '8.2'), 'ext-redis has versions of its own');
        self::assertSame([], $m->invoke(null, $require, '7.4', '7.4'));
    }

    public function testARequirementThatAsksForAnOlderMajorWhenComposerNamesOnlyThatOne(): void
    {
        $call = static fn (string $method, mixed ...$args) => (new \ReflectionMethod(UpgradeRunner::class, $method))->invoke(null, ...$args);
        $flat = 'Problem 1 - Root composer.json requires jenssegers/agent ^2.6 -> satisfiable by jenssegers/agent[v2.6.0, ..., v2.6.4]. - Root composer.json requires laravel/jetstream ^5.6 -> satisfiable by laravel/jetstream[v5.6.0, 5.x-dev]. - jenssegers/agent[v2.6.0, ..., v2.6.4] require mobiledetect/mobiledetectlib ^2.7.6 -> satisfiable by mobiledetect/mobiledetectlib[2.8.32, ..., 2.x-dev].';

        self::assertSame([['jenssegers/agent', 'mobiledetect/mobiledetectlib', '^2.7.6', ['laravel/jetstream']]], $call('askedAlone', $flat, ['jenssegers/agent', 'laravel/jetstream', 'laravel/framework']));
        self::assertTrue($call('asksForNewer', '^2.7.6', '^4.8.08'));
        self::assertFalse($call('asksForNewer', '^2.7.6', '^2.8|^4.0'));
        self::assertFalse($call('asksForNewer', '^4.0', '^2.7'));
    }
}
