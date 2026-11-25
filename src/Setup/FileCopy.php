<?php

declare(strict_types=1);

namespace Gradus\Setup;

use Gradus\Upgrade\Shell;
use Gradus\Upgrade\UpgradeFailed;

/**
 * The working copy of a project that has no git: its files are copied (the project is only read) and git starts in
 * the copy only, with one commit of the project as it was. Everything an upgrade then does is a commit on top of it,
 * as with a cloned project.
 *
 * What git would normally keep out is left out, and so is what must never travel: installed packages, .env files,
 * database dumps, backups and archives, keys and certificates, storage/ (uploads, logs, caches), editor and deployment settings
 * (sftp-config.json, .vscode/sftp.json hold server passwords), symbolic links. The list is shown after the copy.
 */
final class FileCopy
{
    /** Folders left out wherever they are. */
    private const ANY_DIR = ['.git', 'node_modules', '.idea', '.vscode', '.fleet', '.history', '.svn', '.hg', '.gradus', '.gradus-brief', '__MACOSX'];

    /** Folders left out at these paths from the project's root: packages, and runtime data and uploads (storage/). */
    private const ROOT_DIR = ['vendor', 'storage', 'public/storage', 'bootstrap/cache'];

    /** Files left out by name (lower case). */
    private const NAMES = ['sftp-config.json', 'sftp-settings.json', '.ftpconfig', '.ftppass', '.remote-sync.json', 'deployment.xml', 'auth.json', '.npmrc', '.phpunit.result.cache', '.ds_store', 'thumbs.db', 'error_log', 'php_errorlog'];

    /** File endings left out (lower case): dumps, databases, backups, archives, keys, logs. */
    private const ENDINGS = ['.sql', '.sql.gz', '.sql.zip', '.sql.bz2', '.dump', '.sqlite', '.sqlite3', '.db', '.bak', '.backup', '.old', '.orig', '.swp',
        '.zip', '.tar', '.tar.gz', '.tgz', '.gz', '.bz2', '.rar', '.7z', '.pem', '.key', '.p12', '.pfx', '.crt', '.jks', '.log'];

    /** Bigger files are left out too (videos, exports): the copy is for code. */
    private const MAX_BYTES = 50 * 1024 * 1024;

    /** What the copy ignores in git (.git/info/exclude, never a file of the app): what init and upgrade add to it. */
    public const GIT_EXCLUDE = ['/vendor/', 'node_modules/', '.env', '.env.*', '!.env.*example*', '!.env.*sample*', '!.env.dist', '!.env.*template*', '/storage/',
        '/bootstrap/cache/*.php', '/public/storage', '/public/hot', '/database/upgrade-copy.sqlite', '.phpunit.result.cache', '.phpunit.cache/', '/.gradus/', '/.gradus-brief/'];

    /** Left out of the copy, project-relative, with the reason: [path => reason]. @var array<string, string> */
    public array $left = [];

    public int $copied = 0;

    public function __construct(private readonly Shell $shell = new Shell())
    {
    }

    /** Why a path is left out, or null to copy it. Public for the tests. */
    public static function leaveOut(string $relative, bool $dir, int $bytes = 0): ?string
    {
        $relative = str_replace('\\', '/', $relative);
        $name = strtolower(basename($relative));
        if ($dir) {
            if (in_array(basename($relative), self::ANY_DIR, true)) {
                return str_starts_with(basename($relative), '.') && !in_array(basename($relative), ['.gradus', '.gradus-brief'], true) ? 'editor or version-control folder' : 'installed packages or Gradus files';
            }
            if (in_array($relative, self::ROOT_DIR, true)) {
                return match ($relative) {
                    'vendor' => 'installed packages (composer install makes them again)',
                    'storage' => 'uploads, logs and caches (uploads can hold personal data; init makes the folders again)',
                    'public/storage' => 'link to uploaded files',
                    default => 'logs and caches',
                };
            }

            return null;
        }
        if ($name === '.env' || (str_starts_with($name, '.env.') && !self::isEnvTemplate($name))) {
            return 'environment file: credentials (init writes a safe .env)';
        }
        if (in_array($name, self::NAMES, true)) {
            return in_array($name, ['.phpunit.result.cache', '.ds_store', 'thumbs.db', 'error_log', 'php_errorlog'], true) ? 'cache or log' : 'deployment or registry credentials';
        }
        foreach (self::ENDINGS as $ending) {
            if (str_ends_with($name, $ending)) {
                return match (true) {
                    in_array($ending, ['.sql', '.sql.gz', '.sql.zip', '.sql.bz2', '.dump', '.sqlite', '.sqlite3', '.db'], true) => 'database dump or file (it can hold personal data)',
                    in_array($ending, ['.pem', '.key', '.p12', '.pfx', '.crt', '.jks'], true) => 'key or certificate',
                    $ending === '.log' => 'log',
                    default => 'backup or archive',
                };
            }
        }
        if ($bytes > self::MAX_BYTES) {
            return 'larger than 50 MB';
        }

        return null;
    }

