<?php

declare(strict_types=1);

namespace Lockstep\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Lockstep must itself run on a PHP that still gets security fixes. This test fails 90 days before the PHP that
 * composer.json requires reaches its end of life (data/versions.json, refreshed by data:sync): the reminder to raise
 * it in composer.json, bin/lockstep, bin/build-phar, the CI matrix and the docs.
 */
final class ToolPhpTest extends TestCase
{
    public function testTheRequiredPhpStillGetsSecurityFixes(): void
    {
        $root = dirname(__DIR__, 2);
        $composer = json_decode((string) file_get_contents("{$root}/composer.json"), true);
        self::assertMatchesRegularExpression('/^\^(\d+\.\d+)$/', $composer['require']['php']);
        $minimum = substr($composer['require']['php'], 1);

        $versions = json_decode((string) file_get_contents("{$root}/data/versions.json"), true);
        $until = new \DateTimeImmutable($versions['php'][$minimum]['security_until']);
        self::assertGreaterThan(
            new \DateTimeImmutable('+90 days'),
            $until,
            "PHP {$minimum}, which Lockstep requires, gets security fixes only until {$until->format('Y-m-d')}: raise the requirement.",
        );
        self::assertStringContainsString('PHP_VERSION_ID < ' . str_replace('.', '0', $minimum) . '00', (string) file_get_contents("{$root}/bin/lockstep"));
    }
}
