<?php

declare(strict_types=1);

namespace Gradus\Upgrade;

/**
 * The upgrade only ever works on a new local branch: it never pushes, pulls, fetches or touches remotes.
 */
final class GitWorkspace
{
    private ?bool $hasIdentity = null;

    public function __construct(private readonly string $path, private readonly Shell $shell)
    {
    }

    public function assertReady(): void
    {
        if (!$this->git(['rev-parse', '--is-inside-work-tree'])->ok()) {
            throw new UpgradeFailed("{$this->path} is not a git repository: every upgrade step becomes a commit you can review or revert. Make a working copy with gradus init (--without-git copies a project that has no git).");
        }
        $dirty = array_filter(
            preg_split('/(?>\r\n|\n|\r)/', trim($this->git(['status', '--porcelain', '--untracked-files=no'])->output)) ?: [],
            static fn (string $line) => $line !== '',
        );
        if ($dirty !== []) {
            throw new UpgradeFailed("The working tree has uncommitted changes:\n  " . implode("\n  ", array_slice($dirty, 0, 10)) . "\nCommit or stash them first.");
        }
    }

    /** The commit the branch is on now. */
    public function head(): string
    {
        return trim($this->git(['rev-parse', 'HEAD'])->output);
    }

    public function currentBranch(): string
    {
        return trim($this->git(['rev-parse', '--abbrev-ref', 'HEAD'])->output);
    }

    public function branchExists(string $branch): bool
    {
        return $this->git(['rev-parse', '--verify', '--quiet', "refs/heads/{$branch}"])->ok();
    }

    public function createBranch(string $branch): void
    {
        $this->mustGit(['checkout', '-b', $branch]);
    }

    public function isTracked(string $file): bool
    {
        return $this->git(['ls-files', '--error-unmatch', $file])->ok();
    }

    public function hasChanges(): bool
    {
        return trim($this->git(['status', '--porcelain', '--untracked-files=no'])->output) !== '';
    }

    /**
     * vendor/ kept in git (shared hosting, old deploys) would make every Composer run a change of thousands of files:
     * out of git in this copy, in a commit of its own. The files stay on disk. False when it was not tracked.
     */
    public function untrackVendor(): bool
    {
        if (trim($this->git(['ls-files', '--', 'vendor'])->output) === '') {
            return false;
        }
        $this->mustGit(['rm', '-r', '--quiet', '--cached', '--', 'vendor']);
        $ignore = (string) @file_get_contents("{$this->path}/.gitignore");
        if (!preg_match('#^/?vendor/?\s*$#m', $ignore)) {
            file_put_contents("{$this->path}/.gitignore", rtrim($ignore) . "\n/vendor/\n");
        }
        $this->mustGit(['add', '--force', '--', '.gitignore']);
        $this->commit("vendor/ out of git: Composer installs it from composer.lock\n\nServers that got vendor/ from git must run composer install.");

        return true;
    }

    /**
     * Laravel's compiled caches kept in git (bootstrap/cache: config, routes, packages): the routes of the old version
     * would break the upgraded app wherever the branch is merged. Out of git, in a commit of its own. False when none was.
     */
    public function untrackCompiledCaches(): bool
    {
        $files = array_values(array_filter(
            explode("\0", $this->git(['ls-files', '-z', '--', 'bootstrap/cache'])->output),
            static fn (string $f) => $f !== '' && !str_starts_with(basename($f), '.'),
        ));
        if ($files === []) {
            return false;
        }
        $this->mustGit(['rm', '--quiet', '--cached', '--', ...$files]);
        $ignore = (string) @file_get_contents("{$this->path}/.gitignore");
        file_put_contents("{$this->path}/.gitignore", ltrim(rtrim($ignore) . "\n/bootstrap/cache/*\n!/bootstrap/cache/.gitignore\n!/bootstrap/cache/.gitkeep\n"));
        $this->mustGit(['add', '--force', '--', '.gitignore']);
        $this->commit("bootstrap/cache out of git: Laravel writes it on every server\n\nServers that used the cached config or routes run php artisan optimize after the deploy.");

        return true;
    }

