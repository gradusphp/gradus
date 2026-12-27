<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Baseline\DirectLogin;
use Gradus\Baseline\LoginConfig;
use PHPUnit\Framework\TestCase;

/** The helper that signs in through the app, run in a process of its own over the least of Laravel it asks for. */
final class DirectLoginTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/gr-direct-' . bin2hex(random_bytes(4));
        mkdir("{$this->dir}/vendor", 0777, true);
        mkdir("{$this->dir}/bootstrap");
        file_put_contents("{$this->dir}/vendor/autoload.php", <<<'PHP'
            <?php
            namespace Illuminate\Contracts\Http { interface Kernel {} }
            namespace Illuminate\Http { class Request { public $path; static function create($url, $method) { $r = new self(); $r->path = parse_url($url, PHP_URL_PATH); return $r; } } }
            namespace Illuminate\Routing { class RouteCollection { public $all = []; function add($r) { $this->all[] = $r; } function getRoutes() { return $this->all; } } }
            namespace Illuminate\Support\Facades {
                class Auth { static function guard($name) { if (!isset(config('auth.guards')[$name])) { throw new \Exception("Auth guard [{$name}] is not defined."); } \App::$did['guard'] = $name; return new self(); } function login($user) { \App::$did['user'] = $user; } }
                class Session { static function put($key, $value) { \App::$did[$key] = $value; } }
            }
            namespace {
                function config($key) { return ['auth.guards' => ['web' => ['driver' => 'session', 'provider' => 'users']], 'auth.defaults.guard' => 'web', 'auth.providers.users.model' => 'User'][$key] ?? null; }
                function response($text) { return new Answer(); }
                class User { public $where; function getConnection() { return $this; } function getSchemaBuilder() { return $this; } function getTable() { return 'users'; } function getColumnListing($t) { return ['id', 'name', 'email', 'username']; }
                    static function query() { return new self(); } function withoutGlobalScopes() { return $this; } function where($c, $v) { $this->where = "{$c}={$v}"; return $this; }
                    function first() { return in_array($this->where, ['email=a@b.test', 'username=boss'], true) ? $this->where : null; } }
                class Cookie { function getName() { return 'did'; } function getValue() { return json_encode(App::$did); } }
                class Answer { public $headers; function __construct() { $this->headers = $this; } function getCookies() { return [new Cookie()]; } }
                class Route { public $run; function __construct($run) { $this->run = $run; } function middleware($m) { return $this; } function methods() { return ['POST']; } function uri() { return 'x'; } }
                class App implements \Illuminate\Contracts\Http\Kernel { static $did = []; public $routes; function __construct() { $this->routes = new \Illuminate\Routing\RouteCollection(); }
                    function make($x) { return $this; } function instance($a, $b) {} function bootstrap() {} function environment($e) { return false; }
                    function get($path, $run) { return new Route($run); } function getRoutes() { return $this->routes; } function setRoutes($r) { $this->routes = $r; }
                    function handle($request) { return ($this->routes->all[0]->run)(); } function terminate($a, $b) {} }
            }
            PHP);
        file_put_contents("{$this->dir}/bootstrap/app.php", '<?php return new App();');
        file_put_contents("{$this->dir}/artisan", '<?php');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testTheUserSignsInOnItsGuardWithTheSessionGiven(): void
    {
        $did = fn (LoginConfig $config): array => json_decode((new DirectLogin($this->dir, PHP_BINARY))->cookies('http://127.0.0.1:5001', $config)['did'], true);

        self::assertSame(['guard' => 'web', 'user' => 'email=a@b.test', 'company_id' => '1'], $did((new LoginConfig('/login', 'a@b.test'))->withSession(['company_id' => '1'])));
        self::assertSame(['guard' => 'web', 'user' => 'username=boss'], $did(new LoginConfig('/login', 'boss', direct: true)));

        $this->expectExceptionMessage('nobody is not in the database');
        $did(new LoginConfig('/login', 'nobody', direct: true));
    }
}
