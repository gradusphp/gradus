<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Upgrade\FilamentUpgrade;
use PHPUnit\Framework\TestCase;

final class FilamentUpgradeTest extends TestCase
{
    public function testTheMajorsCrossedGiveTheRulesToRun(): void
    {
        $at = static fn (string $from, string $to) => FilamentUpgrade::majorsFor(['filament/support' => $from], ['filament/support' => $to]);

        self::assertSame([4, 5], $at('v3.3.34', 'v5.12.7'));
        self::assertSame([5], $at('v4.1.0', 'v5.12.7'));
        self::assertSame([], $at('v5.0.0', 'v5.12.7'));
        self::assertSame([3, 4, 5], $at('v2.17.0', 'v5.12.7'));
        self::assertSame([], $at('v1.9.0', 'v2.17.0'));
        self::assertSame([], FilamentUpgrade::majorsFor([], ['filament/support' => 'v5.0.0']));
    }

    public function testOnlyFilesThatNameFilamentAreGivenToItsRules(): void
    {
        $dir = sys_get_temp_dir() . '/gradus-filament-' . bin2hex(random_bytes(4));
        mkdir("{$dir}/app/Filament", 0777, true);
        file_put_contents("{$dir}/app/Filament/PostResource.php", "<?php\nuse Filament\\Forms\\Form;\n");
        file_put_contents("{$dir}/app/User.php", "<?php\nclass User {}\n");

        self::assertSame(['app/Filament/PostResource.php'], FilamentUpgrade::files($dir));
        exec('rm -rf ' . escapeshellarg($dir));
    }

    public function testEachMajorHasItsPinnedRules(): void
    {
        foreach (FilamentUpgrade::MAJORS as $major) {
            $lock = json_decode((string) file_get_contents(dirname(__DIR__, 2) . "/data/filament-upgrade/v{$major}/composer.lock"), true);
            $versions = array_column($lock['packages'], 'version', 'name');
            self::assertStringStartsWith("v{$major}.", $versions['filament/upgrade']);
        }
    }
}
