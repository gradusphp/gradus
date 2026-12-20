<?php

declare(strict_types=1);

namespace Gradus\Setup;

use Gradus\Upgrade\Shell;
use Gradus\Upgrade\UpgradeFailed;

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
            throw new UpgradeFailed("{$source} is not a git repository: init clones a project with git; without git, init --without-git copies its files.");
        }
        if (is_dir($target) && (glob(rtrim($target, '/') . '/{,.}[!.]*', GLOB_BRACE) ?: []) !== []) {
            throw new UpgradeFailed("{$target} exists and is not empty: choose another folder with --into.");
        }
        $branch = trim($this->shell->mustRun(['git', 'rev-parse', '--abbrev-ref', 'HEAD'], $source, 30)->output);
        $this->shell->mustRun(['git', 'clone', '--quiet', '--no-hardlinks', '--branch', $branch, $source, $target], dirname($target) ?: '.', 600);
        $target = rtrim((string) realpath($target), '/');
        // The copy must never push to the project's remotes: the upgrade's branch stays local until a person moves it.
        foreach (array_filter(explode("\n", trim($this->shell->run(['git', 'remote'], $target, 30)->output))) as $remote) {
            $this->shell->run(['git', 'remote', 'set-url', '--push', $remote, 'DISABLED-by-gradus'], $target, 30);
        }
        // composer.lock is what makes the starting point reproducible: copied when the project keeps it out of git.
        if (!is_file("{$target}/composer.lock") && is_file("{$source}/composer.lock")) {
            copy("{$source}/composer.lock", "{$target}/composer.lock");
        }
        // Compiled caches kept in git: with a cached config the copy would not read its own .env, and so use the
        // project's database. Gone before anything runs.
        foreach (glob("{$target}/bootstrap/cache/*.php") ?: [] as $compiled) {
            unlink($compiled);
        }
        // Laravel's runtime folders, which git does not keep when the project has no .gitkeep in them.
        foreach (['storage/framework/sessions', 'storage/framework/views', 'storage/framework/cache/data', 'storage/logs', 'storage/app/public', 'bootstrap/cache'] as $dir) {
            @mkdir("{$target}/{$dir}", 0775, true);
        }
        // Built front-end assets are left out of git, yet pages need them (Mix's manifest, Vite's build): the
        // project's build, as it is. Generated files, not secrets.
        $public = ltrim(\Gradus\Project\PublicFolder::of($source) . '/', '/');
        foreach (["{$public}build", "{$public}mix-manifest.json"] as $asset) {
            if (file_exists("{$source}/{$asset}") && !file_exists("{$target}/{$asset}")) {
                $this->shell->run(['cp', '-R', "{$source}/{$asset}", "{$target}/{$asset}"], $target, 300);
            }
        }
        $this->ignoreCaseClashes($target);

        return $target;
    }

    /**
     * Two tracked files whose names differ only by case (README.md, readme.md) are one file on a Mac or on Windows:
     * git reports a change nobody made, forever. Told to leave them alone, the copy is clean.
     */
    private function ignoreCaseClashes(string $target): void
    {
        $byName = [];
        foreach (array_filter(explode("\0", $this->shell->run(['git', 'ls-files', '-z'], $target, 60)->output)) as $file) {
            $byName[mb_strtolower($file)][] = $file;
        }
        foreach ($byName as $files) {
            // On a file system that tells them apart both exist, each with its own content.
            if (count($files) > 1 && fileinode("{$target}/{$files[0]}") === fileinode("{$target}/{$files[1]}")) {
                $this->shell->run(['git', 'update-index', '--skip-worktree', '--', ...$files], $target, 30);
            }
        }
    }
}
