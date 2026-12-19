<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Upgrade\UpgradeRunner;
use PHPUnit\Framework\TestCase;

final class NewerMajorTest extends TestCase
{
    public function testBelowOneTheMinorIsTheMajor(): void
    {
        $m = new \ReflectionMethod(UpgradeRunner::class, 'newerMajor');

        self::assertSame('^0.5', $m->invoke(null, '^0.4', 'v0.5.0'), 'vectorface/whip 0.4 → 0.5 is a major in semver');
        self::assertNull($m->invoke(null, '^0.4', 'v0.4.9'));
        self::assertSame('^3.0', $m->invoke(null, '^2.0', 'v3.1.0'));
        self::assertNull($m->invoke(null, '^2.0', 'v2.9.0'));
        self::assertSame('^1.0', $m->invoke(null, '^0.9', '1.2.0'));
        self::assertSame('^7.4', $m->invoke(null, '~7.4.1', '7.19.0'), 'held on one minor');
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
}
