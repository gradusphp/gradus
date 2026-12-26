<?php

declare(strict_types=1);

namespace Gradus\Project;

/**
 * The app's own code kept as Composer packages in its repository ("path" repositories: packages/*, app-modules/*). Their
 * code is the app's, and what their composer.json requires moves with the app's: no release of them exists anywhere else.
 * The local forks Gradus makes are packages of others, and are not in the list. So are the composer.json files that
 * Composer's merge plugin adds to the app's own (modules/*\/composer.json with nwidart/laravel-modules).
 */
final class LocalModules
{
    /** @return array<string, string> package => folder, relative to the app */
    public static function all(string $path): array
    {
        $root = realpath($path);
        $json = self::read("{$path}/composer.json");
        $modules = [];
        foreach ((array) ($json['repositories'] ?? []) as $key => $repository) {
            if (!is_array($repository) || ($repository['type'] ?? null) !== 'path' || !is_string($repository['url'] ?? null)
                || str_starts_with((string) $key, 'local-packages-') || str_starts_with((string) ($repository['name'] ?? ''), 'local-packages-')) {
                continue;
            }
            $url = str_starts_with($repository['url'], '/') ? $repository['url'] : "{$path}/{$repository['url']}";
            foreach (glob(rtrim($url, '/') . '/composer.json') ?: [] as $file) {
                $folder = realpath(dirname($file));
                $name = self::read($file)['name'] ?? null;
                if ($root === false || $folder === false || !is_string($name) || !str_starts_with($folder, "{$root}/") || str_starts_with($folder, "{$root}/vendor/")) {
                    continue; // a package beside the app is another project: never written to
                }
                $modules[strtolower($name)] ??= substr($folder, strlen($root) + 1);
            }
        }

        return $modules;
    }

    /**
     * What the app and its modules require, the app's own constraint first, without the modules themselves.
     *
     * @return array<string, string> package => constraint
     */
    public static function requirements(string $path, bool $dev = false): array
    {
        $modules = self::all($path);
        $require = self::read("{$path}/composer.json")[$dev ? 'require-dev' : 'require'] ?? [];
        foreach ($dev ? [] : $modules as $folder) {
            $require += self::read("{$path}/{$folder}/composer.json")['require'] ?? [];
        }
        foreach (self::merged($path) as $file) {
            $require += self::read("{$path}/{$file}")[$dev ? 'require-dev' : 'require'] ?? [];
        }

        return array_map('strval', array_diff_key($require, $modules));
    }

    /**
     * Writes the constraints in the modules that require those packages.
     *
     * @param array<string, string> $constraints
     * @return list<string> the packages some module requires
     */
    public static function write(string $path, array $constraints): array
    {
        $found = [];
        foreach (self::files($path) as $relative) {
            $file = "{$path}/{$relative}";
            $require = (self::read($file)['require'] ?? []) + (self::read($file)['require-dev'] ?? []);
            $wanted = array_intersect_key($constraints, $require);
            foreach (isset($constraints['laravel/framework']) ? array_keys($require) : [] as $name) {
                if (str_starts_with((string) $name, 'illuminate/')) {
                    $wanted[$name] = $constraints['laravel/framework'];
                }
            }
            $found = [...$found, ...array_keys($wanted)];
            self::edit($file, static function (string $section) use ($wanted): string {
                foreach ($wanted as $name => $constraint) {
                    $section = (string) preg_replace_callback('#("' . preg_quote((string) $name, '#') . '"\s*:\s*")[^"]*"#', static fn (array $m) => $m[1] . $constraint . '"', $section);
                }

                return $section;
            });
        }

        return array_values(array_unique($found));
    }

    /** @param list<string> $packages no module requires them any more */
    public static function remove(string $path, array $packages): void
    {
        foreach (self::files($path) as $relative) {
            self::edit("{$path}/{$relative}", static function (string $section) use ($packages): string {
                foreach ($packages as $name) {
                    $section = (string) preg_replace('#\s*"' . preg_quote($name, '#') . '"\s*:\s*"[^"]*"\s*(,)?#', '', $section, -1, $count);
                }

                return (string) preg_replace('#,(\s*)$#', '$1', $section);
            });
        }
    }

