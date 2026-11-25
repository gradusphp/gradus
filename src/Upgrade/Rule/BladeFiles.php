<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

final class BladeFiles
{
    /** @return iterable<string, string> relative path => absolute path of every Blade template, sorted */
    public static function in(string $projectPath): iterable
    {
        $found = [];
        $root = "{$projectPath}/resources/views";
        if (is_dir($root)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->isFile() && str_ends_with($file->getFilename(), '.blade.php')) {
                    $found[substr($file->getPathname(), strlen($projectPath) + 1)] = $file->getPathname();
                }
            }
        }
        ksort($found);

        return $found;
    }
}
