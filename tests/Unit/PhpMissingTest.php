<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Upgrade\PhpBinaries;
use Gradus\Upgrade\PhpMissing;
use Gradus\Upgrade\Shell;
use PHPUnit\Framework\TestCase;

final class PhpMissingTest extends TestCase
{
    public function testAMissingPhpSaysWhichVersionToInstall(): void
    {
        try {
            (new PhpBinaries(new Shell()))->for('5.4');
            self::fail('no PHP 5.4 here');
        } catch (PhpMissing $e) {
            self::assertSame(['5.4'], $e->versions);
            self::assertStringContainsString('php:install 5.4', $e->getMessage());
        }
    }
}
