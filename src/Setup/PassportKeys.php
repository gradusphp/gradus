<?php

declare(strict_types=1);

namespace Gradus\Setup;

use Gradus\Upgrade\Shell;

/**
 * Laravel Passport's encryption keys (storage/oauth-*.key), which git does not keep: without them even
 * `artisan route:list` can fail ("Unable to read key from file"). The copy gets a new pair of its own: the
 * project's private key signs real access tokens and stays where it is.
 */
final class PassportKeys
{
    private const FILES = ['storage/oauth-private.key', 'storage/oauth-public.key'];

    /** True when the app uses Passport and has no keys in its default place. */
    public static function missing(string $path): bool
    {
        if (!is_dir("{$path}/vendor/laravel/passport")) {
            return false;
        }
        foreach (self::FILES as $file) {
            if (is_file("{$path}/{$file}")) {
                return false;
            }
        }

        return true;
    }

    /** Creates the copy's keys when they are missing. Null when there was nothing to do; otherwise what happened. */
    public static function create(string $path, string $php, Shell $shell = new Shell()): ?string
    {
        if (!self::missing($path)) {
            return null;
        }
        self::ignore($path, $shell);
        // No --force: keys the app reads from a place of its own are never overwritten.
        $result = $shell->run([$php, 'artisan', 'passport:keys', '--no-interaction', '--no-ansi'], $path, 120);
        if (!self::missing($path)) {
            // Passport up to 11 writes them readable by all, and 13 refuses them so.
            \Gradus\Upgrade\Rule\PassportKeyPermissionsRule::protect($path);

            return 'Passport: new encryption keys made for the copy (the project\'s are not copied, so access tokens it issued do not work here).';
        }

        return str_contains($result->output, 'already exist')
            ? 'Passport: the app reads its encryption keys from a place of its own, left as it is.'
            : "Passport: could not make encryption keys for the copy (php artisan passport:keys):\n" . $result->tail(10);
    }

    /** An app whose .gitignore does not name the keys must not get them committed on the upgrade's branch. */
    private static function ignore(string $path, Shell $shell): void
    {
        $exclude = "{$path}/.git/info/exclude";
        if (!is_dir(dirname($exclude))) {
            return;
        }
        foreach (self::FILES as $file) {
            if (!$shell->run(['git', 'check-ignore', '-q', $file], $path, 30)->ok()) {
                file_put_contents($exclude, "\n/{$file}\n", FILE_APPEND);
            }
        }
    }
}
