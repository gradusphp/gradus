<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

final class PhpFiles
{
    /**
     * @param list<string> $directories relative to the project
     * @return iterable<string, string> relative path => absolute path, sorted
     */
    public static function in(string $projectPath, array $directories): iterable
    {
        $found = [];
        foreach (\Gradus\Project\AppFolders::with($projectPath, $directories) as $directory) {
            $root = "{$projectPath}/{$directory}";
            if (!is_dir($root)) {
                continue;
            }
            foreach (\Gradus\Project\AppFolders::files($root) as $file) {
                if ($file->isFile() && str_ends_with($file->getFilename(), '.php')) {
                    $found[substr($file->getPathname(), strlen($projectPath) + 1)] = $file->getPathname();
                }
            }
        }
        ksort($found);

        return $found;
    }
}
