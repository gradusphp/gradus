<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Upgrade\Breakage;
use Gradus\Upgrade\ClassLoading;
use PHPUnit\Framework\TestCase;

final class ClassLoadingTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/lu-classes-' . bin2hex(random_bytes(4));
        mkdir("{$this->dir}/vendor", 0777, true);
        mkdir("{$this->dir}/app/Http", 0777, true);
        file_put_contents("{$this->dir}/composer.json", '{"autoload": {"psr-4": {"App\\\\": "app/"}}}');
        file_put_contents("{$this->dir}/vendor/autoload.php", '<?php class Component { public function getId() {} } spl_autoload_register(function ($c) { $f = __DIR__ . "/../app/" . str_replace("\\\\", "/", substr($c, 4)) . ".php"; if (is_file($f)) require $f; });');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testEveryClassThatDoesNotLoadIsFoundAndTheOthersAfterItToo(): void
    {
        $class = fn (string $name, string $code) => file_put_contents("{$this->dir}/app/{$name}.php", "<?php\nnamespace App" . (str_contains($name, '/') ? '\\Http' : '') . ";\n{$code}\n");
        $class('A', 'class A extends \Component { public function getId($favorite) {} }');
        $class('B', 'class B extends \Gone {}');
        $class('C', 'class C extends \Component {}');
        $class('Http/D', 'final class D extends \Component { public function getId($x) {} }');
        $class('helpers', 'exit("never run");');
        mkdir("{$this->dir}/app/fork");
        file_put_contents("{$this->dir}/app/fork/Own.php", "<?php\nnamespace Acme\\Fork;\nclass Own extends \\Gone {}\n");

        $failures = (array) ClassLoading::failures($this->dir, PHP_BINARY);

        self::assertSame(['app/A.php', 'app/B.php', 'app/Http/D.php'], array_keys($failures));
        self::assertStringContainsString('must be compatible with Component::getId()', $failures['app/A.php']);
        self::assertSame('Class "Gone" not found', $failures['app/B.php']);
        self::assertSame(['class:app/A.php', 'class:app/B.php', 'class:app/Http/D.php'], (new Breakage(classes: $failures))->keys());
        self::assertStringStartsWith('A class no longer loads: Declaration of App', (new Breakage(classes: ['app/A.php' => $failures['app/A.php']]))->causes()[0]['cause']);

        file_put_contents("{$this->dir}/vendor/autoload.php", '<?php exit(1);');
        self::assertNull(ClassLoading::failures($this->dir, PHP_BINARY), 'not checked is not the same as fine');
    }

    public function testTestClassesAreToldFromTheAppsOwn(): void
    {
        foreach (['tests/DuskTestCase.php', 'packages/acme/cloudder/tests/CloudderTest.php', 'Modules/Blog/Tests/Unit/PostTest.php'] as $test) {
            self::assertTrue(ClassLoading::isTest($test), $test);
        }
        foreach (['app/Http/Controllers/Tests/ExamController.php', 'app/Tests/Exam.php', 'src/Contests/Prize.php', 'packages/acme/x/src/A.php'] as $own) {
            self::assertFalse(ClassLoading::isTest($own), $own);
        }
    }
}