    /** .env.example, .env.example.complete, .env.sample, .env.dist: templates, without values. */
    private static function isEnvTemplate(string $name): bool
    {
        return (bool) preg_match('/^\.env\.(.+\.)?(example|sample|dist|template)(\..+)?$/', $name);
    }

    /** Copies $source's files into $target (new or empty) and starts git there. Returns the copy's real path. */
    public function create(string $source, string $target): string
    {
        $source = rtrim((string) (realpath($source) ?: $source), '/');
        if (is_dir($target) && (glob(rtrim($target, '/') . '/{,.}[!.]*', GLOB_BRACE) ?: []) !== []) {
            throw new UpgradeFailed("{$target} exists and is not empty: choose another folder with --into.");
        }
        $real = realpath($target) ?: $target;
        if (str_starts_with(rtrim($real, '/') . '/', $source . '/')) {
            throw new UpgradeFailed("{$target} is inside the project: choose a folder outside it with --into.");
        }
        @mkdir($target, 0755, true);
        $target = rtrim((string) realpath($target), '/');
        $this->left = [];
        $this->copied = 0;
        $this->copyDir($source, $target, '');

        $git = fn (array $args) => $this->shell->mustRun(['git', ...$args], $target, 300);
        $git(['init', '--quiet']);
        $git(['symbolic-ref', 'HEAD', 'refs/heads/main']);
        @mkdir("{$target}/.git/info", 0755, true);
        file_put_contents("{$target}/.git/info/exclude", "# Written by gradus init: what the copy makes and git must not keep (the app's own files are not changed).\n" . implode("\n", self::GIT_EXCLUDE) . "\n", FILE_APPEND);
        $git(['add', '--all']);
        $identity = trim($this->shell->run(['git', 'config', 'user.email'], $target, 30)->output) !== '' ? [] : ['-c', 'user.name=gradus', '-c', 'user.email=gradus@localhost'];
        $git([...$identity, 'commit', '--quiet', '--allow-empty', '-m', "The project as it was, copied by gradus init\n\nThe project has no git: its files were copied (it is only read) and git started in this copy only.\nLeft out: " . count($this->left) . " path(s): installed packages, .env files, dumps, archives, keys, logs, editor and deployment settings."]);

        // Laravel's runtime folders (logs and caches were left out).
        foreach (['storage/framework/sessions', 'storage/framework/views', 'storage/framework/cache/data', 'storage/logs', 'storage/app/public', 'bootstrap/cache'] as $dir) {
            @mkdir("{$target}/{$dir}", 0775, true);
        }

        return $target;
    }

    private function copyDir(string $from, string $to, string $relative): void
    {
        foreach (scandir($from) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = "{$from}/{$item}";
            $rel = ltrim("{$relative}/{$item}", '/');
            if (is_link($path)) {
                $this->left[$rel] = 'symbolic link (not followed)';
                continue;
            }
            $dir = is_dir($path);
            $why = self::leaveOut($rel, $dir, $dir ? 0 : (int) @filesize($path));
            if ($why !== null) {
                $this->left[$rel] = $why;
                continue;
            }
            if ($dir) {
                @mkdir("{$to}/{$item}", 0755);
                $this->copyDir($path, "{$to}/{$item}", $rel);
            } elseif (is_readable($path)) {
                if (!@copy($path, "{$to}/{$item}")) {
                    throw new UpgradeFailed("Could not copy {$rel} into the working copy.");
                }
                @chmod("{$to}/{$item}", fileperms($path) & 0777);
                $this->copied++;
            } else {
                $this->left[$rel] = 'not readable';
            }
        }
    }
}
