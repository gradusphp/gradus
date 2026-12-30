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
        [$named, $global] = self::listedClasses("{$path}/vendor/{$package}", $json);
        $needles = [...$needles, ...$named];
        $needles = array_values(array_filter($needles, static fn (string $n) => strlen($n) > 3));
        [$needles, $own] = self::withoutSharedNamespaces($path, $package, $json, $needles);
        [$patterns, $configs] = self::traces("{$path}/vendor/{$package}", $json);
        $patterns = [...$patterns, ...$own];
        if (($uses = \Gradus\Upgrade\PackageReplacement::all()[$package]->uses ?? null) !== null) {
            $patterns[] = "/{$uses}/";
        }
        if ($global !== []) {
            $patterns[] = '/(?<![\w\\\\$>:])\\\\?(?:' . implode('|', array_map('preg_quote', $global)) . ')(?=::|\s*\(|\s*;|\s+as\b)/';
        }
        if ($needles === [] && $patterns === [] && $configs === []) {
            return [];
        }
        $files = array_values(array_filter(array_map(static fn (string $c) => "config/{$c}", $configs), static fn (string $f) => is_file("{$path}/{$f}")));
        foreach (AppFolders::with($path, self::DIRS) as $dir) {
            if (!is_dir("{$path}/{$dir}")) {
                continue;
            }
            foreach (AppFolders::files("{$path}/{$dir}") as $file) {
                if (!$file->isFile() || !str_ends_with($file->getFilename(), '.php')) {
                    continue;
                }
                $code = self::withoutGroupedImports((string) file_get_contents($file->getPathname()));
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

    /**
     * A namespace whose folder another installed package fills too says nothing (laravel/legacy-factories has a few classes in
     * Illuminate\Database\Eloquent, where every model of the app has its parent): there, only the package's own classes count.
     *
     * @param array<string, mixed> $json its composer.json
     * @param list<string> $needles
     * @return array{list<string>, list<string>} the needles that are only its own, and patterns for the classes in the others
     */
    private static function withoutSharedNamespaces(string $path, string $package, array $json, array $needles): array
    {
        $patterns = [];
        foreach ((array) ($json['autoload']['psr-4'] ?? []) as $prefix => $dirs) {
            $namespace = trim((string) $prefix, '\\');
            if (!in_array($namespace, $needles, true) || !self::isFilledByAnother($path, $package, $namespace)) {
                continue;
            }
            $classes = [];
            $folders = [];
            foreach ((array) $dirs as $dir) {
                $root = rtrim("{$path}/vendor/{$package}/{$dir}", '/');
                foreach (is_dir($root) ? AppFolders::files($root) : [] as $file) {
                    if ($file->isFile() && $file->getExtension() === 'php') {
                        $class = str_replace('/', '\\', substr($file->getPathname(), strlen($root) + 1, -4));
                        $classes[] = $class;
                        for ($folder = $class; ($end = strrpos($folder, '\\')) !== false;) {
                            $folder = substr($folder, 0, $end);
                            $folders[$folder] = true;
                        }
                    }
                }
            }
            if ($classes === []) {
                continue;
            }
            $needles = array_values(array_diff($needles, [$namespace]));
            // Imported whole (use Acme\Forms; use Acme\Forms\Fields;), or a function of it: which class it is for does not show.
            $quoted = preg_quote($namespace, '/');
            $patterns[] = '/^\s*use\s+(?:function\s+\\\\?' . $quoted . '\\\\|\\\\?' . $quoted . '(?:' . implode('|', array_map(static fn (string $f) => preg_quote("\\{$f}", '/'), array_keys($folders ?: ['?' => true]))) . ')?\s*(?:;|\s+as\s))/m';
            foreach (array_chunk($classes, 200) as $chunk) {
                $patterns[] = '/(?<!\w)' . preg_quote($namespace, '/') . '\\\\(?:' . implode('|', array_map(static fn (string $c) => preg_quote($c, '/'), $chunk)) . ')(?![\w\\\\])/';
            }
        }

        return [$needles, $patterns];
    }

    private static function isFilledByAnother(string $path, string $package, string $namespace): bool
    {
        $lock = json_decode((string) @file_get_contents("{$path}/composer.lock"), true) ?: [];
        foreach ([...$lock['packages'] ?? [], ...$lock['packages-dev'] ?? []] as $other) {
            foreach ($other['name'] === $package ? [] : (array) ($other['autoload']['psr-4'] ?? []) as $prefix => $dirs) {
                if ((string) $prefix !== '' && str_starts_with("{$namespace}\\", (string) $prefix)) {
                    $folder = str_replace('\\', '/', substr("{$namespace}\\", strlen((string) $prefix)));
                    foreach ((array) $dirs as $dir) {
                        if (is_dir(rtrim(rtrim("{$path}/vendor/{$other['name']}/{$dir}", '/') . "/{$folder}", '/'))) {
                            return true;
                        }
                    }
                }
            }
        }

        return false;
    }

    /** use A\{B, C\D as E}; written as one import for each. */
    private static function withoutGroupedImports(string $code): string
    {
        return (string) preg_replace_callback('/^([ \t]*use\s+(?:function\s+|const\s+)?)([\w\\\\]+\\\\)\{([^}]*)\}\s*;/m', static fn (array $m): string => implode("\n",
            array_map(static fn (string $name) => $m[1] . $m[2] . trim($name) . ';', array_filter(explode(',', $m[3]), static fn (string $n) => trim($n) !== ''))), $code);
    }

    /**
     * The installed packages the app does not require itself, with the namespaces they bring.
     *
     * @return array<string, array{version: string, dev: bool, namespaces: list<string>}>
     */
    public static function indirect(string $path): array
    {
        $direct = LocalModules::requirements($path) + LocalModules::requirements($path, dev: true) + LocalModules::all($path);
        $lock = json_decode((string) @file_get_contents("{$path}/composer.lock"), true) ?: [];
        $found = [];
        foreach (['packages' => false, 'packages-dev' => true] as $section => $dev) {
            foreach ($lock[$section] ?? [] as $package) {
                $name = (string) $package['name'];
                if (isset($direct[$name])) {
                    continue;
                }
                $autoload = $package['autoload'] ?? [];
                $found[$name] = ['version' => ltrim((string) $package['version'], 'v'), 'dev' => $dev, 'namespaces' => array_values(array_filter(self::namespaces($autoload), static fn (string $ns) => strlen($ns) > 4 && str_ends_with($ns, '\\')))];
            }
        }

        return $found;
    }

    /**
     * The namespaces a package brings. PSR-0 names often have no backslash at the end (Laracasts\Flash).
     *
     * @param array<string, mixed> $autoload
     * @return list<string>
     */
    private static function namespaces(array $autoload): array
    {
        $old = array_map(static fn ($ns) => str_contains(trim((string) $ns, '\\'), '\\') ? trim((string) $ns, '\\') . '\\' : (string) $ns, array_keys($autoload['psr-0'] ?? []));

        return array_values(array_unique([...array_map('strval', array_keys($autoload['psr-4'] ?? [])), ...$old]));
    }

    private const REMOVED = '.gradus/removed-packages.json';

    /** Before a package the owner chose to remove goes: the namespaces its classes are in. */
    public static function rememberRemoved(string $path, string $package): void
    {
        $lock = json_decode((string) @file_get_contents("{$path}/composer.lock"), true) ?: [];
        $file = "{$path}/" . self::REMOVED;
        $removed = json_decode((string) @file_get_contents($file), true) ?: [];
        foreach ([...$lock['packages'] ?? [], ...$lock['packages-dev'] ?? []] as $locked) {
            if ($locked['name'] === $package) {
                $autoload = $locked['autoload'] ?? [];
                $removed[$package] = ['version' => (string) $locked['version'], 'dev' => false, 'namespaces' => array_values(array_filter(self::namespaces($autoload), static fn (string $ns) => strlen($ns) > 4 && str_ends_with($ns, '\\'))), 'aliases' => []];
                $classes = array_map(static fn ($class) => ltrim((string) $class, '\\'), (array) ($locked['extra']['laravel']['aliases'] ?? []));
                $classes += array_filter(self::aliasesOfTheApp($path),
                    static fn (string $class) => array_filter($removed[$package]['namespaces'], static fn (string $ns) => str_starts_with($class, $ns)) !== []);
                $removed[$package]['aliases'] = array_map('strval', array_keys($classes));
                $removed[$package]['classes'] = $classes;
            }
        }
        @mkdir(dirname($file), 0700, true);
        file_put_contents($file, json_encode($removed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /** @return array<string, list<string>>|null every installed package => its namespaces; null without a readable composer.lock */
    public static function installedNamespaces(string $path): ?array
    {
        $lock = json_decode((string) @file_get_contents("{$path}/composer.lock"), true);
        if (!is_array($lock)) {
            return null;
        }
        $installed = [];
        foreach ([...$lock['packages'] ?? [], ...$lock['packages-dev'] ?? []] as $package) {
            $installed[(string) $package['name']] = array_values(array_filter(self::namespaces($package['autoload'] ?? []), static fn (string $namespace) => $namespace !== ''));
        }

        return $installed;
    }

    /**
     * The packages removed that way whose classes the app's code still uses. Its published config file does not count
     * (nobody reads it any more), nor does an import nothing in the file refers to.
     *
     * @return array<string, list<string>> package => files
     */
    public static function stillUsingRemoved(string $path): array
    {
        $removed = json_decode((string) @file_get_contents("{$path}/" . self::REMOVED), true) ?: [];
        $using = [];
        foreach ($removed === [] ? [] : self::lost($path, $removed) as $package => $files) {
            $using[$package] = array_values(array_filter($files, static function (string $file) use ($path, $removed, $package): bool {
                if (str_starts_with($file, 'config/')) {
                    return false;
                }

                return self::codeUses((string) file_get_contents("{$path}/{$file}"), $removed[$package]);
            }));
        }

        // Facades called by their global alias (\Nexmo::message()), which no namespace shows. Not a name that is somebody
        // else's by now: the package that replaced it, or one that has that very class.
        $taken = $removed === [] ? [] : self::aliasesNow($path);
        foreach ($removed as $package => $data) {
            $data['aliases'] = array_values(array_filter($data['aliases'] ?? [], static fn (string $alias) => !isset($taken[$alias])
                || (($taken[$alias] === ($data['classes'][$alias] ?? null) || array_filter($data['namespaces'], static fn (string $ns) => str_starts_with($taken[$alias], $ns)) !== [])
                    && !self::isProvided($path, $taken[$alias]))));
            foreach (($data['aliases'] ?? []) === [] || self::isInstalled($path, (string) $package) ? [] : AppFolders::with($path, ['app', 'routes', 'database', 'resources/views', 'src']) as $dir) {
                foreach (is_dir("{$path}/{$dir}") ? AppFolders::files("{$path}/{$dir}") : [] as $file) {
                    if ($file->isFile() && str_ends_with($file->getFilename(), '.php')
                        && self::codeUses((string) file_get_contents($file->getPathname()), ['aliases' => $data['aliases'], 'classes' => $data['classes'] ?? [], 'own' => $data['namespaces'] ?? []])) {
                        $using[$package][] = substr($file->getPathname(), strlen($path) + 1);
                    }
                }
            }
            $using[$package] = array_values(array_unique($using[$package] ?? []));
        }

        return array_filter($using);
    }

    /** Whether a piece of the app's code (its imports included) uses a package removed that way. */
    public static function usesRemoved(string $path, string $package, string $code): bool
    {
        $removed = json_decode((string) @file_get_contents("{$path}/" . self::REMOVED), true) ?: [];

        return isset($removed[$package]) && self::codeUses($code, $removed[$package]);
    }

    /** @param array{namespaces?: list<string>, aliases?: list<string>, classes?: array<string, string>, own?: list<string>} $removed own: its namespaces, only to tell its classes from others' */
    private static function codeUses(string $code, array $removed): bool
    {
        $code = self::withoutComments($code);
        foreach ($removed['namespaces'] ?? [] as $namespace) {
            $name = preg_quote(rtrim($namespace, '\\'), '/');
            preg_match_all('/^\s*use\s+\\\\?' . $name . '\\\\([\w\\\\]+?)(?:\s+as\s+(\w+))?\s*;/m', $code, $imports, PREG_SET_ORDER);
            $rest = (string) preg_replace('/^\s*use\s+\\\\?' . $name . '\\\\[^;]+;/m', '', $code);
            if (preg_match('/(?<![\w\\\\])\\\\?' . $name . '\\\\/', $rest)) {
                return true;
            }
            foreach ($imports as $import) {
                $short = $import[2] ?? substr((string) strrchr('\\' . $import[1], '\\'), 1);
                if (preg_match('/(?<![\w\\\\$>])' . preg_quote($short, '/') . '\b/', $rest)) {
                    return true;
                }
            }
        }
        foreach ($removed['aliases'] ?? [] as $alias) {
            // A file that imports a class of that name from somewhere else means that one (PragmaRX\Countries\Package\Countries
            // where the removed package had a Countries facade): only \Countries:: is still the alias.
            $slash = self::importsAnother($code, $alias, (string) ($removed['classes'][$alias] ?? ''), $removed['own'] ?? $removed['namespaces'] ?? []) ? '\\\\' : '\\\\?';
            if (preg_match('/(?<![\w\\\\$>])' . $slash . preg_quote($alias, '/') . '::/', $code)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the file's imports give the short name to somebody else's class (use A\B\Name; use A\B as Name; use A\{Name}).
     *
     * @param string $facade the class the removed package gave that name to
     * @param list<string> $own the removed package's namespaces
     */
    private static function importsAnother(string $code, string $short, string $facade, array $own): bool
    {
        preg_match_all('/^\s*use\s+(?!function\b|const\b)([^;(]+);/m', $code, $imports);
        foreach ($imports[1] as $import) {
            [$prefix, $names] = preg_match('/^(.*)\{(.*)\}\s*$/s', $import, $group) ? [$group[1], $group[2]] : ['', $import];
            foreach (explode(',', $names) as $name) {
                [$class, $as] = [...preg_split('/\s+as\s+/i', trim($name)) ?: [], null];
                $class = ltrim(trim($prefix) . $class, '\\');
                $removed = $class === $facade || array_filter($own, static fn (string $ns) => str_starts_with($class, $ns)) !== [];
                if (!$removed && str_contains($class, '\\') && ($as ?? substr((string) strrchr($class, '\\'), 1)) === $short) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The short names config/app.php gives to classes ('Nexmo' => Nexmo\Laravel\Facade\Nexmo::class), as older apps do.
     *
     * @return array<string, string> alias => class
     */
    private static function aliasesOfTheApp(string $path): array
    {
        $code = self::withoutComments((string) @file_get_contents("{$path}/config/app.php"));
        preg_match_all('/[\'"](\w+)[\'"]\s*=>\s*[\'"]?\\\\{0,2}([A-Za-z_][\w\\\\]*)(?:::class|[\'"])/', $code, $m, PREG_SET_ORDER);

        return array_column(array_map(static fn (array $a) => [$a[1], str_replace('\\\\', '\\', $a[2])], $m), 1, 0);
    }

    /** @return array<string, string> alias => class, of the app and of the packages installed now */
    private static function aliasesNow(string $path): array
    {
        $lock = json_decode((string) @file_get_contents("{$path}/composer.lock"), true) ?: [];
        $aliases = self::aliasesOfTheApp($path);
        foreach ([...$lock['packages'] ?? [], ...$lock['packages-dev'] ?? []] as $package) {
            $aliases += array_map(static fn ($class) => ltrim((string) $class, '\\'), (array) ($package['extra']['laravel']['aliases'] ?? []));
        }

        return $aliases;
    }

    /** Whether an installed package has the class (Illuminate's Model, whose namespace laravel/legacy-factories shares). */
    private static function isProvided(string $path, string $class): bool
    {
        $lock = json_decode((string) @file_get_contents("{$path}/composer.lock"), true) ?: [];
        foreach ([...$lock['packages'] ?? [], ...$lock['packages-dev'] ?? []] as $package) {
            foreach (['psr-4', 'psr-0'] as $standard) {
                foreach ($package['autoload'][$standard] ?? [] as $prefix => $dirs) {
                    if (!str_starts_with($class, (string) $prefix)) {
                        continue;
                    }
                    $file = str_replace('\\', '/', $standard === 'psr-4' ? substr($class, strlen((string) $prefix)) : $class) . '.php';
                    foreach ((array) $dirs as $dir) {
                        if (is_file(rtrim("{$path}/vendor/{$package['name']}/{$dir}", '/') . "/{$file}")) {
                            return true;
                        }
                    }
                }
            }
        }

        return false;
    }

    private static function isInstalled(string $path, string $package): bool
    {
        $lock = json_decode((string) @file_get_contents("{$path}/composer.lock"), true) ?: [];

        return in_array($package, array_column([...$lock['packages'] ?? [], ...$lock['packages-dev'] ?? []], 'name'), true);
    }

    /**
     * Packages that came with another one, that the app's code uses, and that an update took away (Laravel Excel, which
     * Yajra's buttons required until a later major).
     *
     * @param array<string, array{version: string, dev: bool, namespaces: list<string>}> $before as given by indirect()
     * @return array<string, list<string>> package => the app's files that use it
     */
    public static function lost(string $path, array $before): array
    {
        $lock = json_decode((string) @file_get_contents("{$path}/composer.lock"), true) ?: [];
        $provided = [];
        foreach ([...$lock['packages'] ?? [], ...$lock['packages-dev'] ?? []] as $package) {
            unset($before[$package['name']]);
            foreach (array_keys((array) ($package['replace'] ?? [])) as $replaced) {
                unset($before[$replaced]);
            }
            $autoload = $package['autoload'] ?? [];
            $provided = [...$provided, ...self::namespaces($autoload)];
        }
        $needles = [];
        foreach ($before as $name => $package) {
            foreach (array_diff($package['namespaces'], $provided) as $namespace) {
                $needles[$namespace] = $name;
            }
        }
        $used = [];
        foreach ($needles === [] ? [] : AppFolders::with($path, self::DIRS) as $dir) {
            if (!is_dir("{$path}/{$dir}")) {
                continue;
            }
            foreach (AppFolders::files("{$path}/{$dir}") as $file) {
                if (!$file->isFile() || !str_ends_with($file->getFilename(), '.php')) {
                    continue;
                }
                $code = null;
                foreach ($needles as $namespace => $name) {
                    $code ??= self::withoutComments((string) file_get_contents($file->getPathname()));
                    if (preg_match('/(?<![\w\\\\])\\\\?' . preg_quote($namespace, '/') . '/', str_replace('\\\\', '\\', $code))) {
                        $used[$name][] = substr($file->getPathname(), strlen($path) + 1);
                    }
                }
            }
        }
        $used = array_map(static fn (array $files) => array_values(array_unique($files)), $used);

        return $used;
    }

    /**
     * Laravel loads its service provider by itself: it can act (routes, middleware, macros) without any file naming it.
     * Not when it is deferred: then it waits for somebody to ask for what it provides.
     */
    public static function loadsItself(string $path, string $package): bool
    {
        $json = json_decode((string) @file_get_contents("{$path}/vendor/{$package}/composer.json"), true);

        foreach ((array) ($json['extra']['laravel']['providers'] ?? []) as $provider) {
            $name = substr((string) strrchr('\\' . $provider, '\\'), 1);
            $code = '';
            foreach (['src', 'src/*', 'lib', '.'] as $sub) {
                $code .= implode('', array_map(static fn (string $f) => (string) file_get_contents($f), glob("{$path}/vendor/{$package}/{$sub}/{$name}.php") ?: []));
            }
            // Artisan commands are there without anybody asking (laravel/tinker).
            if (!preg_match('/\$defer\s*=\s*true\b|implements[^{]*\bDeferrableProvider\b/', $code) || str_contains($code, '->commands(')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Classes of a package that autoloads them file by file (older ones): no namespace in composer.json tells them.
     *
     * @param array<string, mixed> $json its composer.json
     * @return array{list<string>, list<string>} full names, and names without a namespace
     */
    private static function listedClasses(string $dir, array $json): array
    {
        $files = [];
        foreach ([...(array) ($json['autoload']['files'] ?? []), ...(array) ($json['autoload']['classmap'] ?? [])] as $entry) {
            $at = rtrim("{$dir}/{$entry}", '/');
            if (is_file($at)) {
                $files[] = $at;
            } elseif (is_dir($at)) {
                foreach (AppFolders::files($at) as $file) {
                    if ($file->isFile() && $file->getExtension() === 'php' && !preg_match('#/tests?/#i', $file->getPathname())) {
                        $files[] = $file->getPathname();
                    }
                }
            }
        }
        $named = $global = [];
        foreach (array_slice($files, 0, 1000) as $file) {
            $code = (string) file_get_contents($file);
            $namespace = preg_match('/^\s*(?:<\?php\s+)?namespace\s+([\w\\\\]+)\s*[;{]/m', $code, $m) ? $m[1] : null;
            preg_match_all('/^\s*(?:(?:abstract|final|readonly)\s+)*(?:class|interface|trait|enum)\s+(\w{4,})/m', $code, $m);
            foreach ($m[1] as $class) {
                $namespace !== null ? $named[] = "{$namespace}\\{$class}" : $global[] = $class;
            }
        }

        return [array_values(array_unique($named)), array_values(array_unique($global))];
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

    private static function withoutComments(string $code): string
    {
        $out = '';
        foreach (\PhpToken::tokenize($code) as $token) {
            $out .= $token->is([T_COMMENT, T_DOC_COMMENT]) ? ' ' : $token->text;
        }

        return $out;
    }
}
