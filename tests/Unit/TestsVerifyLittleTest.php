<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Upgrade\UpgradeRunner;
use PHPUnit\Framework\TestCase;

final class TestsVerifyLittleTest extends TestCase
{
    public function testASuiteThatMostlyFailsFromTheStartIsSaid(): void
    {
        self::assertNull(UpgradeRunner::testsVerifyLittle(4, ['a' => 'x', 'b' => 'x']), 'half still verify');
        self::assertNull(UpgradeRunner::testsVerifyLittle(0, []));
        $said = (string) UpgradeRunner::testsVerifyLittle(4, ['a' => 'Other', 'b' => "Access denied\n#1 trace", 'c' => 'Access denied']);
        self::assertStringContainsString('3 of 4 tests already fail', $said);
        self::assertStringContainsString('(2 test(s)): Access denied If they pass', $said);
    }

    public function testTheCommitSaysWhatVerifiedIt(): void
    {
        self::assertSame('tests and baseline', UpgradeRunner::verifiedWith(true, true));
        self::assertStringContainsString('tests were not run', UpgradeRunner::verifiedWith(false, true));
        self::assertStringContainsString('no baseline', UpgradeRunner::verifiedWith(true, false));
        self::assertStringContainsString('neither', UpgradeRunner::verifiedWith(false, false));
    }
}
