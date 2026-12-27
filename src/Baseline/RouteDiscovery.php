<?php

declare(strict_types=1);

namespace Gradus\Baseline;

use Symfony\Component\Process\Process;

/**
 * Lists routes by running `artisan route:list --json` in the project.
 * This boots the application, so it is only used on the working copy being
 * upgraded, never by the read-only audit.
 */
final class RouteDiscovery
{
    public function __construct(private readonly string $phpBinary = 'php')
    {
    }

    /** @return list<Route> */
    public function discover(string $projectPath): array
    {
        // PHP's own warnings (an old package's deprecations on a newer PHP) go to stderr, not into the JSON.
        $process = new Process([$this->phpBinary, '-d', 'display_errors=stderr', 'artisan', 'route:list', '--json', '--no-interaction'], $projectPath, timeout: 120);
        \Gradus\Console\Activity::run($process, 'Listing the routes');

        $output = $process->getOutput();
        $routes = json_decode($output, true);
        // Whatever the app itself printed before the list (a stray echo in a service provider).
        if (!is_array($routes) && ($start = strpos($output, '[{')) !== false) {
            $routes = json_decode(substr($output, $start), true);
        }
        // One route whose controller no longer exists makes route:list fail for all of them.
        $routes = is_array($routes) ? $routes : $this->listOneByOne($projectPath);
        if ($routes === null) {
            // The cause, not the deprecation warnings an old package prints first (hundreds of lines on a new PHP).
            $text = trim($process->getErrorOutput() . "\n" . $process->getOutput());
            $lines = array_filter(preg_split('/(?>\r\n|\n|\r)/', $text) ?: [], static fn (string $l) => trim($l) !== '' && !preg_match('/^\s*(PHP )?Deprecated:/', $l));
            $deprecations = substr_count($text, 'Deprecated:');
            throw new \RuntimeException("Could not list routes with {$this->phpBinary} artisan route:list (exit code {$process->getExitCode()}):\n"
                . mb_strimwidth(trim(implode("\n", $lines)), 0, 3000, '…') . ($deprecations > 0 ? "\n({$deprecations} deprecation warning(s) left out)" : ''));
        }

        $namespaces = self::applicationNamespaces($projectPath);
        $packages = \Gradus\Project\PackageUsages::installedNamespaces($projectPath) ?? [];
        $routeFiles = '';
        // The prefix may be given where the files are loaded.
        foreach ([...glob("{$projectPath}/routes/*.php") ?: [], "{$projectPath}/app/Providers/RouteServiceProvider.php", "{$projectPath}/bootstrap/app.php"] as $file) {
            $routeFiles .= (string) @file_get_contents($file);
        }

        return array_map(static fn (array $r) => new Route(
            methods: explode('|', (string) $r['method']),
            uri: Route::plainUri((string) $r['uri']),
            name: $r['name'] ?: null,
            action: (string) $r['action'],
            middleware: array_values((array) ($r['middleware'] ?? [])),
            problem: $r['problem'] ?? null,
            application: self::isAnonymous((string) $r['action'])
                ? self::inRouteFiles(Route::plainUri((string) $r['uri']), $routeFiles)
                : self::startsWithAny((string) $r['action'], $namespaces),
            domain: ($r['domain'] ?? '') !== '' ? (string) $r['domain'] : null,
            package: self::isAnonymous((string) $r['action']) ? null : self::packageOf((string) $r['action'], $packages),
        ), $routes);
    }

    /** @param list<Route> $routes @return list<string> "/uri: why", for the routes Laravel cannot use */
    public static function problems(array $routes): array
    {
        return array_values(array_map(static fn (Route $r) => '/' . ltrim($r->uri, '/') . ": {$r->problem}", array_filter($routes, static fn (Route $r) => $r->problem !== null)));
    }

