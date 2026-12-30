<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Audit\PackageCompatibility;
use Gradus\Audit\PackageVerdict;
use Gradus\Project\Dependency;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;

final class PackageCompatibilityTest extends TestCase
{
    private PackageCompatibility $compatibility;

    protected function setUp(): void
    {
        $this->compatibility = new PackageCompatibility(new MockHttpClient());
    }

    private static function version(string $version, array $require, array $conflict = []): array
    {
        return ['version' => $version, 'require' => $require, 'conflict' => $conflict];
    }

    public function testTheNearestMajorThatLeavesTheOtherPackagesInPlaceIsPreferred(): void
    {
        $releases = json_encode(['packages' => ['acme/log' => [
            self::version('4.1.3', ['php' => '^8.2', 'filament/filament' => '^5.0']),
            self::version('3.1.3', ['php' => '^8.2', 'filament/filament' => '^4.0']),
            self::version('2.1.3', ['php' => '^8.2', 'filament/filament' => '^3.3']),
            self::version('1.0.13', ['php' => '^8.1', 'filament/filament' => '^3.0']),
        ]]]);
        $at = static fn (string $filament): ?string => (new PackageCompatibility(new MockHttpClient(static fn () => new \Symfony\Component\HttpClient\Response\MockResponse($releases))))
            ->nearerMajor('acme/log', '^1.0', '4.0', 12, '8.3', ['filament/filament' => $filament, 'acme/log' => '^1.0']);

        self::assertSame('2.1.3', $at('^3.2'));
        self::assertNull($at('^5.0'), 'the newest fits');
        self::assertNull($at('^2.0'), 'nothing fits: the newest, as before');
    }

    public function testASecureReleaseThatOnlyWaitsForANewerPhpIsFound(): void
    {
        $at = static function (array $phps, string $affected): ?array {
            $releases = json_encode(['packages' => ['acme/avatar' => [
                self::version('8.0.2', ['php' => '^8.3', 'illuminate/support' => '^12.68|^13.29']),
                self::version('6.5.1', ['php' => '>=8.2', 'illuminate/support' => '^11.0|^12.0']),
            ]]]);
            $advisories = json_encode(['advisories' => ['acme/avatar' => [['affectedVersions' => $affected]]]]);

            return (new PackageCompatibility(new MockHttpClient(static fn (string $method, string $url) => new \Symfony\Component\HttpClient\Response\MockResponse(str_contains($url, 'security-advisories') ? $advisories : $releases))))
                ->secureWithNewerPhp('acme/avatar', 12, $phps);
        };

        self::assertSame(['8.0.2', '8.3'], $at(['8.3', '8.4', '8.5'], '<=8.0.1'));
        self::assertNull($at([], '<=8.0.1'), 'the target PHP is reached already');
        self::assertNull($at(['8.3'], '<=8.0.2'), 'vulnerable there too');
    }

    public function testABundleIsJudgedByItsParts(): void
    {
        $packages = [
            'laravel/framework' => [self::version('v12.77.0', ['php' => '^8.2'])],
            'acme/tables' => [
                self::version('v13.0.0', ['php' => '^8.3', 'acme/tables-core' => '^13']),
                self::version('v12.0.0', ['php' => '^8.2', 'acme/tables-core' => '^12']),
                self::version('v10.1.0', ['php' => '^8.1', 'acme/tables-core' => '^10']),
            ],
            'acme/tables-core' => [
                self::version('v13.3.4', ['illuminate/support' => '^13']),
                self::version('v12.7.3', ['illuminate/support' => '^12']),
                self::version('v10.11.6', ['illuminate/support' => '^9|^10']),
            ],
        ];
        $http = new MockHttpClient(static function (string $method, string $url) use ($packages) {
            preg_match('#p2/(.+)\.json#', $url, $m);

            return new \Symfony\Component\HttpClient\Response\MockResponse(json_encode(['packages' => [$m[1] => $packages[$m[1]]]]));
        });
        $verdict = (new PackageCompatibility($http))->check(['acme/tables' => new Dependency('acme/tables', '^10.0', '10.1.0', false)], 12, '8.3')['acme/tables'];

        self::assertSame(PackageVerdict::BUMP, $verdict->status, '10 only looks compatible: its part wants Laravel 10');
        self::assertSame('12.0.0', $verdict->bestVersion);
        self::assertSame('12.0.0', $verdict->latestCompatible, 'not 13, whose part wants Laravel 13');
    }

