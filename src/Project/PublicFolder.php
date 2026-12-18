<?php

declare(strict_types=1);

namespace Gradus\Project;

/** The folder the web server points at: public/, unless the app says otherwise. */
final class PublicFolder
{
    /** Relative to the app ("public", "html"), or "" when index.php is in the root (apps made for shared hosting). */
    public static function of(string $path): string
    {
        $path = rtrim($path, '/');
        if (is_file("{$path}/public/index.php")) {
            return 'public';
        }
        if (is_file("{$path}/index.php")) {
            return '';
        }
        // An app that renamed it (LibreNMS: html/): the folder whose index.php starts Laravel.
        foreach (glob("{$path}/*/index.php") ?: [] as $file) {
            if (str_contains((string) file_get_contents($file), 'bootstrap/app.php')) {
                return basename(dirname($file));
            }
        }

        return 'public';
    }
}
