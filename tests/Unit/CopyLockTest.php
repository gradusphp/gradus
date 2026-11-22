<?php

declare(strict_types=1);

namespace LaravelUpgrader\Tests\Unit;

use LaravelUpgrader\Upgrade\CopyLock;
use LaravelUpgrader\Upgrade\UpgradeFailed;
use PHPUnit\Framework\TestCase;

final class CopyLockTest extends TestCase
{
    public function testASecondRunOnTheSameCopyIsRefusedUntilTheFirstEnds(): void
    {
        $dir = sys_get_temp_dir() . '/lu-lock-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $first = new CopyLock($dir);
        $first->acquire();
        try {
            (new CopyLock($dir))->acquire();
            self::fail('a second run must be refused');
        } catch (UpgradeFailed $e) {
            self::assertStringContainsString('Another laravel-upgrader run', $e->getMessage());
        }
        $first->release();
        (new CopyLock($dir))->acquire();
        exec('rm -rf ' . escapeshellarg($dir));
        self::assertTrue(true);
    }
}