    public function testThePhpHalfStaysAtAMajorTheAppsJavaScriptUnderstands(): void
    {
        $releases = [
            self::version('v3.8.0', ['php' => '^8.2', 'laravel/framework' => '^11.35|^12.0|^13.0']),
            self::version('v2.0.28', ['php' => '^8.1', 'laravel/framework' => '^10.0|^11.0|^12.0|^13.0']),
            self::version('v1.3.4', ['php' => '~8.3.0|~8.4.0', 'laravel/framework' => '^11.0|^12.0']),
        ];
        $latest = static function (?string $package, array $releases): ?string {
            $dir = sys_get_temp_dir() . '/gradus-pairs-' . bin2hex(random_bytes(4));
            mkdir($dir);
            if ($package !== null) {
                file_put_contents("{$dir}/package.json", $package);
            }
            $compatibility = new PackageCompatibility(new MockHttpClient(static function (string $method, string $url) use ($releases) {
                $name = str_contains($url, 'laravel/framework') ? 'laravel/framework' : 'inertiajs/inertia-laravel';

                return new \Symfony\Component\HttpClient\Response\MockResponse(json_encode(['packages' => [$name => $name === 'laravel/framework' ? [self::version('v13.49.0', ['php' => '^8.3'])] : $releases]]));
            }));
            $compatibility->fitFrontendOf($dir);
            @unlink("{$dir}/package.json");
            rmdir($dir);

            return $compatibility->check(['inertiajs/inertia-laravel' => new Dependency('inertiajs/inertia-laravel', '^1.3', '1.3.4', false)], 13, '8.5')['inertiajs/inertia-laravel']->latestCompatible;
        };

        self::assertSame('2.0.28', $latest('{"dependencies": {"@inertiajs/inertia": "^0.8.4", "@inertiajs/inertia-vue3": "^0.3.5"}}', $releases));
        self::assertSame('2.0.28', $latest('{"devDependencies": {"@inertiajs/react": "^2.0"}}', $releases));
        self::assertSame('3.8.0', $latest('{"dependencies": {"@inertiajs/vue3": "^3.0"}}', $releases));
        self::assertSame('3.8.0', $latest(null, $releases), 'not known: as before');
        self::assertSame('3.8.0', $latest('{"dependencies": {"@inertiajs/vue3": "^1.0"}}', [$releases[0], $releases[2]]), 'nothing older runs there');
    }

    public function testCompatibleWithinCurrentConstraint(): void
    {
        $verdict = $this->compatibility->judge(
            new Dependency('vendor/pkg', '^2.0', '2.1.0', false),
            [
                self::version('2.4.0', ['php' => '^8.2', 'illuminate/support' => '^11.0|^12.0|^13.0']),
                self::version('2.1.0', ['php' => '^8.1', 'illuminate/support' => '^10.0']),
            ],
            13,
            '8.5',
        );

        self::assertSame(PackageVerdict::OK, $verdict->status);
        self::assertSame('2.4.0', $verdict->bestVersion);
    }

    public function testAnOlderReleaseThanTheInstalledOneIsNoReasonToStay(): void
    {
        $versions = [
            self::version('3.3.62', ['php' => '^8.1', 'illuminate/database' => '^10.45|^11.0|^12.0']),
            self::version('2.17.59', ['php' => '^8.0', 'illuminate/database' => '^8.6|^9.0|^10.0']),
            self::version('2.0.14', ['php' => '^8.0']),
        ];
        $verdict = $this->compatibility->judge(new Dependency('filament/spatie-laravel-tags-plugin', '^2.0', '2.10.3', false), $versions, 12, '8.2');

        self::assertSame(PackageVerdict::BUMP, $verdict->status);
        self::assertSame('^3.3', $verdict->suggestedConstraint);
        self::assertSame(PackageVerdict::OK, $this->compatibility->judge(new Dependency('filament/spatie-laravel-tags-plugin', '^2.0', '2.0.14', false), $versions, 12, '8.2')->status, 'installed itself');
    }

