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
            preg_split('/\R/', trim($this->git(['status', '--porcelain', '--untracked-files=no'])->output)) ?: [],
            static fn (string $line) => $line !== '',
        );
        if ($dirty !== []) {
            throw new UpgradeFailed("The working tree has uncommitted changes:\n  " . implode("\n  ", array_slice($dirty, 0, 10)) . "\nCommit or stash them first.");
        }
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

    /** New files to include in the next commit (a local fork of a package). @param list<string> $paths */
    public function add(array $paths): void
    {
        if ($paths !== []) {
            $this->mustGit(['add', '--', ...$paths]);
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
        return $this->shell->run(['git', ...$this->identity(), ...$args], $this->path, 120);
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
