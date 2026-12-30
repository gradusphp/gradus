<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Baseline\FormLogin;
use Gradus\Baseline\LoginConfig;
use Gradus\Project\PackageUsages;
use Gradus\Project\PublicFolder;
use Gradus\Setup\FrontEndBuild;
use Gradus\Setup\InstalledMarkers;
use Gradus\Setup\LockPhp;
use Gradus\Setup\WorkingCopy;
use Gradus\Upgrade\Shell;
use Gradus\Upgrade\Decision\DecisionCatalog;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class SetupHintsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/lu-hints-' . bin2hex(random_bytes(4));
        mkdir("{$this->dir}/resources/views", 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testFindsTheFolderTheWebServerPointsAt(): void
    {
        self::assertSame('public', PublicFolder::of($this->dir));
        mkdir("{$this->dir}/html");
        file_put_contents("{$this->dir}/html/index.php", "<?php \$app = require __DIR__ . '/../bootstrap/app.php';");
        self::assertSame('html', PublicFolder::of($this->dir));
        file_put_contents("{$this->dir}/index.php", '<?php');
        self::assertSame('', PublicFolder::of($this->dir));
    }

    public function testFilesThatDifferOnlyByCaseLeaveTheCopyClean(): void
    {
        $git = 'cd ' . escapeshellarg($this->dir) . ' && ';
        exec($git . 'git init -q -b main && echo one > README.md && git add README.md && blob=$(echo two | git hash-object -w --stdin) && git -c core.ignorecase=false update-index --add --cacheinfo 100644,$blob,readme.md && git -c user.name=t -c user.email=t@example.invalid commit -qm x 2>&1', $out, $code);
        self::assertSame(0, $code, implode("\n", $out));

        $copy = (new WorkingCopy(new Shell()))->create($this->dir, "{$this->dir}-copy");
        exec('cd ' . escapeshellarg($copy) . ' && git status --porcelain', $status);
        exec('rm -rf ' . escapeshellarg("{$this->dir}-copy"));

        self::assertSame([], $status);
    }

    public function testTheInstallersMarkerIsCopied(): void
    {
        mkdir("{$this->dir}/storage");
        file_put_contents("{$this->dir}/storage/install.lock", '');
        mkdir("{$this->dir}/copy/.git/info", 0777, true);

        self::assertSame(['storage/install.lock'], InstalledMarkers::copy($this->dir, "{$this->dir}/copy"));
        self::assertFileExists("{$this->dir}/copy/storage/install.lock");
        self::assertStringContainsString('/storage/install.lock', (string) file_get_contents("{$this->dir}/copy/.git/info/exclude"));
    }

    public function testSaysWhichPhpTheLockInstallsOn(): void
    {
        file_put_contents("{$this->dir}/composer.lock", (string) json_encode(['packages' => [['name' => 'a/a', 'require' => ['php' => '^7.4 || ^8.0.2']]],
            'packages-dev' => [['name' => 'b/b', 'require' => ['php' => '>=7.1 <8.2']]]]));

        self::assertSame(['7.4', '8.0', '8.1'], LockPhp::accepted($this->dir));
        self::assertNull(LockPhp::hint($this->dir, '8.1'));
        self::assertStringContainsString('only on PHP 7.4, 8.0, 8.1', (string) LockPhp::hint($this->dir, '8.3'));
    }

    public function testAFrontEndThatWasNeverBuiltIsNamed(): void
    {
        file_put_contents("{$this->dir}/vite.config.js", '');
        self::assertNull(FrontEndBuild::missing($this->dir), 'no view loads it');

        file_put_contents("{$this->dir}/resources/views/app.blade.php", "<head>@vite(['resources/css/app.css', 'resources/js/app.js'])</head>");
        self::assertStringContainsString('npm run build', (string) FrontEndBuild::missing($this->dir));

        mkdir("{$this->dir}/public/build", 0777, true);
        file_put_contents("{$this->dir}/public/build/manifest.json", '{}');
        self::assertNull(FrontEndBuild::missing($this->dir));
    }

    public function testAPackageThatListsItsClassesByFileIsUsed(): void
    {
        $vendor = "{$this->dir}/vendor/acme/parser";
        mkdir("{$vendor}/lib", 0777, true);
        mkdir("{$this->dir}/app");
        file_put_contents("{$vendor}/composer.json", (string) json_encode(['autoload' => ['files' => ['Parser.php'], 'classmap' => ['lib/']]]));
        file_put_contents("{$vendor}/Parser.php", "<?php\nnamespace Acme\\Parser;\nclass Parser {}\n");
        file_put_contents("{$vendor}/lib/Markup.php", "<?php\nclass Markup {}\n");
        file_put_contents("{$this->dir}/app/A.php", "<?php\nuse Acme\\Parser\\Parser;\n");
        file_put_contents("{$this->dir}/app/B.php", "<?php\n\$x = new \\Markup();\n");
        file_put_contents("{$this->dir}/app/C.php", "<?php\n\$x = new MyMarkup(); \$y->Markup();\n");
        self::assertSame(['app/A.php', 'app/B.php'], PackageUsages::find($this->dir, 'acme/parser'));
    }

    public function testANamespaceSharedWithAnotherPackageSaysNothing(): void
    {
        mkdir("{$this->dir}/vendor/acme/legacy/src", 0777, true);
        mkdir("{$this->dir}/app");
        file_put_contents("{$this->dir}/vendor/acme/legacy/composer.json", (string) json_encode(['autoload' => ['psr-4' => ['Frame\\Database\\' => 'src/']]]));
        file_put_contents("{$this->dir}/vendor/acme/legacy/src/Factory.php", '<?php');
        file_put_contents("{$this->dir}/app/Model.php", "<?php\nuse Frame\\Database\\Model;\nuse Frame\\Database\\Factory\\Other;\n");
        file_put_contents("{$this->dir}/app/Uses.php", "<?php\nuse Frame\\Database\\Factory;\n");
        $lock = static fn (array ...$packages) => (string) json_encode(['packages' => $packages]);
        $own = ['name' => 'acme/legacy', 'autoload' => ['psr-4' => ['Frame\\Database\\' => 'src/']]];
        file_put_contents("{$this->dir}/composer.lock", $lock($own));
        self::assertSame(['app/Model.php', 'app/Uses.php'], PackageUsages::find($this->dir, 'acme/legacy'), 'the namespace is its own');
        file_put_contents("{$this->dir}/composer.lock", $lock($own, ['name' => 'acme/frame', 'autoload' => ['psr-4' => ['Frame\\' => 'src/']]]));
        self::assertSame(['app/Model.php', 'app/Uses.php'], PackageUsages::find($this->dir, 'acme/legacy'), 'the other one has nothing in it');
        mkdir("{$this->dir}/vendor/acme/frame/src/Database", 0777, true);
        self::assertSame(['app/Uses.php'], PackageUsages::find($this->dir, 'acme/legacy'));
        mkdir("{$this->dir}/vendor/acme/legacy/src/Fields");
        file_put_contents("{$this->dir}/vendor/acme/legacy/src/Fields/Text.php", '<?php');
        foreach (['use Frame\\Database\\{Model, Factory};', 'use Frame\\Database;', 'use Frame\\Database\\Fields;', 'use function Frame\\Database\\make;', 'use Frame\\Database\\Fields\\Text as T;'] as $import) {
            file_put_contents("{$this->dir}/app/Uses.php", "<?php\n{$import}\n");
            self::assertSame(['app/Uses.php'], PackageUsages::find($this->dir, 'acme/legacy'), $import);
        }
    }

    public function testAPackageUsedWithoutNamingItsClassesIsUsed(): void
    {
        $vendor = "{$this->dir}/vendor/acme/vite";
        mkdir("{$vendor}/src", 0777, true);
        mkdir("{$vendor}/config");
        mkdir("{$this->dir}/config");
        file_put_contents("{$vendor}/composer.json", (string) json_encode(['autoload' => ['psr-4' => ['Acme\\Vite\\' => 'src'], 'files' => ['src/helpers.php']], 'extra' => ['laravel' => ['providers' => ['Acme\\Vite\\ViteServiceProvider']]]]));
        file_put_contents("{$vendor}/src/helpers.php", "<?php\nfunction vite_tags() {}\n");
        file_put_contents("{$vendor}/src/ViteServiceProvider.php", "<?php \$compiler->directive('vite', fn () => 1);");
        file_put_contents("{$vendor}/config/vite.php", '<?php');
        self::assertSame([], PackageUsages::find($this->dir, 'acme/vite'));
        self::assertTrue(PackageUsages::loadsItself($this->dir, 'acme/vite'));

        file_put_contents("{$this->dir}/resources/views/a.blade.php", '<head> @vite </head>');
        file_put_contents("{$this->dir}/resources/views/b.blade.php", '{{ vite_tags() }}');
        file_put_contents("{$this->dir}/resources/views/c.blade.php", 'me@vite.dev $x->vite_tags()');
        file_put_contents("{$this->dir}/config/vite.php", '<?php return [];');
        self::assertSame(['config/vite.php', 'resources/views/a.blade.php', 'resources/views/b.blade.php'], PackageUsages::find($this->dir, 'acme/vite'));
    }

    public function testAPackageThatLoadsItselfIsNotCalledUnused(): void
    {
        $decide = static fn (bool $loads) => (new DecisionCatalog())->blockedPackage('acme/x', 'No release.', 12, true, [], null, null, $loads);

        self::assertSame('remove', $decide(false)->recommended);
        self::assertSame('fork', $decide(true)->recommended);
    }

    public function testALoginPageThatFailsSaysWhat(): void
    {
        $http = new MockHttpClient(static fn () => new MockResponse('<html><title>Vite manifest not found</title></html>', ['http_code' => 500, 'response_headers' => ['content-type: text/html']]));

        $this->expectExceptionMessage('HTTP 500 (Vite manifest not found)');
        (new FormLogin($http))->login('http://app.test', new LoginConfig('/login', 'a'), 'x');
    }

    public function testTheBaselineRemembersThatTheAppSignsIn(): void
    {
        self::assertTrue(LoginConfig::fromArray((new LoginConfig('/login', 'a', direct: true))->toArray())->direct);
        self::assertFalse(LoginConfig::fromArray((new LoginConfig('/login', 'a'))->toArray())->direct);
    }
}
