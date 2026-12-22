<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Audit\UpgradeStep;
use Gradus\Upgrade\Rule\LogoutOtherDevicesRule;
use Gradus\Upgrade\Rule\PhpFiles;
use Gradus\Upgrade\StepContext;
use PHPUnit\Framework\TestCase;

final class LogoutOtherDevicesRuleTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/gradus-devices-' . bin2hex(random_bytes(4));
        mkdir("{$this->dir}/app", 0777, true);
        mkdir("{$this->dir}/bootstrap/cache", 0777, true);
        mkdir("{$this->dir}/vendor/laravel/framework/src/Illuminate/Auth", 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testTheSessionForgetsTheOldFingerprint(): void
    {
        $before = "<?php\nclass Login {\n    function authenticated(\$r) {\n        Auth::logoutOtherDevices(\$r->password);\n        Auth::guard('admin')->logoutOtherDevices(\$r->password);\n        \$this->logoutOtherDevices(1);\n        Phones::logoutOtherDevices(1);\n    }\n}\n";
        file_put_contents("{$this->dir}/app/Login.php", $before);
        $guard = "{$this->dir}/vendor/laravel/framework/src/Illuminate/Auth/SessionGuard.php";
        $step = new StepContext(new UpgradeStep(UpgradeStep::LARAVEL, '10', '12', ''), [11, 12], '8.2', '8.2');

        file_put_contents($guard, '<?php // signing in writes nothing');
        self::assertSame([], (new LogoutOtherDevicesRule())->apply($this->dir, $step)->changedFiles);

        file_put_contents($guard, "<?php \$this->session->put('password_hash_'.\$this->name, 1);");
        self::assertSame(['app/Login.php'], (new LogoutOtherDevicesRule())->apply($this->dir, $step)->changedFiles);
        $after = (string) file_get_contents("{$this->dir}/app/Login.php");
        self::assertStringContainsString("Auth::logoutOtherDevices(\$r->password);\n        session()->forget('password_hash_' . \\Illuminate\\Support\\Facades\\Auth::getDefaultDriver());", $after);
        self::assertStringContainsString("Auth::guard('admin')->logoutOtherDevices(\$r->password);\n        session()->forget('password_hash_' . 'admin');", $after);
        self::assertSame(2, substr_count($after, 'forget('));
        self::assertSame([], (new LogoutOtherDevicesRule())->apply($this->dir, $step)->changedFiles, 'once');
    }

    /** Written by Laravel at every composer update, for the packages installed: a rename there broke the app's start. */
    public function testLaravelsOwnCacheIsNotTheAppsCode(): void
    {
        file_put_contents("{$this->dir}/bootstrap/app.php", '<?php');
        file_put_contents("{$this->dir}/bootstrap/cache/packages.php", '<?php');

        $files = PhpFiles::in($this->dir, ['bootstrap']);
        self::assertSame(['bootstrap/app.php'], array_keys(is_array($files) ? $files : iterator_to_array($files)));
    }
}
