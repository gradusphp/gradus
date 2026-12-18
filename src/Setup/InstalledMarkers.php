<?php

declare(strict_types=1);

namespace Gradus\Setup;

/**
 * Apps with a web installer leave a small file in storage/ once installed (storage/installed, storage/install.lock).
 * It is out of git, and without it every page of the copy redirects to the installer: the baseline would record
 * nothing else.
 */
final class InstalledMarkers
{
    private const FILES = ['storage/installed', 'storage/install.lock', 'storage/installed.lock', 'storage/app/installed', 'storage/app/database_created'];

    /** @return list<string> the markers copied */
    public static function copy(string $source, string $target): array
    {
        $copied = [];
        foreach (self::FILES as $file) {
            // A marker, not a document: anything larger is something else.
            if (!is_file("{$source}/{$file}") || is_file("{$target}/{$file}") || filesize("{$source}/{$file}") > 4096) {
                continue;
            }
            @mkdir(dirname("{$target}/{$file}"), 0775, true);
            if (copy("{$source}/{$file}", "{$target}/{$file}")) {
                $copied[] = $file;
            }
        }
        if ($copied !== [] && is_dir("{$target}/.git/info")) {
            file_put_contents("{$target}/.git/info/exclude", "\n/" . implode("\n/", $copied) . "\n", FILE_APPEND);
        }

        return $copied;
    }
}