    public function testPluginsFollowThePackageTheyExtend(): void
    {
        $packages = [
            'filament/filament' => [self::version('5.1.0', ['filament/forms' => 'self.version']), self::version('3.3.62', ['filament/forms' => 'self.version']), self::version('2.16.0', ['filament/forms' => 'self.version'])],
            'acme/breezy' => [self::version('3.2.0', ['filament/filament' => '^4.0|^5.0']), self::version('2.6.0', ['filament/filament' => '^3.0']), self::version('1.5.0', ['filament/filament' => '^2.15'])],
            'acme/repeater' => [self::version('3.0.0', ['filament/forms' => '^3.1']), self::version('2.0.0', ['filament/forms' => '^2.0']), self::version('1.0.0', ['filament/forms' => '^2.0'])],
            'acme/filament-impersonate' => [self::version('4.1.0', ['filament/filament' => '^4.0|^5.0']), self::version('3.16.0', ['filament/filament' => '^3.0']), self::version('2.20.0', [])],
            'acme/excel' => [self::version('2.0.0', ['filament/filament' => '^4.0']), self::version('1.1.15', ['filament/filament' => '^3.0']), self::version('1.1.5', ['filament/filament' => '^2.0'])],
            'acme/stuck' => [self::version('1.0.0', ['filament/filament' => '^2.0'])],
            'acme/other' => [self::version('2.0.0', []), self::version('1.0.0', [])],
        ];
        $http = new MockHttpClient(static function (string $method, string $url) use ($packages) {
            preg_match('#p2/(.+)\.json#', $url, $m);

            return new \Symfony\Component\HttpClient\Response\MockResponse(json_encode(['packages' => [$m[1] => $packages[$m[1]]]]));
        });
        $dependencies = $constraints = [];
        foreach (['filament/filament' => '2.16.0', 'acme/breezy' => '1.5.0', 'acme/repeater' => '1.0.0', 'acme/filament-impersonate' => '2.20.0', 'acme/excel' => '1.1.5', 'acme/stuck' => '1.0.0', 'acme/other' => '1.0.0'] as $name => $installed) {
            $constraints[$name] = '^' . implode('.', array_slice(explode('.', $installed), 0, 2));
            $dependencies[$name] = new Dependency($name, $constraints[$name], $installed, false);
        }
        $constraints['filament/filament'] = '^3.3';
        $compatibility = new PackageCompatibility($http);

        self::assertSame(
            ['acme/breezy' => '^2.6', 'acme/repeater' => '^3.0', 'acme/filament-impersonate' => '^3.16'],
            $compatibility->followers($dependencies, ['acme/excel' => '^1.1'] + $constraints, ['filament/filament' => '^3.3', 'acme/excel' => '^1.1'], 12, '8.2'),
            'another plugin that moves too is no host of the others, though they share a vendor',
        );
        self::assertSame([], $compatibility->followers($dependencies, $constraints, [], 12, '8.2'));
    }