    /**
     * Files of storage/ that are in git and that the app rewrites while it runs (a cached list, a settings file): git
     * leaves them alone in this copy. So for bootstrap/cache, which Composer's scripts write again at every install, for a .env kept in git: the copy has its own. And for a file the app deletes when
     * it first runs (LinkStack's INSTALLING marker): putting it back would start its installer again. @return list<string>
     */
    public function ignoreRuntimeChanges(): array
    {
        $files = array_values(array_unique(array_filter([
            ...explode("\0", $this->git(['diff', '--name-only', '-z', '--diff-filter=M', '--', 'storage', 'bootstrap/cache', '.env'])->output),
            ...explode("\0", $this->git(['diff', '--name-only', '-z', '--diff-filter=D', '--', '.', ':!vendor'])->output),
        ])));
        if ($files !== []) {
            $this->mustGit(['update-index', '--skip-worktree', '--', ...$files]);
        }

        return $files;
    }

    /**
     * Files of public/ that are in git and that Composer's scripts published again while the copy was made (Filament's
     * assets): back to what the project has. The upgrade's own installs publish those of the new version, and commit them.
     *
     * @return list<string>
     */
    public function restorePublishedAssets(): array
    {
        $files = array_values(array_filter(explode("\0", $this->git(['diff', '--name-only', '-z', '--diff-filter=MD', '--', 'public'])->output)));
        if ($files !== []) {
            $this->mustGit(['checkout', '--', ...$files]);
        }

        return $files;
    }

    /** Files git does not know and no ignore rule names. @return list<string> */
    public function newFiles(): array
    {
        return array_values(array_filter(explode("\0", $this->git(['ls-files', '--others', '--exclude-standard', '-z'])->output)));
    }

    /** New files to include in the next commit (a local fork of a package), also where .gitignore names their folder. @param list<string> $paths */
    public function add(array $paths): void
    {
        if ($paths !== []) {
            $this->mustGit(['add', '--force', '--', ...$paths]);
        }
    }

    /** @param list<string> $paths files to add (forced, so a gitignored composer.lock can be tracked), or [] for tracked changes */
    public function commit(string $message, array $paths = []): ?string
    {
        if ($paths !== []) {
            $this->mustGit(['add', '--force', '--', ...$paths]);
        } else {
            $this->mustGit(['add', '--update']);
        }
        if (!$this->git(['diff', '--cached', '--quiet'])->ok()) {
            // With paths, only those: anything else already staged (a leftover of an earlier attempt) stays out.
            $this->mustGit(['commit', '--quiet', '--no-verify', '-m', $message, ...($paths !== [] ? ['--', ...$paths] : [])]);

            return trim($this->git(['rev-parse', '--short', 'HEAD'])->output);
        }

        return null;
    }

    /** @param list<string> $args */
    private function git(array $args): ShellResult
    {
        // An editor or a git client open on the copy refreshes its status now and then, and holds the index for a moment.
        for ($try = 0; ; $try++) {
            $result = $this->shell->run(['git', ...$this->identity(), ...$args], $this->path, 120);
            if ($result->ok() || $try >= 20 || !str_contains($result->output . $result->errorOutput, 'index.lock')) {
                return $result;
            }
            usleep(500_000);
        }
    }

    /** @param list<string> $args */
    private function mustGit(array $args): ShellResult
    {
        $result = $this->git($args);
        if (!$result->ok()) {
            throw new UpgradeFailed("git {$args[0]} failed:\n" . $result->tail());
        }

        return $result;
    }

    /** Commits use the developer's identity; a fallback only when none is configured. */
    private function identity(): array
    {
        $this->hasIdentity ??= trim($this->shell->run(['git', 'config', 'user.email'], $this->path, 30)->output) !== '';

        return $this->hasIdentity ? [] : ['-c', 'user.name=gradus', '-c', 'user.email=gradus@localhost'];
    }
}
