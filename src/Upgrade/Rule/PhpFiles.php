<?php

declare(strict_types=1);

namespace LaravelUpgrader\Upgrade\Rule;

final class PhpFiles
{
    /**
     * @param list<string> $directories relative to the project
     * @return iterable<string, string> relative path => absolute path, sorted
     */
    public static function in(string $projectPath, array $directories): iterable
    {
        $found = [];
        foreach ($directories as $directory) {
            $root = "{$projectPath}/{$directory}";
            if (!is_dir($root)) {
                continue;
            }
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if ($file->isFile() && str_ends_with($file->getFilename(), '.php')) {
                    $found[substr($file->getPathname(), strlen($projectPath) + 1)] = $file->getPathname();
                }
            }
        }
        ksort($found);

        return $found;
    }
}
