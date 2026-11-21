<?php

declare(strict_types=1);

namespace LaravelUpgrader\Tests\Unit;

use LaravelUpgrader\Audit\SecureReleaseChecker;
use PHPUnit\Framework\TestCase;

final class SecureReleaseCheckerTest extends TestCase
{
    public function testMajorIsInsecureOnlyWhenEveryStableReleaseIsAffected(): void
    {
        $versions = ['v13.40.0', 'v13.39.0', 'v12.73.0', 'v12.70.0', 'v11.57.1', 'v11.0.0', 'v10.50.4', 'v10.48.0', 'v11.58.0-beta1'];
        // Real ranges, trimmed: the latest 11.x and 10.x are still affected, 12.73 and 13.40 are not.
        $affected = ['>=13.0.0,<13.40.0|<12.71.0', '<10.50.4|>=11.0.0,<11.56.1|>=12.0.0,<12.68.0', '>=10.50.0,<10.51.0|>=11.0.0,<11.58.0'];

        self::assertSame([10, 11], SecureReleaseChecker::insecureMajors([10, 11, 12, 13], $versions, $affected));
    }

    public function testUnknownMajorIsNotReported(): void
    {
        self::assertSame([], SecureReleaseChecker::insecureMajors([14], ['v13.0.0'], ['<13.1.0']));
    }
}