    public function testAPackageOthersExtendStopsAtTheMajorTheyAllReach(): void
    {
        $parts = ['filament/forms' => 'self.version'];
        $packages = [
            'filament/filament' => [self::version('5.1.0', $parts), self::version('4.17.7', $parts), self::version('3.3.62', $parts)],
            'filament/forms' => [self::version('5.1.0', ['livewire/livewire' => '^4.1']), self::version('4.17.7', ['livewire/livewire' => '^3.5']), self::version('3.3.62', ['livewire/livewire' => '^3.5'])],
            'filament/media' => [self::version('5.1.0', $parts), self::version('4.17.7', $parts), self::version('3.3.62', $parts)],
            'acme/calendar' => [self::version('5.0.0', ['filament/filament' => '^4.0|^5.0']), self::version('4.0.1', ['filament/filament' => '^4.0|^5.0'])],
            'acme/translations' => [self::version('5.0.2', ['filament/filament' => '^4.0']), self::version('4.0.13', ['filament/filament' => '^3.0'])],
            'acme/export' => [self::version('5.0.3', ['filament/forms' => '^5.0']), self::version('4.0.3', ['filament/forms' => '^4.0']), self::version('3.0.15', ['filament/forms' => '^3.0'])],
            'livewire/livewire' => [self::version('4.2.0', []), self::version('3.8.12', [])],
        ];
        $http = new MockHttpClient(static function (string $method, string $url) use (&$packages) {
            preg_match('#p2/(.+)\.json#', $url, $m);

            return new \Symfony\Component\HttpClient\Response\MockResponse(json_encode(['packages' => [$m[1] => $packages[$m[1]]]]));
        });
        $dependencies = [];
        foreach (['filament/filament' => '3.3.62', 'filament/media' => '3.3.62', 'acme/calendar' => '3.2.4', 'acme/translations' => '4.0.13', 'acme/export' => '3.0.15', 'livewire/livewire' => '3.8.12'] as $name => $installed) {
            $dependencies[$name] = new Dependency($name, '^' . implode('.', array_slice(explode('.', $installed), 0, 2)), $installed, false);
        }
        $constraints = ['acme/calendar' => '^4.0'] + array_map(static fn (Dependency $d) => $d->constraint, $dependencies);
        $compatibility = new PackageCompatibility($http);

        [$bumps, $settled] = $compatibility->withinReach(['acme/calendar' => '^5.0', 'filament/filament' => '^5.0'], $dependencies, $constraints, [], 13, '8.3');
        self::assertSame(['filament/filament' => '^4.0'], $settled);
        self::assertSame(['filament/filament' => '^4.0', 'filament/media' => '^4.17', 'acme/translations' => '^5.0', 'acme/export' => '^4.0'], $bumps, 'its plugins with it, the calendar where it is');

        [$bumps, $again] = $compatibility->withinReach(['filament/filament' => '^5.0', 'livewire/livewire' => '^4.0', 'acme/export' => '^5.0', 'acme/calendar' => '^5.0'], $dependencies, $bumps + $constraints, $settled, 13, '8.3');
        self::assertSame(['acme/calendar' => '^5.0'], $bumps, 'nothing goes past the major it was kept at');
        self::assertSame($settled, $again);

        $newest = ['filament/filament' => '^5.0', 'livewire/livewire' => '^4.0'];
        self::assertSame([$newest, []], $compatibility->withinReach($newest, array_diff_key($dependencies, ['acme/translations' => true]), $constraints, [], 13, '8.3'), 'every plugin reaches the newest: as before');
        $packages['acme/translations'] = [self::version('4.0.13', ['filament/filament' => '^3.0'])];
        self::assertSame([$newest, []], (new PackageCompatibility($http))->withinReach($newest, $dependencies, $constraints, [], 13, '8.3'), 'left behind at both: the middle major would not help');
    }

    public function testABranchInstalledDoesNotGoBackToTheFirstReleases(): void
    {
        $versions = [
            self::version('11.0.0', ['php' => '^8.2', 'illuminate/support' => '^11.0']),
            self::version('1.0.0', ['patchwork/utf8' => '~1.1']),
        ];

        self::assertSame(PackageVerdict::BLOCKED, $this->compatibility->judge(new Dependency('acme/support', '^12.0', 'dev-develop', false), $versions, 13, '8.3')->status);
        self::assertSame('1.0.0', $this->compatibility->judge(new Dependency('acme/support', '^1.0', 'dev-develop', false), $versions, 13, '8.3')->bestVersion);
        foreach (['dev-develop as 12.0', '^12@dev', '^12||^13', '^12 || ^13'] as $constraint) {
            self::assertSame(PackageVerdict::BLOCKED, $this->compatibility->judge(new Dependency('acme/support', $constraint, 'dev-develop', false), $versions, 13, '8.3')->status, $constraint);
        }
        foreach (['dev-laravel-9', 'dev-php8', 'dev-master#9f2a9c1'] as $branch) {
            self::assertSame(PackageVerdict::BUMP, $this->compatibility->judge(new Dependency('acme/support', $branch, strtok($branch, '#'), false), $versions, 13, '8.3')->status, 'a number in its name is no version');
        }
    }

