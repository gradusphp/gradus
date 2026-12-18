<?php

declare(strict_types=1);

namespace Gradus\Setup;

/**
 * Built front-end assets pages cannot do without: Laravel throws when Vite's or Mix's manifest is missing, so every
 * page that uses it answers 500 and the baseline verifies nothing. Building runs the project's own scripts: it is
 * the owner's to do, in the project, and init copies the result.
 */
final class FrontEndBuild
{
    /** What to say when the copy has no build and its views ask for one; null when all is well. */
    public static function missing(string $path): ?string
    {
        $views = "{$path}/resources/views";
        $folder = \Gradus\Project\PublicFolder::of($path) ?: '.';
        $public = "{$path}/{$folder}";
        $vite = (glob("{$path}/vite.config.*") ?: []) !== [] && !is_file("{$public}/build/manifest.json")
            && !is_file("{$public}/build/.vite/manifest.json") && !is_file("{$public}/hot") && self::uses($views, '/@vite\s*\(\s*[^,()]*(\[[^\]]*\])?\s*\)/');
        $built = (glob("{$public}/build/{manifest.json,.vite/manifest.json}", GLOB_BRACE) ?: []) !== [];
        $mix = !$vite && !$built && is_file("{$path}/webpack.mix.js") && !is_file("{$public}/mix-manifest.json") && self::uses($views, '/\bmix\s*\(/');
        if (!$vite && !$mix) {
            return null;
        }

        return 'The front-end is not built (no ' . ($vite ? "{$folder}/build/manifest.json" : "{$folder}/mix-manifest.json")
            . '): pages that load it answer 500, and then nothing about them can be compared. Build it in the project (npm ci && npm run '
            . ($vite ? 'build' : 'production') . '), then run init again: the build is copied.';
    }

    private static function uses(string $dir, string $pattern): bool
    {
        if (!is_dir($dir)) {
            return false;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (str_ends_with($file->getFilename(), '.blade.php') && preg_match($pattern, (string) file_get_contents($file->getPathname()))) {
                return true;
            }
        }

        return false;
    }
}
