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

    public function testAPhpThatWarnsAtStartupIsStillFound(): void
    {
        $php = sys_get_temp_dir() . '/gradus-php-' . bin2hex(random_bytes(4));
        file_put_contents($php, "#!/bin/sh\necho \"Warning: PHP Startup: Unable to load dynamic library 'gone.so'\"\necho '@@8.2'\n");
        chmod($php, 0755);

        self::assertSame($php, (new PhpBinaries(new Shell(), ['8.2' => $php]))->for('8.2'));
        unlink($php);
    }
}
