<?php

declare(strict_types=1);

namespace LaravelUpgrader\Project;

/** Which of the app's files use an installed package: its PSR-4/PSR-0 namespaces and its Laravel facade aliases. Read-only. */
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
        if ($needles === []) {
            return [];
        }
        $files = [];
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
                        break;
                    }
                }
            }
        }
        sort($files);

        return $files;
    }
}
