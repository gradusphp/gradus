<?php

/*
 * gradus direct login helper. Runs INSIDE the app, on a working copy, when its login form cannot be passed by a program
 * (a captcha, a second factor, a form that is not one): a request handled by the app itself signs the test user in,
 * through a route that exists only in this process, so the session and its cookies are the app's own, whatever its
 * driver, names and encryption. Plain PHP 7.3 syntax: it runs on the app's PHP.
 *
 *   php direct-login-helper.php <app path> <input.json>      input: {"url", "email", "username", "session"}
 *
 * Prints "@@LU@@" followed by {"cookies": {name: value}, "guarded": [path]} or {"error"}.
 */

declare(strict_types=1);

$input = json_decode((string) file_get_contents($argv[2]), true);
chdir($argv[1]);
$out = static function (array $data) {
    echo "\n@@LU@@" . json_encode($data);
    exit(0);
};
// The class loader the app itself starts with: usually vendor/autoload.php, but artisan may name its own (Juzaweb).
require preg_match('/^\s*require(?:_once)?\b[\s(]*__DIR__\s*\.\s*[\'"]\/([\w.\/-]*autoload\.php)[\'"]/m', (string) @file_get_contents('artisan'), $autoload) && is_file($autoload[1]) ? $autoload[1] : 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$path = '/gradus-sign-in-' . bin2hex(random_bytes(8));
$request = Illuminate\Http\Request::create(rtrim((string) $input['url'], '/') . $path, 'GET');
$app->instance('request', $request);
$kernel->bootstrap();
if ($app->environment('production')) {
    $out(['error' => 'APP_ENV is production: Gradus only signs in on working copies.']);
}

$guards = (array) config('auth.guards');
$default = (string) config('auth.defaults.guard');
uksort($guards, static function ($a, $b) use ($default) { return ((string) $b === $default) <=> ((string) $a === $default); });
$guard = null;
$user = null;
// The guard whose users include the test user (an app can have one for customers and one for admins).
foreach ($guards as $name => $g) {
    $modelClass = config('auth.providers.' . ($g['provider'] ?? '') . '.model');
    if (($g['driver'] ?? null) !== 'session' || !is_string($modelClass) || !class_exists($modelClass)) {
        continue;
    }
    try {
        $model = new $modelClass();
        $columns = $model->getConnection()->getSchemaBuilder()->getColumnListing($model->getTable());
        // By email, or by username: a user given with --login-user may be known by either.
        $by = in_array('email', $columns, true) ? [['email', $input['email']]] : [];
        $nameColumn = array_values(array_intersect(['username', 'user_name', 'login', 'nickname', 'name'], $columns))[0] ?? null;
        if ($nameColumn !== null && ($by === [] || strpos((string) $input['email'], '@') === false)) {
            $by[] = [$nameColumn, $input['username'] ?? $input['email']];
        }
        foreach ($by as $where) {
            $user = $user ?? $modelClass::query()->withoutGlobalScopes()->where($where[0], $where[1])->first();
        }
    } catch (Throwable $ignored) {
        // a guard whose table was never created
    }
    if ($user !== null) {
        $guard = (string) $name;
        break;
    }
}
if ($user === null) {
    $out(['error' => ($input['email'] ?? 'The user') . ' is not in the database.']);
}

$signedIn = false;
$router = $app->make('router');
$own = $router->get($path, static function () use ($guard, $user, $input, &$signedIn) {
    Illuminate\Support\Facades\Auth::guard($guard)->login($user);
    // What the app asks to choose before it shows a page (--session=company_id=1).
    foreach ((array) ($input['session'] ?? []) as $key => $value) {
        Illuminate\Support\Facades\Session::put((string) $key, $value);
    }
    $signedIn = true;

    return response('ok');
})->middleware('web');
// First in the list: an app that is one JavaScript page answers every address with a catch-all route of its own.
$routes = new Illuminate\Routing\RouteCollection();
$routes->add($own);
foreach ($router->getRoutes()->getRoutes() as $route) {
    $routes->add($route);
}
$router->setRoutes($routes);
$response = $kernel->handle($request);
if (!$signedIn) {
    $out(['error' => 'The app answered HTTP ' . $response->getStatusCode() . ' before signing in' . ($response->headers->get('Location') ? ' (sent to ' . $response->headers->get('Location') . ')' : '') . '.'
        . (($response->exception ?? null) instanceof Throwable ? ' ' . get_class($response->exception) . ': ' . substr($response->exception->getMessage(), 0, 300) : '')]);
}
$cookies = [];
foreach ($response->headers->getCookies() as $cookie) {
    $cookies[$cookie->getName()] = (string) $cookie->getValue();
}
// Pages only for who is signed in: some apps show their login form to everyone, and these tell who got in.
$guarded = [];
foreach ($routes->getRoutes() as $route) {
    $uri = $route->uri();
    if (!in_array('GET', $route->methods(), true) || strpos($uri, '{') !== false || preg_match('/log-?out|sign-?out|delete|destroy|remove|clear|export|download|print|send|verif|confirm|impersonat/i', $uri)) {
        continue;
    }
    try {
        $names = array_filter((array) $route->gatherMiddleware(), 'is_string');
    } catch (Throwable $ignored) {
        continue; // its controller does not exist
    }
    if (preg_grep('/^auth(:.*\b' . preg_quote($guard, '/') . '\b.*)?$/', $names) !== []) {
        $guarded[] = '/' . ltrim($uri, '/');
    }
}
usort($guarded, static function ($a, $b) { return preg_match('/dashboard|home/i', $b) <=> preg_match('/dashboard|home/i', $a); });
$kernel->terminate($request, $response);
$out(['cookies' => $cookies, 'guarded' => array_slice($guarded, 0, 3)]);
