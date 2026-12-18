<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

final class BladeFiles
{
    /** @return iterable<string, string> relative path => absolute path of every Blade template, sorted */
    public static function in(string $projectPath): iterable
    {
        $found = [];
        foreach (\Gradus\Project\AppFolders::with($projectPath, ['resources/views']) as $directory) {
            if (!is_dir("{$projectPath}/{$directory}")) {
                continue;
            }
            foreach (\Gradus\Project\AppFolders::files("{$projectPath}/{$directory}") as $file) {
                if ($file->isFile() && str_ends_with($file->getFilename(), '.blade.php')) {
                    $found[substr($file->getPathname(), strlen($projectPath) + 1)] = $file->getPathname();
                }
            }
        }
        ksort($found);

        return $found;
    }
}
