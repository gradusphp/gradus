<?php

declare(strict_types=1);

namespace LaravelUpgrader\Tests\Unit;

use LaravelUpgrader\Upgrade\UpgradeNotes;
use PHPUnit\Framework\TestCase;

final class UpgradeNotesTest extends TestCase
{
    private const PASSPORT = <<<'MD'
        # Upgrade Guide

        ## General Notes

        Read the changelog.

        ## Upgrading To 12.0 From 11.x

        ### Migration Changes

        Passport 12.0 no longer loads its migrations: publish them. Passport::ignoreMigrations() was removed.

        ## Upgrading To 11.0 From 10.x

        ### Minimum PHP Version

        PHP 8.0.

        ## Upgrading To 10.0 From 9.x

        ### Old Static Personal Client Methods Removed

        Removed.
        MD;

    public function testOnlyTheMajorsTheStepCrossedAreKept(): void
    {
        $text = UpgradeNotes::sections(self::PASSPORT, 10, 12);

        self::assertStringContainsString('ignoreMigrations() was removed', $text);
        self::assertStringContainsString('Minimum PHP Version', $text);
        self::assertStringNotContainsString('Old Static Personal Client', $text);
        self::assertStringNotContainsString('General Notes', $text);
    }

    public function testChangelogStyleHeadings(): void
    {
        $md = "# Changelog\n\n## [v8.0.0] - 2026-01-01\n\n- Breaking: foo\n\n## [v7.2.0] - 2025-01-01\n\n- bar\n\n## 6.x\n\n- old";

        self::assertSame("## [v8.0.0] - 2026-01-01\n\n- Breaking: foo\n\n## [v7.2.0] - 2025-01-01\n\n- bar", UpgradeNotes::sections($md, 6, 8));
    }

    public function testNotesAreReadFromThePackagesThatMovedAMajor(): void
    {
        $dir = sys_get_temp_dir() . '/lu-notes-' . bin2hex(random_bytes(4));
        mkdir("{$dir}/vendor/laravel/passport", 0777, true);
        file_put_contents("{$dir}/vendor/laravel/passport/UPGRADE.md", self::PASSPORT);

        $notes = UpgradeNotes::between($dir, ['laravel/passport' => '10.4.1', 'other/pkg' => '1.0.0'], ['laravel/passport' => '12.4.2', 'other/pkg' => '1.2.0']);
        exec('rm -rf ' . escapeshellarg($dir));

        self::assertStringContainsString('### laravel/passport 10.4.1 → 12.4.2', $notes);
        self::assertStringContainsString('ignoreMigrations() was removed', $notes);
        self::assertSame('', UpgradeNotes::between('/nonexistent', ['a/b' => '1.0.0'], ['a/b' => '2.0.0']));
    }
}
