<?php

declare(strict_types=1);

namespace Lockstep\Tests\Unit;

use Lockstep\Upgrade\CopyLock;
use Lockstep\Upgrade\UpgradeFailed;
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
            self::assertStringContainsString('Another lockstep run', $e->getMessage());
        }
        $first->release();
        (new CopyLock($dir))->acquire();
        exec('rm -rf ' . escapeshellarg($dir));
        self::assertTrue(true);
    }
}
