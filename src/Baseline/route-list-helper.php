<?php

/*
 * gradus route list helper. Runs INSIDE the app, when `artisan route:list` fails: Laravel stops at the first route
 * whose controller cannot be made (a class deleted years ago, its route still there), and lists nothing. Here such a
 * route is listed with its problem, and so are all the others. Plain PHP 7.3 syntax: it runs on the app's PHP.
 *
 *   php route-list-helper.php <app path>
 *
 * Prints "@@GR@@" followed by the routes as JSON, in the shape of `route:list --json` plus "problem".
 */

declare(strict_types=1);

chdir($argv[1]);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$router = $app->make('router');
$routes = [];
foreach ($router->getRoutes() as $route) {
    $problem = null;
    try {
        $middleware = $router->gatherRouteMiddleware($route);
    } catch (Throwable $e) {
        $problem = strtok($e->getMessage(), "\n");
        $middleware = (array) ($route->getAction('middleware') ?? []);
    }
    $routes[] = [
        'method' => implode('|', $route->methods()),
        'uri' => $route->uri(),
        'name' => $route->getName(),
        'action' => ltrim($route->getActionName(), '\\'),
        'middleware' => array_values(array_map(static function ($m) { return is_string($m) ? $m : 'Closure'; }, $middleware)),
        'problem' => $problem,
    ];
}
usort($routes, static function ($a, $b) { return strcmp($a['uri'], $b['uri']); });

echo "\n@@GR@@" . json_encode($routes, JSON_INVALID_UTF8_SUBSTITUTE);
