<?php

declare(strict_types=1);

namespace LaravelUpgrader\Setup;

use LaravelUpgrader\Upgrade\Shell;
use LaravelUpgrader\Upgrade\UpgradeFailed;

/**
 * Makes the copy an upgrade works on, from the real project, which is only read: a local git clone (the branch it is
 * on, its history), composer.lock when git does not track it, and nothing else. The real .env, editor deployment
 * files (sftp-config.json) and anything untracked stay where they are. Pushing from the copy is disabled.
 */
final class WorkingCopy
{
    public function __construct(private readonly Shell $shell = new Shell())
    {
    }

    public function create(string $source, string $target): string
    {
        $source = rtrim((string) (realpath($source) ?: $source), '/');
        if (!is_dir("{$source}/.git")) {
            throw new UpgradeFailed("{$source} is not a git repository: init copies a project with git (commit it first, even locally).");
        }
        if (is_dir($target) && (glob(rtrim($target, '/') . '/{,.}[!.]*', GLOB_BRACE) ?: []) !== []) {
            throw new UpgradeFailed("{$target} exists and is not empty: choose another folder with --into.");
        }
        $branch = trim($this->shell->mustRun(['git', 'rev-parse', '--abbrev-ref', 'HEAD'], $source, 30)->output);
        $this->shell->mustRun(['git', 'clone', '--quiet', '--no-hardlinks', '--branch', $branch, $source, $target], dirname($target) ?: '.', 600);
        $target = rtrim((string) realpath($target), '/');
        // The copy must never push to the project's remotes: the upgrade's branch stays local until a person moves it.
        foreach (array_filter(explode("\n", trim($this->shell->run(['git', 'remote'], $target, 30)->output))) as $remote) {
            $this->shell->run(['git', 'remote', 'set-url', '--push', $remote, 'DISABLED-by-laravel-upgrader'], $target, 30);
        }
        // composer.lock is what makes the starting point reproducible: copied when the project keeps it out of git.
        if (!is_file("{$target}/composer.lock") && is_file("{$source}/composer.lock")) {
            copy("{$source}/composer.lock", "{$target}/composer.lock");
        }
        // Laravel's runtime folders, which git does not keep when the project has no .gitkeep in them.
        foreach (['storage/framework/sessions', 'storage/framework/views', 'storage/framework/cache/data', 'storage/logs', 'storage/app/public', 'bootstrap/cache'] as $dir) {
            @mkdir("{$target}/{$dir}", 0775, true);
        }
        // Built front-end assets are left out of git, yet pages need them (Mix's manifest, Vite's build): the
        // project's build, as it is. Generated files, not secrets.
        foreach (['public/build', 'public/mix-manifest.json'] as $asset) {
            if (file_exists("{$source}/{$asset}") && !file_exists("{$target}/{$asset}")) {
                $this->shell->run(['cp', '-R', "{$source}/{$asset}", "{$target}/{$asset}"], $target, 300);
            }
        }

        return $target;
    }
}
