<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Baseline\Baseline;
use Gradus\Baseline\BaselineComparer;
use Gradus\Baseline\Route;
use Gradus\Baseline\RouteDiscovery;
use PHPUnit\Framework\TestCase;

final class RouteDiscoveryTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/lu-routes-' . bin2hex(random_bytes(4));
        mkdir("{$this->dir}/vendor", 0777, true);
        mkdir("{$this->dir}/bootstrap");
        file_put_contents("{$this->dir}/composer.json", '{"autoload": {"psr-4": {"FireflyIII\\\\": "app/"}}}');
        file_put_contents("{$this->dir}/vendor/autoload.php", '<?php');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testTheAppsOwnNamespaceIsReadFromItsComposerJson(): void
    {
        $row = static fn (string $uri, string $action) => ['method' => 'GET|HEAD', 'uri' => $uri, 'name' => null, 'action' => $action, 'middleware' => ['web']];
        file_put_contents("{$this->dir}/artisan", '<?php echo ' . var_export(json_encode([
            $row('bills', 'FireflyIII\Http\BillController@index'), $row('old', 'App\Http\OldController'), $row('ping', 'Closure'), $row('oauth/tokens', 'Laravel\Passport\Http\TokenController'), $row('filament/logout', 'Closure'),
        ]), true) . ';');
        mkdir("{$this->dir}/routes");
        file_put_contents("{$this->dir}/routes/web.php", "<?php Route::get('ping', fn () => 'pong');");

        $routes = (new RouteDiscovery(PHP_BINARY))->discover($this->dir);

        self::assertSame([true, true, true, false, false], array_map(static fn (Route $r) => $r->isApplicationRoute(), $routes));
        self::assertEquals($routes, array_map(static fn (Route $r) => Route::fromArray($r->toArray()), $routes), 'kept in the baseline file');
    }

    public function testAPackageKeepsItsRoutesWhenTheAppReplacesOneOfItsClasses(): void
    {
        file_put_contents("{$this->dir}/composer.json", '{"autoload": {"psr-4": {"App\\\\": "app/", "Livewire\\\\": "overrides/livewire/"}}}');
        mkdir("{$this->dir}/vendor/composer");
        file_put_contents("{$this->dir}/vendor/composer/installed.json", '{"packages": [{"name": "livewire/livewire", "autoload": {"psr-4": {"Livewire\\\\": "src/"}}}]}');
        $row = static fn (string $uri, string $action) => ['method' => 'GET|HEAD', 'uri' => $uri, 'name' => null, 'action' => $action, 'middleware' => ['web']];
        file_put_contents("{$this->dir}/artisan", '<?php echo ' . var_export(json_encode([$row('livewire/livewire.js.map', 'Livewire\Controllers\LivewireJavaScriptAssets@maps'), $row('a', 'App\Http\A')]), true) . ';');

        self::assertSame([false, true], array_map(static fn (Route $r) => $r->isApplicationRoute(), (new RouteDiscovery(PHP_BINARY))->discover($this->dir)));
    }

    public function testARouteSaysWhichPackageItIsOfAndAModulesIsTheApps(): void
    {
        file_put_contents("{$this->dir}/composer.json", '{"extra": {"merge-plugin": {"include": ["Modules/*/composer.json"]}}}');
        mkdir("{$this->dir}/Modules/Blog", 0777, true);
        file_put_contents("{$this->dir}/Modules/Blog/composer.json", '{"name": "x/blog", "autoload": {"psr-4": {"Modules\\\\Blog\\\\": ""}}}');
        file_put_contents("{$this->dir}/composer.lock", '{"packages": [{"name": "filament/filament", "autoload": {"psr-4": {"Filament\\\\": "src"}}}, {"name": "filament/forms", "autoload": {"psr-4": {"Filament\\\\Forms\\\\": "src"}}}]}');
        mkdir("{$this->dir}/routes");
        file_put_contents("{$this->dir}/routes/web.php", "<?php Route::view('about', 'about');");
        $view = '\Illuminate\Routing\ViewController';
        $row = static fn (string $uri, string $action) => ['method' => 'GET|HEAD', 'uri' => $uri, 'name' => null, 'action' => $action, 'middleware' => ['web']];
        file_put_contents("{$this->dir}/artisan", '<?php echo ' . var_export(json_encode([$row('posts', 'Modules\Blog\PostController@index'), $row('about', $view), $row('logs', $view),
            $row('admin', 'Filament\Pages\Dashboard'), $row('f', 'Filament\Forms\Upload')]), true) . ';');

        $routes = (new RouteDiscovery(PHP_BINARY))->discover($this->dir);

        self::assertSame([[true, null], [true, null], [false, null], [false, 'filament/filament'], [false, 'filament/forms']], array_map(static fn (Route $r) => [$r->isApplicationRoute(), $r->package], $routes));
        self::assertEquals($routes, array_map(static fn (Route $r) => Route::fromArray($r->toArray()), $routes));
    }

    public function testAPackagesClosureIsNotTheAppsWhenItsPrefixIsOnlyAWordInTheRouteFiles(): void
    {
        $row = static fn (string $uri) => ['method' => 'GET|HEAD', 'uri' => $uri, 'name' => null, 'action' => 'Closure', 'middleware' => ['web']];
        file_put_contents("{$this->dir}/artisan", '<?php echo ' . var_export(json_encode(array_map($row, ['app/logout', 'shop/cart', 'tools', 'api/user', 'admin/x', '/', '{any}'])), true) . ';');
        mkdir("{$this->dir}/routes");
        mkdir("{$this->dir}/app/Providers", 0777, true);
        file_put_contents("{$this->dir}/routes/web.php", "<?php\n// Register routes for your app here: '/app/x'\nRoute::get('/application', fn () => 1)->name('app.home');\nRoute::get('/shop/cart', fn () => 1);\nRoute::prefix(\"tools\")->group(fn () => 1);");
        file_put_contents("{$this->dir}/app/Providers/RouteServiceProvider.php", "<?php Route::prefix('admin')->group(base_path('routes/admin.php'));");

        self::assertSame([false, true, true, true, true, true, true], array_map(static fn (Route $r) => $r->isApplicationRoute(), (new RouteDiscovery(PHP_BINARY))->discover($this->dir)));
    }

    public function testARouteToAMissingControllerDoesNotHideTheOthers(): void
    {
        file_put_contents("{$this->dir}/artisan", '<?php fwrite(STDERR, "Target class does not exist"); exit(1);');
        // The least of Laravel the helper asks for: a kernel, and a router that fails on one route.
        file_put_contents("{$this->dir}/bootstrap/app.php", <<<'APP'
            <?php
            class FakeRoute { public $u; public $a; function __construct($u, $a) { $this->u = $u; $this->a = $a; }
                function methods() { return ['GET', 'HEAD']; } function uri() { return $this->u; } function getName() { return null; } function getDomain() { return $this->u === 'bills' ? 'admin.shop.test' : null; }
                function getActionName() { return $this->a; } function getAction($k) { return ['web']; } }
            class FakeApp { function make($x) { return $this; } function bootstrap() {}
                function getRoutes() { return [new FakeRoute('gone', 'FireflyIII\Gone@x'), new FakeRoute('bills', 'FireflyIII\Bill@x')]; }
                function gatherRouteMiddleware($r) { if ($r->u === 'gone') { throw new RuntimeException('Target class [Gone] does not exist.'); } return ['web', function () {}]; } }
            return new FakeApp();
            APP);

        $routes = (new RouteDiscovery(PHP_BINARY))->discover($this->dir);

        self::assertSame(['bills', 'gone'], array_map(static fn (Route $r) => $r->uri, $routes));
        self::assertSame(['web', 'Closure'], $routes[0]->middleware);
        self::assertSame(['admin.shop.test', null], array_map(static fn (Route $r) => $r->domain, $routes));
        self::assertSame(['/gone: Target class [Gone] does not exist.'], RouteDiscovery::problems($routes));
    }

    public function testAnAppThatDoesNotBootStillSaysWhy(): void
    {
        file_put_contents("{$this->dir}/artisan", '<?php fwrite(STDERR, "The real cause"); exit(1);');
        file_put_contents("{$this->dir}/bootstrap/app.php", '<?php exit(1);');

        $this->expectExceptionMessage('The real cause');
        (new RouteDiscovery(PHP_BINARY))->discover($this->dir);
    }

    public function testARouteTheUpgradeBrokeIsAnErrorAndOneBrokenBeforeIsNot(): void
    {
        $route = static fn (string $uri, ?string $problem) => new Route(['GET'], $uri, null, 'App\X@y', [], $problem, true);
        $baseline = new Baseline('2026-12-18T10:00:00Z', 'http://app.test', '8.0', [$route('a', null), $route('b', 'gone')], [], [], []);

        $differences = (new BaselineComparer())->compare($baseline, [$route('a', 'Target class [X] does not exist.'), $route('b', 'gone')], [], []);

        self::assertSame(['route_broken'], array_map(static fn ($d) => $d->kind, $differences));
        self::assertSame('GET /a', $differences[0]->subject);
    }

    public function testTheBindingFieldLaravelThirteenListsIsNotAnotherRoute(): void
    {
        self::assertSame('api/mounts/{mount}/eggs/{egg?}', \Gradus\Baseline\Route::plainUri('api/mounts/{mount:id}/eggs/{egg:uuid?}'));
        self::assertSame('a/{b}/{c?}', \Gradus\Baseline\Route::plainUri('a/{b}/{c?}'));
    }
}
