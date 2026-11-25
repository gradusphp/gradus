<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Upgrade\UpgradeRunner;
use PHPUnit\Framework\TestCase;

final class DevelopmentVersionTest extends TestCase
{
    public function testABranchIsNoRelease(): void
    {
        // Composer 2.9 picked 8.x-dev for BookStack (minimum-stability dev) when every 8.x release was blocked.
        foreach (['8.x-dev', 'dev-main', '2.1.x-dev', 'dev-feature/x'] as $branch) {
            self::assertTrue(UpgradeRunner::isDevelopment($branch), $branch);
        }
        foreach (['8.83.29', '12.0.0', '1.0.0-beta1', '3.0.0-RC2'] as $release) {
            self::assertFalse(UpgradeRunner::isDevelopment($release), $release);
        }
    }
}