    public function testNeedsMajorBump(): void
    {
        $verdict = $this->compatibility->judge(
            new Dependency('laravel/sanctum', '^3.3', '3.3.3', false),
            [
                self::version('v4.5.0', ['php' => '^8.2', 'illuminate/support' => '^11.0|^12.0|^13.0']),
                self::version('v3.3.3', ['php' => '^8.0', 'illuminate/support' => '^9.21|^10.0']),
            ],
            13,
            '8.5',
        );

        self::assertSame(PackageVerdict::BUMP, $verdict->status);
        self::assertSame('4.5.0', $verdict->bestVersion);
    }

    public function testBlockedWhenNoReleaseSupportsTheTarget(): void
    {
        $verdict = $this->compatibility->judge(
            new Dependency('old/pkg', '^1.0', '1.0.0', false),
            [self::version('1.0.0', ['php' => '^7.4|^8.0', 'illuminate/support' => '^8.0|^9.0'])],
            13,
            '8.5',
        );

        self::assertSame(PackageVerdict::BLOCKED, $verdict->status);
        self::assertNull($verdict->bestVersion);
    }

    public function testConflictWithFrameworkExcludesRelease(): void
    {
        $verdict = $this->compatibility->judge(
            new Dependency('nunomaduro/collision', '^7.0', '7.11.0', true),
            [
                self::version('v8.9.6', ['php' => '^8.2']),
                self::version('v7.11.0', ['php' => '^8.1'], ['laravel/framework' => '>=11.0.0']),
            ],
            13,
            '8.5',
        );

        self::assertSame(PackageVerdict::BUMP, $verdict->status);
        self::assertSame('8.9.6', $verdict->bestVersion);
    }

    public function testSharedDependencyClashWithTargetFramework(): void
    {
        $framework = self::version('v13.0.0', ['php' => '^8.3', 'symfony/console' => '^7.4|^8.0']);

        $verdict = $this->compatibility->judge(
            new Dependency('vendor/cli-tool', '^1.0', '1.2.0', true),
            [
                self::version('2.0.0', ['php' => '^8.2', 'symfony/console' => '^7.4']),
                self::version('1.2.0', ['php' => '^8.1', 'symfony/console' => '^6.4']),
            ],
            13,
            '8.5',
            $framework,
        );

        self::assertSame(PackageVerdict::BUMP, $verdict->status);
        self::assertSame('2.0.0', $verdict->bestVersion);
    }

    public function testPhpunitMustMatchTheFrameworksTestedRange(): void
    {
        $framework = self::version('v13.0.0', ['php' => '^8.3']) + ['require-dev' => ['phpunit/phpunit' => '^11.5.50 || ^12.5.8']];

        $verdict = $this->compatibility->judge(
            new Dependency('phpunit/phpunit', '^10.1', '10.5.39', true),
            [
                self::version('12.5.9', ['php' => '>=8.3']),
                self::version('10.5.67', ['php' => '>=8.1']),
            ],
            13,
            '8.5',
            $framework,
        );

        self::assertSame(PackageVerdict::BUMP, $verdict->status);
        self::assertSame('12.5.9', $verdict->bestVersion);
    }