    /**
     * The namespaces of the app's own code: the PSR-4 ones in its composer.json, since not every app is App\\
     * (Firefly III is FireflyIII\\, older apps were renamed with app:name). Not one an installed package has too: an app
     * that replaces one class of Livewire (Akaunting's overrides/) does not own Livewire's routes.
     *
     * @return list<string>
     */
    private static function applicationNamespaces(string $projectPath): array
    {
        $composer = json_decode((string) @file_get_contents("{$projectPath}/composer.json"), true);
        $namespaces = array_map('strval', array_keys((array) ($composer['autoload']['psr-4'] ?? [])));
        // Its modules too, when Composer's merge plugin loads them.
        foreach (\Gradus\Project\LocalModules::files($projectPath) as $file) {
            $module = json_decode((string) @file_get_contents("{$projectPath}/{$file}"), true);
            $namespaces = [...$namespaces, ...array_map('strval', array_keys((array) ($module['autoload']['psr-4'] ?? [])))];
        }

        $installed = json_decode((string) @file_get_contents("{$projectPath}/vendor/composer/installed.json"), true) ?: [];
        $packages = [];
        foreach ($installed['packages'] ?? $installed as $package) {
            $packages += (array) ($package['autoload']['psr-4'] ?? []);
        }

        return array_values(array_unique(array_filter(['App\\', ...$namespaces], static fn (string $n) => $n !== '' && ($n === 'App\\' || !isset($packages[$n])))));
    }

    /**
     * A closure route is the app's when its routes/ files name its first segment, in a string and as a whole: a package's
     * closures (Filament 2's filament/logout, or app/logout where the panel is at /app) are not, and their moving is the
     * package's business. "api" is the prefix Laravel itself gives to routes/api.php.
     */
    private static function inRouteFiles(string $uri, string $routeFiles): bool
    {
        $first = explode('/', trim($uri, '/'))[0];

        return in_array($first, ['', 'api'], true) || str_starts_with($first, '{') || preg_match('#[\'"/]' . preg_quote($first, '#') . '[\'"/]#', self::strings($routeFiles)) === 1;
    }

    /** The strings of some PHP code: paths in comments and class names are no routes. */
    private static function strings(string $code): string
    {
        static $of = [];

        return $of[md5($code)] ??= implode("\n", array_map(static fn (array $t) => $t[1], array_filter(token_get_all($code), static fn ($t) => is_array($t) && in_array($t[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true))));
    }

    /** Route::get() with a closure, Route::view(): the action does not say whose it is. */
    private static function isAnonymous(string $action): bool
    {
        return $action === 'Closure' || ltrim(explode('@', $action)[0], '\\') === 'Illuminate\\Routing\\ViewController';
    }

    /** @param array<string, list<string>> $packages name => namespaces */
    private static function packageOf(string $action, array $packages): ?string
    {
        $of = null;
        $length = 0;
        foreach ($packages as $package => $namespaces) {
            foreach ($namespaces as $namespace) {
                if (strlen($namespace) > $length && str_starts_with(ltrim($action, '\\'), rtrim($namespace, '\\') . '\\')) {
                    [$of, $length] = [$package, strlen($namespace)];
                }
            }
        }

        return $of;
    }

    /** @param list<string> $namespaces */
    private static function startsWithAny(string $action, array $namespaces): bool
    {
        foreach ($namespaces as $namespace) {
            if (str_starts_with($action, $namespace)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<array<string, mixed>>|null null when the app does not boot either */
    private function listOneByOne(string $projectPath): ?array
    {
        // The app's own PHP runs the helper: inside the .phar it is not a file that PHP can run, so copy it out first.
        $helper = (string) tempnam(sys_get_temp_dir(), 'gr-routes-');
        copy(__DIR__ . '/route-list-helper.php', $helper);
        try {
            $process = new Process([$this->phpBinary, '-d', 'display_errors=stderr', $helper, $projectPath], $projectPath, timeout: 120);
            \Gradus\Console\Activity::run($process, 'Listing the routes one by one');
        } finally {
            @unlink($helper);
        }
        $output = $process->getOutput();
        $marker = strrpos($output, '@@GR@@');
        $routes = $marker !== false ? json_decode(substr($output, $marker + 6), true) : null;

        return is_array($routes) && $routes !== [] ? $routes : null;
    }
}
