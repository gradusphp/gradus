<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Audit\UpgradeStep;
use Gradus\Upgrade\RectorRunner;
use Gradus\Upgrade\Rule\DomCrawlerBooleanAttributesRule;
use Gradus\Upgrade\Rule\FlysystemThreeRule;
use Gradus\Upgrade\Rule\TranslationLoadPathsRule;
use Gradus\Upgrade\StepContext;
use PHPUnit\Framework\TestCase;

/** Rules first written as rule proposals by an agent (BookStack, Laravel 8 → 13), checked against the libraries. */
final class AgentFoundRulesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/gradus-found-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testTheAdapterComesFromTheDiskAndNotFromItsDriver(): void
    {
        $this->file('app/Backup.php', <<<'PHP'
            <?php
            namespace App;

            use League\Flysystem\Adapter\Local;

            class Backup {
                public function f($disk, $name) {
                    $adapter = $disk->getDriver()->getAdapter();
                    if ($adapter instanceof Local) {
                        return $disk->getDriver()->getAdapter()->getPathPrefix() . $name;
                    }
                    return Storage::disk('s3')->getDriver()->getAdapter()->getClient();
                }
            }
            PHP);

        (new FlysystemThreeRule())->apply($this->dir, self::step(8, 9));

        $code = $this->read('app/Backup.php');
        self::assertStringContainsString("use League\\Flysystem\\Local\\LocalFilesystemAdapter as Local;", $code);
        self::assertStringContainsString('$adapter = $disk->getAdapter();', $code);
        self::assertStringContainsString("return \$disk->path('') . \$name;", $code);
        self::assertStringContainsString("return Storage::disk('s3')->getClient();", $code);
        self::assertSame([], (new FlysystemThreeRule())->apply($this->dir, self::step(8, 9))->changedFiles, 'idempotent');
    }

    private function file(string $relative, string $code): void
    {
        @mkdir(dirname("{$this->dir}/{$relative}"), 0777, true);
        file_put_contents("{$this->dir}/{$relative}", $code);
    }

    private function read(string $relative): string
    {
        return (string) file_get_contents("{$this->dir}/{$relative}");
    }

    private static function step(int $from, int $to, array $before = [], array $after = []): StepContext
    {
        return new StepContext(new UpgradeStep(UpgradeStep::LARAVEL, (string) $from, (string) $to, ''), range($from + 1, $to), '8.1', '8.2', $before, $after);
    }

    public function testFlysystem3DiskMethodsAndUtil(): void
    {
        $this->file('app/Uploads/ImageService.php', <<<'PHP'
            <?php
            namespace App\Uploads;

            use Illuminate\Contracts\Filesystem\Filesystem as Storage;
            use Illuminate\Filesystem\FilesystemAdapter;
            use Illuminate\Http\UploadedFile;
            use League\Flysystem\Util;

            class ImageService
            {
                public function __construct(protected FilesystemAdapter $files) {}

                protected function getStorageDisk(): Storage { return app('filesystem')->disk('x'); }

                public function check(string $path, UploadedFile $upload)
                {
                    /** @var FilesystemAdapter $disk */
                    $disk = $this->getStorageDisk();
                    $path = Util::normalizePath(str_replace('uploads/', '', $path));
                    $a = $disk->getMimetype($path);
                    $b = \Storage::disk('s3')->getTimestamp($path);
                    $c = \Illuminate\Support\Facades\Storage::getSize($path);
                    $d = $this->getStorageDisk()->getSize($path);
                    $e = $this->files->getMimetype($path);
                    $f = $upload->getSize() . $upload->getMimeType();
                    $g = $unknown->getMimetype($path);
                    $h = now()->getTimestamp();

                    return [$a, $b, $c, $d, $e, $f, $g];
                }

                public function guarded(string $path)
                {
                    try {
                        return Util::normalizePath($path);
                    } catch (\LogicException $e) {
                        return null;
                    }
                }
            }
            PHP);

        $outcome = (new FlysystemThreeRule())->apply($this->dir, self::step(8, 9));

        $code = $this->read('app/Uploads/ImageService.php');
        self::assertSame(['app/Uploads/ImageService.php'], $outcome->changedFiles);
        self::assertStringContainsString("\$path = (new \\League\\Flysystem\\WhitespacePathNormalizer())->normalizePath(str_replace('uploads/', '', \$path));", $code);
        self::assertStringContainsString('$a = $disk->mimeType($path);', $code, '@var names the disk');
        self::assertStringContainsString("\\Storage::disk('s3')->lastModified(\$path);", $code);
        self::assertStringContainsString('\Illuminate\Support\Facades\Storage::size($path);', $code);
        self::assertStringContainsString('$this->getStorageDisk()->size($path);', $code, 'the method returns a filesystem');
        self::assertStringContainsString('$this->files->mimeType($path);', $code, 'a promoted property typed as a filesystem');
        self::assertStringContainsString('$upload->getSize() . $upload->getMimeType();', $code, 'uploaded files are left alone');
        self::assertStringContainsString('$unknown->getMimetype($path);', $code);
        self::assertStringContainsString("return Util::normalizePath(\$path);\n", $code, 'caught as LogicException: listed');
        self::assertStringContainsString('use League\Flysystem\Util;', $code, 'still used');
        $notes = implode("\n", $outcome->notes);
        self::assertStringContainsString('catch of LogicException', $notes);
        self::assertStringContainsString('1 getMimetype() call(s) on an object Gradus could not tie', $notes);
        exec('php -l ' . escapeshellarg("{$this->dir}/app/Uploads/ImageService.php"), $lint, $status);
        self::assertSame(0, $status, implode("\n", $lint));
        self::assertSame([], (new FlysystemThreeRule())->apply($this->dir, self::step(8, 9))->changedFiles, 'idempotent');
    }

    public function testFlysystemUtilImportGoesWhenUnused(): void
    {
        $this->file('app/Paths.php', "<?php\nnamespace App;\n\nuse League\\Flysystem\\Util;\n\nclass Paths { public function f(\$p) { return Util::normalizePath(\$p); } }\n");

        (new FlysystemThreeRule())->apply($this->dir, self::step(8, 9));

        self::assertSame("<?php\nnamespace App;\n\n\nclass Paths { public function f(\$p) { return (new \\League\\Flysystem\\WhitespacePathNormalizer())->normalizePath(\$p); } }\n", $this->read('app/Paths.php'));
    }

    public function testTranslationLoaderGetsLoadPaths(): void
    {
        $this->file('app/Translation/FileLoader.php', <<<'PHP'
            <?php
            namespace App\Translation;

            use Illuminate\Translation\FileLoader as BaseLoader;

            class FileLoader extends BaseLoader
            {
                public function load($locale, $group, $namespace = null)
                {
                    $base = $this->loadPath($this->path, $locale, $group);
                    $theme = $this->loadPath(theme_path('lang'), $locale, $group);
                    $old = parent::loadPath("$this->path/old", $locale, $group);
                    $file = "{$this->path}/{$locale}.json" . $this->path;

                    return array_merge($base, $theme, $old);
                }
            }
            PHP);
        $this->file('app/Translation/OwnLoader.php', "<?php\nnamespace App\\Translation;\n\nclass OwnLoader extends \\Illuminate\\Translation\\FileLoader\n{\n    public function __construct(\$files, \$p) { \$this->path = \$p; }\n    public function load(\$l, \$g, \$n = null) { return \$this->loadPath(\$this->path, \$l, \$g); }\n}\n");

        $rule = new TranslationLoadPathsRule();
        self::assertFalse($rule->appliesTo(self::step(8, 9)));
        $outcome = $rule->apply($this->dir, self::step(9, 10));

        self::assertSame(['app/Translation/FileLoader.php'], $outcome->changedFiles);
        $code = $this->read('app/Translation/FileLoader.php');
        self::assertStringContainsString('$base = $this->loadPaths($this->paths, $locale, $group);', $code);
        self::assertStringContainsString("\$theme = \$this->loadPaths([theme_path('lang')], \$locale, \$group);", $code);
        self::assertStringContainsString('$old = parent::loadPaths(["{$this->paths[0]}/old"], $locale, $group);', $code);
        self::assertStringContainsString('$file = "{$this->paths[0]}/{$locale}.json" . $this->paths[0];', $code);
        self::assertStringContainsString('keeps its own loadPath()/$path', implode("\n", $outcome->notes), 'a loader that sets $this->path itself is listed');
        exec('php -l ' . escapeshellarg("{$this->dir}/app/Translation/FileLoader.php"), $lint, $status);
        self::assertSame(0, $status, implode("\n", $lint));
    }

    public function testDomCrawlerBooleanAttributeSelectorsInTests(): void
    {
        $this->file('tests/PageTest.php', <<<'PHP'
            <?php
            class PageTest {
                function t() {
                    $this->assertElementExists('li input[type=checkbox][checked=checked]');
                    $this->assertElementExists("option[selected=\"selected\"]");
                    $this->assertElementExists("input[disabled='disabled'][value=checked]");
                    $this->assertElementExists('input[checked=other]');
                }
            }
            PHP);
        $this->file('app/View.php', "<?php\n\$s = 'input[checked=checked]';\n");
        $rule = new DomCrawlerBooleanAttributesRule();
        $step = self::step(10, 11, ['symfony/dom-crawler' => 'v5.4.0'], ['symfony/dom-crawler' => 'v7.4.2']);

        self::assertFalse($rule->appliesTo(self::step(10, 11, ['symfony/dom-crawler' => 'v6.4.0'], ['symfony/dom-crawler' => 'v7.4.2'])));
        self::assertTrue($rule->appliesTo($step));
        self::assertSame(['tests/PageTest.php'], $rule->apply($this->dir, $step)->changedFiles);
        $code = $this->read('tests/PageTest.php');
        self::assertStringContainsString("'li input[type=checkbox][checked]'", $code);
        self::assertStringContainsString('"option[selected]"', $code);
        self::assertStringContainsString("\"input[disabled][value=checked]\"", $code);
        self::assertStringContainsString("'input[checked=other]'", $code);
    }

    public function testDompdfFacadeMovesWithItsMajor(): void
    {
        $this->file('app/Tools/PdfGenerator.php', "<?php\nnamespace App\\Tools;\n\nuse Barryvdh\\DomPDF\\Facade as DomPDF;\n\nclass PdfGenerator { function f(\$h) { return DomPDF::loadHTML(\$h); } }\n");
        $this->file('app/Tools/Other.php', "<?php\nnamespace App\\Tools;\n\nuse Barryvdh\\DomPDF\\Facade;\n\nclass Other { function f(\$h) { return Facade::loadHTML(\$h); } }\n");
        $this->file('config/app.php', "<?php\nreturn ['aliases' => ['PDF' => Barryvdh\\DomPDF\\Facade::class, 'Pdf2' => 'Barryvdh\\DomPDF\\Facade\\Pdf', 'S' => \"Barryvdh\\\\DomPDF\\\\Facade\"]];\n");
        $rule = new \Gradus\Upgrade\Rule\PackageNamespaceRule();
        $step = self::step(8, 12, ['barryvdh/laravel-dompdf' => 'v0.9.0'], ['barryvdh/laravel-dompdf' => 'v3.1.2']);

        self::assertEqualsCanonicalizing(['app/Tools/PdfGenerator.php', 'app/Tools/Other.php', 'config/app.php'], $rule->apply($this->dir, $step)->changedFiles);
        self::assertStringContainsString('use Barryvdh\DomPDF\Facade\Pdf as DomPDF;', $this->read('app/Tools/PdfGenerator.php'));
        self::assertStringContainsString("use Barryvdh\\DomPDF\\Facade\\Pdf as Facade;\n\nclass Other { function f(\$h) { return Facade::loadHTML(\$h); } }", $this->read('app/Tools/Other.php'));
        self::assertSame("<?php\nreturn ['aliases' => ['PDF' => Barryvdh\\DomPDF\\Facade\\Pdf::class, 'Pdf2' => 'Barryvdh\\DomPDF\\Facade\\Pdf', 'S' => \"Barryvdh\\\\DomPDF\\\\Facade\\\\Pdf\"]];\n", $this->read('config/app.php'));
        self::assertSame([], $rule->apply($this->dir, $step)->changedFiles, 'idempotent');
        self::assertSame([], array_column((new RectorRunner())->packageRulesFor(['barryvdh/laravel-dompdf' => 'v0.9.0'], ['barryvdh/laravel-dompdf' => 'v3.1.2'], true), 'rename_class'), 'not Rector: it leaves the old import behind');
    }

    public function testClassesThatMovedWithTheirPackageKeepTheirShortName(): void
    {
        $this->file('app/Http/Middleware/Can.php', "<?php\nuse Livewire\\ImplicitRouteBinding;\n\nreturn new ImplicitRouteBinding(app());\n");
        $this->file('app/Http/Controllers/ImagesController.php', "<?php\nuse League\\Glide\\Responses\\LaravelResponseFactory;\n\nreturn new LaravelResponseFactory(\$request);\n");
        $rule = new \Gradus\Upgrade\Rule\PackageNamespaceRule();
        $step = self::step(8, 12, ['livewire/livewire' => 'v2.12.8', 'league/glide-symfony' => '1.1.1'], ['livewire/livewire' => 'v3.6.0', 'league/glide-symfony' => 'v2.2.0']);

        self::assertCount(2, $rule->apply($this->dir, $step)->changedFiles);
        self::assertSame("<?php\nuse Livewire\\Drawer\\ImplicitRouteBinding;\n\nreturn new ImplicitRouteBinding(app());\n", $this->read('app/Http/Middleware/Can.php'));
        self::assertSame("<?php\nuse League\\Glide\\Responses\\SymfonyResponseFactory as LaravelResponseFactory;\n\nreturn new LaravelResponseFactory(\$request);\n", $this->read('app/Http/Controllers/ImagesController.php'));
        self::assertSame([], $rule->apply($this->dir, $step)->changedFiles, 'idempotent');
    }
}