    public function testLooseConstraintStillFlagsMajorJump(): void
    {
        $verdict = $this->compatibility->judge(
            new Dependency('spatie/laravel-permission', '*', '6.10.1', false),
            [
                self::version('8.5.0', ['php' => '^8.3', 'illuminate/support' => '^12.0|^13.0']),
                self::version('6.10.1', ['php' => '^8.0', 'illuminate/support' => '^8.12|^9.0|^10.0|^11.0']),
            ],
            13,
            '8.5',
        );

        self::assertSame(PackageVerdict::BUMP, $verdict->status);
        self::assertStringContainsString('6 → 8', $verdict->note);
        self::assertSame('^8.5', $verdict->suggestedConstraint);
    }

    public function testLooseConstraintIsPinnedWhenTheInstalledMajorSupportsTheTarget(): void
    {
        $verdict = $this->compatibility->judge(
            new Dependency('spatie/laravel-permission', '*', '6.10.1', false),
            [
                self::version('8.5.0', ['php' => '^8.3', 'illuminate/support' => '^12.0|^13.0']),
                self::version('6.25.0', ['php' => '^8.0', 'illuminate/support' => '^8.12|^9.0|^10.0|^11.0|^12.0|^13.0']),
                self::version('6.10.1', ['php' => '^8.0', 'illuminate/support' => '^8.12|^9.0|^10.0|^11.0']),
            ],
            12,
            '8.5',
        );

        self::assertSame(PackageVerdict::OK, $verdict->status);
        self::assertSame('6.25.0', $verdict->bestVersion);
        self::assertSame('^6.0', $verdict->suggestedConstraint);
        self::assertSame('8.5.0', $verdict->latestCompatible);
    }

    public function testPhpRequirementIsRespected(): void
    {
        $verdict = $this->compatibility->judge(
            new Dependency('vendor/pkg', '^1.0', '1.0.0', false),
            [self::version('1.0.0', ['php' => '>=8.1 <8.4'])],
            13,
            '8.5',
        );

        self::assertSame(PackageVerdict::BLOCKED, $verdict->status);
    }

    public function testPreReleasesAreIgnored(): void
    {
        $verdict = $this->compatibility->judge(
            new Dependency('vendor/pkg', '^1.0', '1.0.0', false),
            [
                self::version('2.0.0-beta1', ['illuminate/support' => '^13.0']),
                self::version('1.0.0', ['illuminate/support' => '^10.0']),
            ],
            13,
            '8.5',
        );

        self::assertSame(PackageVerdict::BLOCKED, $verdict->status);
    }

    public function testAbandonedPackageIsReported(): void
    {
        $verdict = $this->compatibility->judge(
            new Dependency('old/pkg', '^1.0', '1.0.0', false),
            [['version' => '1.5.0', 'require' => ['php' => '>=7.0'], 'abandoned' => 'new/pkg']],
            13,
            '8.5',
        );

        self::assertSame(PackageVerdict::ABANDONED, $verdict->status);
        self::assertStringContainsString('new/pkg', $verdict->note);
        self::assertFalse($verdict->hasNoRelease(), 'abandoned, but it installs: no decision, no fork');
    }
    public function testRequiredBumpPicksTheSmallestMajorThatWorks(): void
    {
        $verdict = $this->compatibility->judge(
            new Dependency('livewire/livewire', '^2.10', '2.12.6', false),
            [
                self::version('4.4.0', ['php' => '^8.2', 'illuminate/support' => '^11.0|^12.0|^13.0']),
                self::version('3.6.4', ['php' => '^8.1', 'illuminate/support' => '^10.0|^11.0|^12.0']),
                self::version('3.0.0', ['php' => '^8.1', 'illuminate/support' => '^10.0|^11.0|^12.0']),
                self::version('2.12.6', ['php' => '^7.2.5|^8.0', 'illuminate/support' => '^7.0|^8.0|^9.0|^10.0']),
                // An ancient release with no illuminate/* requirement "supports" everything: never a candidate.
                self::version('1.5.0', ['php' => '>=5.4']),
            ],
            12,
            '8.2',
        );

        self::assertSame(PackageVerdict::BUMP, $verdict->status);
        self::assertSame('3.6.4', $verdict->bestVersion);
        self::assertSame('^3.6', $verdict->suggestedConstraint);
        self::assertSame('4.4.0', $verdict->latestCompatible);
    }

