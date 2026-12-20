<?php

declare(strict_types=1);

namespace Gradus\Project;

/**
 * Reads a Laravel project from disk without executing any of its code.
 */
final class ProjectInspector
{
    public function inspect(string $path): Project
    {
        $path = rtrim(realpath($path) ?: $path, '/');
        $composerFile = "{$path}/composer.json";

        if (!is_file($composerFile)) {
            throw new \InvalidArgumentException("No composer.json found in {$path}");
        }

        $composer = self::readJson($composerFile);
        $laravelConstraint = $composer['require']['laravel/framework'] ?? null;
        if ($laravelConstraint === null) {
            throw new \InvalidArgumentException("{$path} does not require laravel/framework: not a Laravel application.");
        }

        $lockFile = "{$path}/composer.lock";
        $lock = is_file($lockFile) ? self::readJson($lockFile) : [];
        $locked = self::lockedVersions($lock);
        $devOnly = array_values(array_map(static fn (array $p) => (string) $p['name'], $lock['packages-dev'] ?? []));

        $dependencies = [];
        foreach (['require' => false, 'require-dev' => true] as $section => $dev) {
            foreach (LocalModules::requirements($path, $dev) as $name => $constraint) {
                if ($dev && isset($dependencies[$name])) {
                    continue; // a module needs it: not only for development
                }
                $dependencies[$name] = new Dependency($name, (string) $constraint, $locked[$name] ?? null, $dev);
            }
        }

        $laravelInstalled = $locked['laravel/framework'] ?? null;

        return new Project(
            path: $path,
            phpConstraint: (string) ($composer['require']['php'] ?? '*'),
            laravelConstraint: (string) $laravelConstraint,
            laravelInstalled: $laravelInstalled,
            laravelMajor: self::majorOf($laravelInstalled ?? (string) $laravelConstraint),
            dependencies: $dependencies,
            hasLockFile: $locked !== [],
            // Laravel 11 moved middleware/exception config into bootstrap/app.php and dropped these classes.
            usesLegacySkeleton: is_file("{$path}/app/Http/Kernel.php") || is_file("{$path}/app/Console/Kernel.php"),
            phpFileCount: self::countFiles(["{$path}/app", "{$path}/routes", "{$path}/config", "{$path}/database"], '/\.php$/'),
            realTestCount: self::countRealTests("{$path}/tests"),
            autoloadedFileCount: count($composer['autoload']['files'] ?? []),
            devOnlyPackages: $devOnly,
            indirectPhpConstraints: self::indirectPhpConstraints($lock, $dependencies),
            localPackages: self::localPackages($path, $composer, $lock ?? []),
        );
    }

    /**
     * Names of the packages composer.json's repositories provide: "path" repositories (their composer.json, globs
     * allowed), inline "package" definitions, and the VCS repositories the lock installs a package from (the app's fork
     * of a package that Packagist also has, or a private one).
     *
     * @return list<string>
     */
    private static function localPackages(string $path, array $composer, array $lock = []): array
    {
        $names = [];
        $plain = static fn (string $url): string => strtolower((string) preg_replace(['#^[a-z+]+://(?:[^@/]+@)?#i', '#^[^@/]+@([^:/]+):#', '#(?:\.git)?/?$#'], ['', '$1/', ''], $url));
        $sources = [];
        foreach ([...($lock['packages'] ?? []), ...($lock['packages-dev'] ?? [])] as $package) {
            $sources[$plain((string) ($package['source']['url'] ?? ''))][] = (string) $package['name'];
        }
        unset($sources['']);
        foreach ((array) ($composer['repositories'] ?? []) as $repository) {
            if (!is_array($repository)) {
                continue;
            }
            if (($repository['type'] ?? null) === 'path' && is_string($repository['url'] ?? null)) {
                $url = str_starts_with($repository['url'], '/') ? $repository['url'] : "{$path}/{$repository['url']}";
                foreach (glob(rtrim($url, '/') . '/composer.json') ?: [] as $file) {
                    $name = self::readJson($file)['name'] ?? null;
                    if (is_string($name)) {
                        $names[] = $name;
                    }
                }
            } elseif (in_array($repository['type'] ?? null, ['vcs', 'git', 'github', 'gitlab', 'bitbucket', 'git-bitbucket'], true) && is_string($repository['url'] ?? null)) {
                $names = [...$names, ...($sources[$plain($repository['url'])] ?? [])];
            } elseif (($repository['type'] ?? null) === 'package') {
                foreach (isset($repository['package']['name']) ? [$repository['package']] : (array) ($repository['package'] ?? []) as $package) {
                    if (is_string($package['name'] ?? null)) {
                        $names[] = $package['name'];
                    }
                }
            }
        }

        return array_values(array_unique($names));
    }

    /** @return array<string, string> package name → normalized version ("10.48.25") */
    /**
     * Packages that came in through other packages: the audit does not see them in composer.json,
     * yet one capped at an old PHP (phpoffice/phpspreadsheet 1.x: "<8.5") blocks the PHP upgrade.
     *
     * @param array<string, Dependency> $direct
     * @return array<string, array{version: string, php: string, requiredBy: list<string>}>
     */
    private static function indirectPhpConstraints(array $lock, array $direct): array
    {
        $packages = array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []);
        $result = [];
        foreach ($packages as $package) {
            $name = (string) ($package['name'] ?? '');
            $php = $package['require']['php'] ?? null;
            if ($name === '' || isset($direct[$name]) || !is_string($php)) {
                continue;
            }
            $requiredBy = [];
            foreach ($packages as $other) {
                if (isset($other['require'][$name])) {
                    $requiredBy[] = (string) $other['name'];
                }
            }
            $result[$name] = ['version' => ltrim((string) ($package['version'] ?? ''), 'v'), 'php' => $php, 'requiredBy' => $requiredBy];
        }

        return $result;
    }

    private static function lockedVersions(array $lock): array
    {
        $versions = [];
        foreach (array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []) as $package) {
            $versions[$package['name']] = ltrim((string) $package['version'], 'v');
        }

        return $versions;
    }

    /** "^10.0" → 10, "10.48.25" → 10, "~9.2|^10" → 9 (the lowest major the constraint mentions). */
    public static function majorOf(string $versionOrConstraint): int
    {
        if (!preg_match_all('/(\d+)(?:\.\d+)*/', $versionOrConstraint, $m)) {
            throw new \InvalidArgumentException("Cannot read a version from '{$versionOrConstraint}'");
        }

        return min(array_map('intval', $m[1]));
    }

    private static function countFiles(array $dirs, string $pattern): int
    {
        $count = 0;
        foreach ($dirs as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if (preg_match($pattern, $file->getFilename())) {
                    $count++;
                }
            }
        }

        return $count;
    }

    /** Test files excluding the ExampleTest stubs every new Laravel app ships with. */
    private static function countRealTests(string $testsDir): int
    {
        if (!is_dir($testsDir)) {
            return 0;
        }

        $count = 0;
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($testsDir, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $name = $file->getFilename();
            if (str_ends_with($name, 'Test.php') && $name !== 'ExampleTest.php') {
                $count++;
            }
        }

        return $count;
    }

    private static function readJson(string $file): array
    {
        return json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
    }
}
