<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Baseline\Route;
use Gradus\Baseline\Snapshot;
use Gradus\Console\UpgradeCommand;
use Gradus\Upgrade\AffectedRoutes;
use PHPUnit\Framework\TestCase;

final class AffectedRoutesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/gradus-affected-' . bin2hex(random_bytes(4));
        mkdir("{$this->dir}/app/Http/Controllers", 0777, true);
        mkdir("{$this->dir}/app/Services", 0777, true);
        file_put_contents("{$this->dir}/composer.json", '{"autoload": {"psr-4": {"App\\\\": "app/"}}}');
        file_put_contents("{$this->dir}/app/Http/Controllers/VisitController.php", <<<'PHP'
            <?php
            namespace App\Http\Controllers;
            use App\Services\Slots;
            use Nexmo\Laravel\Facade\Nexmo;
            class VisitController
            {
                public function index() { return (new Slots())->all(); }
                public function show($id) { return $id; }
                public function store() { $this->remind(); }
                public function remind() { Nexmo::message(); }
            }
            PHP);
        file_put_contents("{$this->dir}/app/Services/Slots.php", "<?php\nnamespace App\\Services;\nclass Slots {}\n");
        file_put_contents("{$this->dir}/app/Services/Alone.php", "<?php\nnamespace App\\Services;\nclass Alone {}\n");
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function routes(): AffectedRoutes
    {
        $route = static fn (string $method, string $uri, string $action) => new Route(explode('|', $method), $uri, null, 'App\\Http\\Controllers\\VisitController@' . $action, []);
        $page = static fn (string $path, int $status) => new Snapshot($path, $status, null, 'text/html', '');

        return new AffectedRoutes($this->dir, [
            $route('GET|HEAD', 'visits', 'index'), $route('GET|HEAD', 'visits/{visit}', 'show'), $route('POST', 'visits', 'store'), $route('GET|HEAD', 'visits/remind', 'remind'),
        ], [$page('/visits?page=1', 200), $page('/visits/1', 200), $page('/visits/remind', 302)]);
    }

    public function testOnlyTheRoutesThatRunTheBrokenCodeAreNamed(): void
    {
        self::assertSame([
            'used at least by: POST /visits, GET /visits/remind',
            'not checked by the baseline, try them by hand once the file is fixed',
        ], $this->routes()->describe('app/Http/Controllers/VisitController.php', static fn (string $code) => str_contains($code, 'Nexmo::')));
    }

    public function testAClassThatDoesNotLoadTakesDownAllItsRoutes(): void
    {
        self::assertSame([
            'used at least by: GET /visits, GET /visits/{visit}, POST /visits, GET /visits/remind',
            'POST /visits, GET /visits/remind: not checked by the baseline, try them by hand once the file is fixed',
        ], $this->routes()->describe('app/Http/Controllers/VisitController.php'));
    }

    public function testAClassIsFollowedToTheControllerThatNamesIt(): void
    {
        self::assertSame(['used at least by (through app/Http/Controllers/VisitController.php): GET /visits'], $this->routes()->describe('app/Services/Slots.php'));
        self::assertSame(['no route leads straight to it: Gradus cannot tell which pages use it'], $this->routes()->describe('app/Services/Alone.php'));
    }

    public function testAStopEndsWithTheCommandThatHandsItToTheAgent(): void
    {
        $lines = strip_tags(implode("\n", UpgradeCommand::howToGoOn('../my app', new \Gradus\Agent\CodexAdapter())));

        self::assertStringContainsString("gradus upgrade '../my app' --resume --agent=codex", $lines);
        self::assertStringContainsString('do not start a new upgrade', $lines);
        self::assertStringContainsString('gradus upgrade --resume --skip-tests --agent=', strip_tags(implode("\n", UpgradeCommand::howToGoOn('.', null, ' --skip-tests'))));
        self::assertStringContainsString('gradus upgrade --resume --agent=', strip_tags(implode("\n", UpgradeCommand::howToGoOn('.', null))));
    }
}