    public function testAPinnedMinorMovesWithinItsMajorAndZeroMajorsMove(): void
    {
        $debugbar = $this->compatibility->judge(
            new Dependency('barryvdh/laravel-debugbar', '3.5.*', '3.5.2', true),
            [
                self::version('v3.16.5', ['php' => '^8.0', 'illuminate/support' => '^9|^10|^11|^12']),
                self::version('v3.5.2', ['php' => '^7.2|^8.0', 'illuminate/support' => '^6|^7|^8']),
            ],
            10,
            '8.1',
        );
        self::assertSame(PackageVerdict::BUMP, $debugbar->status);
        self::assertSame('3.16.5', $debugbar->bestVersion);

        $zero = $this->compatibility->judge(
            new Dependency('dms/phpunit-arraysubset-asserts', '^0.2.1', '0.2.1', true),
            [
                self::version('v0.5.0', ['php' => '^7.3|^8.0', 'phpunit/phpunit' => '^9.0|^10.0']),
                self::version('v0.2.1', ['php' => '^7.3', 'phpunit/phpunit' => '^9.0']),
            ],
            10,
            '8.1',
        );
        self::assertSame('0.5.0', $zero->bestVersion);
    }

    public function testASuccessorIsADropInOnlyWithTheSameNamespaces(): void
    {
        self::assertTrue(PackageCompatibility::sameNamespaces(['Dingo\\Api\\'], ['Dingo\\Api\\']));
        self::assertTrue(PackageCompatibility::sameNamespaces(['Jose\\Component\\Signature\\Algorithm\\'], ['Jose\\Component\\']), 'a package merged into a larger one');
        self::assertFalse(PackageCompatibility::sameNamespaces(['Laragear\\WebAuthn\\'], ['Laravel\\Passkeys\\']));
        self::assertFalse(PackageCompatibility::sameNamespaces(['Acme\\Pay\\'], ['Acme\\Payments\\']), 'a prefix of the text, not of the namespace');
        self::assertFalse(PackageCompatibility::sameNamespaces(['Acme\\A\\', 'Acme\\B\\'], ['Acme\\A\\']));
        self::assertFalse(PackageCompatibility::sameNamespaces([], ['Acme\\']), 'not known');
        self::assertFalse(PackageCompatibility::sameNamespaces(['Acme\\'], []), 'not known');
    }

