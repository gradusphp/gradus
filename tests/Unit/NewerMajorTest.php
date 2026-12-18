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
}
