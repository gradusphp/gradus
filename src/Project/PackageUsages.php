<?php

declare(strict_types=1);

namespace Gradus\Project;

/**
 * Which of the app's files use an installed package: by its namespaces and facades, and by what it gives without naming
 * itself (Blade directives and components, helper functions, its published config). Read-only.
 */
final class PackageUsages
{
    private const DIRS = ['app', 'config', 'routes', 'database', 'resources/views', 'src'];

    /** @return list<string> paths relative to the app */
    public static function find(string $path, string $package): array
    {
        $json = json_decode((string) @file_get_contents("{$path}/vendor/{$package}/composer.json"), true);
        if (!is_array($json)) {
            return [];
        }
        $needles = array_map(static fn (string $ns) => rtrim($ns, '\\'), array_keys(($json['autoload']['psr-4'] ?? []) + ($json['autoload']['psr-0'] ?? [])));
        foreach (array_keys($json['extra']['laravel']['aliases'] ?? []) as $alias) {
            $needles[] = "{$alias}::";
        }
        $needles = array_values(array_filter($needles, static fn (string $n) => strlen($n) > 3));
        [$patterns, $configs] = self::traces("{$path}/vendor/{$package}", $json);
        if ($needles === [] && $patterns === [] && $configs === []) {
            return [];
        }
        $files = array_values(array_filter(array_map(static fn (string $c) => "config/{$c}", $configs), static fn (string $f) => is_file("{$path}/{$f}")));
        foreach (self::DIRS as $dir) {
            if (!is_dir("{$path}/{$dir}")) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("{$path}/{$dir}", \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if (!$file->isFile() || !str_ends_with($file->getFilename(), '.php')) {
                    continue;
                }
                $code = (string) file_get_contents($file->getPathname());
                foreach ($needles as $needle) {
                    if (str_contains($code, $needle)) {
                        $files[] = substr($file->getPathname(), strlen($path) + 1);
                        continue 2;
                    }
                }
                foreach ($patterns as $pattern) {
                    if (preg_match($pattern, $code)) {
                        $files[] = substr($file->getPathname(), strlen($path) + 1);
                        break;
                    }
                }
            }
        }
        $files = array_values(array_unique($files));
        sort($files);

        return $files;
    }

    /** Laravel loads its service provider by itself: it can act (routes, middleware, macros) without any file naming it. */
    public static function loadsItself(string $path, string $package): bool
    {
        $json = json_decode((string) @file_get_contents("{$path}/vendor/{$package}/composer.json"), true);

        return ($json['extra']['laravel']['providers'] ?? []) !== [];
    }

    /**
     * What the package adds to an app under names of its own.
     *
     * @param array<string, mixed> $json its composer.json
     * @return array{list<string>, list<string>} patterns to look for in the app's code, and the config files it publishes
     */
    private static function traces(string $dir, array $json): array
    {
        $patterns = [];
        $functions = [];
        foreach ((array) ($json['autoload']['files'] ?? []) as $file) {
            preg_match_all('/^[ \t]*function\s+&?(\w{4,})\s*\(/m', (string) @file_get_contents("{$dir}/{$file}"), $m);
            $functions = [...$functions, ...$m[1]];
        }
        if ($functions !== []) {
            $patterns[] = '/(?<![\w>:$\\\\])(?:' . implode('|', array_map('preg_quote', $functions)) . ')\s*\(/';
        }
        // Where packages register them: the service providers.
        $directives = [];
        $prefixes = [];
        foreach (['src', 'lib', '.'] as $sub) {
            foreach ([...(glob("{$dir}/{$sub}/*Provider.php") ?: []), ...(glob("{$dir}/{$sub}/*/*Provider.php") ?: [])] as $provider) {
                $code = (string) file_get_contents($provider);
                preg_match_all('/(?:->|::)(?:directive|if)\(\s*[\'"](\w+)[\'"]/', $code, $m);
                $directives = [...$directives, ...$m[1]];
                preg_match_all('/(?:loadViewsFrom|componentNamespace|anonymousComponentPath)\([^;]*?,\s*[\'"]([\w-]+)[\'"]\s*\)/', $code, $m);
                $prefixes = [...$prefixes, ...$m[1]];
            }
        }
        if ($directives !== []) {
            $patterns[] = '/(?<![\w@])@(?:' . implode('|', array_unique($directives)) . ')\b/';
        }
        foreach (array_unique($prefixes) as $prefix) {
            $patterns[] = '/<x-' . preg_quote($prefix, '/') . '(?:::|-)|[\'"]' . preg_quote($prefix, '/') . '::/';
        }
        // Only files named like no file of Laravel's own.
        $own = ['app', 'auth', 'broadcasting', 'cache', 'concurrency', 'cors', 'database', 'filesystems', 'hashing', 'logging', 'mail', 'queue', 'sanctum', 'services', 'session', 'view'];
        $configs = array_values(array_filter(array_map('basename', glob("{$dir}/config/*.php") ?: []), static fn (string $f) => !in_array(basename($f, '.php'), $own, true)));

        return [$patterns, $configs];
    }
}