    public function testAdvisoriesOfTheLastWeeksAreToldFromOldOnes(): void
    {
        $versions = array_map(static fn (string $v) => self::version($v, ['php' => '^8.2']), ['v5.16.0', 'v5.15.0', 'v4.33.0', 'v4.23.0']);
        $at = static function (string $constraint, array $advisories, string $now = '2026-12-24 09:00:00', ?string $by = null, ?int $laravel = null) use ($versions) {
            $packages = [
                'acme/sheets' => $versions,
                'acme/actions' => [self::version('v5.12.7', ['acme/sheets' => '^4.23']), self::version('v5.0.0', ['acme/sheets' => '^4.0'])],
                'acme/moved' => [self::version('v3.0.0', ['acme/sheets' => '^4.0 || ^5.0']), self::version('v2.0.0', ['acme/sheets' => '^4.0'])],
                'acme/export' => [['name' => 'acme/export'] + self::version('v13.0.0', ['acme/sheets' => '^4.0 || ^5.0', 'acme/buttons' => '^13.0']), self::version('v12.0.0', ['acme/sheets' => '^4.0'])],
                'acme/buttons' => [self::version('v13.0.0', ['illuminate/console' => '^13']), self::version('v12.0.0', ['illuminate/console' => '^12'])],
                'acme/middle' => [self::version('v4.0.0', ['acme/sheets' => '^5.0', 'illuminate/support' => '^13']), self::version('v3.1.0', ['acme/sheets' => '^5.0', 'illuminate/support' => '^12']), self::version('v2.0.0', ['acme/sheets' => '^4.0', 'illuminate/support' => '^11 || ^12']), self::version('v1.0.0', ['illuminate/support' => '^12'])],
                'acme/older' => [self::version('v4.0.0', ['acme/sheets' => '^5.0', 'illuminate/support' => '^13']), self::version('v2.0.0', ['acme/sheets' => '^4.0', 'illuminate/support' => '^12']), self::version('v1.0.0', ['illuminate/support' => '^12'])],
                'acme/both' => [['name' => 'acme/both'] + self::version('v13.0.0', ['acme/sheets' => '^5.0', 'acme/buttons' => '^12.0 || ^13.0'])],
                'acme/self' => [['name' => 'acme/self'] + self::version('v13.0.0', ['acme/sheets' => '^5.0', 'acme/buttons' => 'self.version'])],
                'laravel/framework' => [self::version('v13.49.0', ['acme/sheets' => '^5.0']), self::version('v12.78.0', ['acme/sheets' => '^4.0'])],
            ];
            $http = new MockHttpClient(static function (string $method, string $url) use ($packages, $advisories) {
                preg_match('#p2/(.+)\.json#', $url, $m);

                return new \Symfony\Component\HttpClient\Response\MockResponse(json_encode(isset($m[1]) ? ['packages' => [$m[1] => $packages[$m[1]]]] : ['advisories' => ['acme/sheets' => $advisories]]));
            });

            return (new PackageCompatibility($http))->onlyRecentAdvisories('acme/sheets', $constraint, ['PKSA-new', 'PKSA-old'], $by, $laravel, new \DateTimeImmutable($now, new \DateTimeZone('UTC')));
        };
        $new = ['advisoryId' => 'PKSA-new', 'title' => 'DoS', 'link' => 'https://example.test/a', 'affectedVersions' => '>=3.4.0,<5.16.0', 'reportedAt' => '2026-12-23 06:37:16'];
        $old = ['advisoryId' => 'PKSA-old', 'title' => 'XXE', 'link' => null, 'affectedVersions' => '<5.0', 'reportedAt' => '2025-01-01 00:00:00'];

        $found = $at('^4.23', [$new]);
        self::assertSame(['PKSA-new'], array_keys($found['advisories'] ?? []));
        self::assertSame(1, $found['advisories']['PKSA-new']['days']);
        self::assertSame('5.16.0', $found['fixedIn']);
        self::assertNotNull($at('^4.23', [$new], '2027-01-22 09:00:00'), 'the thirtieth day');
        self::assertNull($at('^4.23', [$new], '2027-01-23 09:00:00'), 'no fix after a month: not one to wait for');
        self::assertNull($at('^4.23 || ^5.0', [$new]), 'a fixed release is there: something else is in the way');
        self::assertNull($at('^4.23', [$new, $old]), 'accepting the new one would not be enough');
        self::assertNotNull($at('^4.23', [$new], by: 'acme/actions', laravel: 12), 'its newest release still wants 4');
        self::assertNull($at('^4.23', [$new], by: 'acme/moved'), 'its newest release takes the fixed one');
        self::assertNull($at('^4.23', [$new], by: 'acme/moved', laravel: 12), 'and nothing keeps it from this Laravel');
        self::assertNotNull($at('^4.23', [$new], by: 'acme/export', laravel: 12), 'its newest release takes the fixed one, but only for Laravel 13');
        self::assertNull($at('^4.23', [$new], by: 'acme/middle', laravel: 12), 'not the newest, but a release for Laravel 12 takes the fixed one');
        self::assertNotNull($at('^4.23', [$new], by: 'acme/older', laravel: 12), 'the release without the package is from before it needed it');
        self::assertNull($at('^4.23', [$new], by: 'acme/both', laravel: 12), 'the sister package has a release for Laravel 12 too');
        self::assertNotNull($at('^4.23', [$new], by: 'acme/self', laravel: 12), 'the sister package of the same version is for Laravel 13');
        self::assertNull($at('^4.23', [$new], by: 'acme/actions', laravel: 13), 'the new Laravel wants the fixed major: accepting the old one leads nowhere');
    }
}