    /** Composer's failure read as if the app required itself what its modules do: their requirements are the ones to move. */
    public static function asRequiredByTheApp(string $path, string $output): string
    {
        $modules = array_map(static fn (string $n) => preg_quote($n, '#'), array_keys(self::all($path)));
        if ($modules === []) {
            return $output;
        }
        $module = '(?:' . implode('|', $modules) . ')';
        $output = (string) preg_replace("#^\\s*- {$module}(?:\\[[^\\]]*\\]| [^\\s\\[]+)? requires? (?={$module} ).*(?>\\r\\n|\\n|\\r)?#mi", '', $output);
        $output = (string) preg_replace("#^\\s*- Root composer\\.json requires {$module} .*(?>\\r\\n|\\n|\\r)?#mi", '', $output);

        return (string) preg_replace("#(- ){$module}(?:\\[[^\\]]*\\]| (?!requires? )[^\\s\\[]+)? requires? #i", '$1Root composer.json requires ', $output);
    }

    /** @return list<string> the modules' composer.json files, relative to the app */
    public static function files(string $path): array
    {
        return [...array_map(static fn (string $folder) => "{$folder}/composer.json", array_values(self::all($path))), ...self::merged($path)];
    }

    /** @return list<string> the local forks Gradus made (packages/<vendor>/<name>, with the version they were copied at) */
    public static function forks(string $path): array
    {
        $forks = [];
        foreach (glob("{$path}/packages/*/*/composer.json") ?: [] as $file) {
            if (isset(self::read($file)['version'])) {
                $forks[] = substr(dirname($file), strlen($path) + 1);
            }
        }

        return $forks;
    }

    /** @return list<string> the forks whose copy in vendor/ is not what packages/ holds now */
    public static function changedForks(string $path): array
    {
        $changed = [];
        foreach (self::forks($path) as $fork) {
            $name = (string) (self::read("{$path}/{$fork}/composer.json")['name'] ?? '');
            $copy = "{$path}/vendor/{$name}";
            if ($name === '' || !is_dir($copy) || is_link($copy)) {
                continue; // not installed, or the very same folder
            }
            // composer.json is read from the lock, not from here. A file only packages/ has can be one the package leaves
            // out of its releases (tests, its own settings): there, code and what it loads is what counts. One only
            // vendor/ has comes from a change taken back.
            $here = self::contents("{$path}/{$fork}");
            $there = self::contents($copy);
            $missing = preg_grep('#\.php$|^(?:src|resources|lang|config|database|stubs|routes)/#', array_keys(array_diff_key($here, $there))) ?: [];
            if ($missing !== [] || array_diff_key($there, $here) !== [] || array_diff_assoc(array_intersect_key($here, $there), $there) !== []) {
                $changed[] = $name;
            }
        }

        return $changed;
    }

    /** @return array<string, string> the files of a package, but its tests and tools => their hash */
    private static function contents(string $folder): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $relative = substr($file->getPathname(), strlen($folder) + 1);
            if ($file->isFile() && $relative !== 'composer.json' && !preg_match('#^(?:tests?|vendor|node_modules|\.[^/]*)(?:/|$)#i', $relative)) {
                $files[$relative] = (string) md5_file($file->getPathname());
            }
        }

        return $files;
    }

    /** @return list<string> the files the merge plugin adds to the app's composer.json, relative to the app */
    private static function merged(string $path): array
    {
        $config = self::read("{$path}/composer.json")['extra']['merge-plugin'] ?? [];
        $root = realpath($path);
        $files = [];
        foreach ([...(array) ($config['include'] ?? []), ...(array) ($config['require'] ?? [])] as $pattern) {
            foreach (is_string($pattern) && $root !== false ? glob("{$path}/" . ltrim($pattern, './')) ?: [] : [] as $file) {
                $real = realpath($file);
                if ($real !== false && str_starts_with($real, "{$root}/") && !str_starts_with($real, "{$root}/vendor/")) {
                    $files[] = substr($real, strlen($root) + 1);
                }
            }
        }

        return array_values(array_unique($files));
    }

    /** Changes what is inside "require" and "require-dev" only, so the rest of the file keeps its formatting. */
    private static function edit(string $file, \Closure $change): void
    {
        $text = (string) @file_get_contents($file);
        $new = preg_replace_callback('#("require(?:-dev)?"\s*:\s*\{)([^}]*)(\})#', static fn (array $m) => $m[1] . $change($m[2]) . $m[3], $text, 2);
        if (is_string($new) && $new !== $text && is_array(json_decode($new, true))) {
            file_put_contents($file, $new);
        }
    }

    /** @return array<string, mixed> */
    private static function read(string $file): array
    {
        $json = json_decode((string) @file_get_contents($file), true);

        return is_array($json) ? $json : [];
    }
}
