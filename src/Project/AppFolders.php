<?php

declare(strict_types=1);

namespace Gradus\Project;

/**
 * Where the app keeps its own code. Besides Laravel's folders, apps built from modules autoload others from
 * composer.json (packages/Webkul/Admin/src, Modules/, LibreNMS/, src/) or keep them as packages of their own (LocalModules): the same code, with the same changes to make.
 */
final class AppFolders
{
    private const STANDARD = ['app', 'bootstrap', 'config', 'database', 'resources', 'routes', 'storage', 'tests', 'public'];

    /** @return list<string> folders with the app's code outside Laravel's own, relative to the app */
    public static function modules(string $path): array
    {
        $json = json_decode((string) @file_get_contents("{$path}/composer.json"), true);
        $folders = [];
        foreach ((array) ($json['autoload']['psr-4'] ?? []) as $dirs) {
            foreach ((array) $dirs as $dir) {
                $dir = trim((string) preg_replace('#^\./#', '', (string) $dir), '/');
                $first = explode('/', $dir)[0];
                if ($dir === '' || $dir === '.' || str_contains($dir, '..') || in_array($first, [...self::STANDARD, 'vendor', 'node_modules'], true) || !is_dir("{$path}/{$dir}")) {
                    continue;
                }
                $folders[] = self::realCase($path, $dir);
            }
        }
        $folders = array_values(array_unique([...$folders, ...array_values(LocalModules::all($path))]));
        sort($folders);

        // A folder inside another one of the list is already there.
        return array_values(array_filter(array_unique($folders), static fn (string $f) => array_filter($folders, static fn (string $o) => str_starts_with($f, "{$o}/")) === []));
    }

    /**
     * The folder as the disk names it: composer.json may say Modules/ for modules/, which a Mac or Windows accepts and
     * git, asked to commit Modules/…, does not.
     */
    public static function realCase(string $path, string $relative): string
    {
        $real = [];
        $at = $path;
        foreach (explode('/', $relative) as $segment) {
            $found = $segment;
            if (!file_exists("{$at}/{$segment}") || !in_array($segment, scandir($at) ?: [], true)) {
                foreach (scandir($at) ?: [] as $entry) {
                    if (strcasecmp($entry, $segment) === 0) {
                        $found = $entry;
                        break;
                    }
                }
            }
            $real[] = $found;
            $at .= "/{$found}";
        }

        return implode('/', $real);
    }

    /**
     * The folders a check looks in, and the app's modules when it looks at the app's code, migrations or views.
     *
     * @param list<string> $directories
     * @return list<string>
     */
    public static function with(string $path, array $directories): array
    {
        $folders = array_intersect($directories, ['app', 'database', 'resources/views']) === []
            ? $directories
            : [...$directories, ...self::modules($path)];

        // As the disk names them, once: "Modules" and "modules" are one folder on a Mac, and git knows only one of them.
        return array_values(array_unique(array_map(static fn (string $d) => is_dir("{$path}/{$d}") ? self::realCase($path, $d) : $d, $folders)));
    }

    /** Every file below a folder, without the vendor/ and node_modules/ a module may carry. @return iterable<\SplFileInfo> */
    public static function files(string $root): iterable
    {
        $own = new \RecursiveCallbackFilterIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            static fn (\SplFileInfo $f) => !$f->isDir() || !in_array($f->getFilename(), ['vendor', 'node_modules'], true) || str_contains($f->getPathname(), '/resources/views/'));

        return new \RecursiveIteratorIterator($own);
    }
}
