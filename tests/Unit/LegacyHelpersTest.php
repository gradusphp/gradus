<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Upgrade\LegacyHelpers;
use PHPUnit\Framework\TestCase;

final class LegacyHelpersTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/gradus-helpers-' . bin2hex(random_bytes(4));
        mkdir("{$this->dir}/app", 0777, true);
        mkdir("{$this->dir}/resources/views", 0777, true);
        mkdir("{$this->dir}/vendor/laravel/helpers/src", 0777, true);
        file_put_contents("{$this->dir}/vendor/laravel/helpers/src/helpers.php", "<?php\nif (! function_exists('array_get')) {\n    function array_get(\$a, \$k)\n    {\n    }\n}\nif (1) {\n    function str_slug(\$t)\n    {\n    }\n    function str_limit(\$t)\n    {\n    }\n}\n");
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testHelpersThatAnotherPackageBroughtAreFound(): void
    {
        file_put_contents("{$this->dir}/app/Toc.php", "<?php\nnamespace App;\n// str_limit('x')\nclass Toc { function a(\$p) { \$this->str_limit(1); return array_get(\$p, 0); } }\n");
        file_put_contents("{$this->dir}/resources/views/a.blade.php", '{{ str_slug($title) }}');
        $locked = ['laravel/helpers' => '1.7.0'];

        self::assertSame(['array_get', 'str_slug'], LegacyHelpers::neededBy($this->dir, [], $locked));
        self::assertSame([], LegacyHelpers::neededBy($this->dir, ['require' => ['laravel/helpers' => '^1.0']], $locked), 'required already');
        self::assertSame([], LegacyHelpers::neededBy($this->dir, [], []), 'not installed');
    }

    public function testAnAppWithItsOwnHelperNeedsNothing(): void
    {
        file_put_contents("{$this->dir}/app/helpers.php", "<?php\nfunction array_get(\$a, \$k) { return \$a[\$k]; }\necho array_get([1], 0);\n");

        self::assertSame([], LegacyHelpers::neededBy($this->dir, [], ['laravel/helpers' => '1.7.0']));
    }
}
