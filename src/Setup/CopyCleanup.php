<?php

declare(strict_types=1);

namespace Gradus\Setup;

use Gradus\Upgrade\Shell;
use Gradus\Upgrade\UpgradeFailed;
use Symfony\Component\Process\Process;

/**
 * What removing a working copy would lose, and the removal itself. The copy is the only place an upgrade lives until
 * its branch is fetched into the project (or, for a project without git, written out by gradus export), so nothing is
 * removed while a commit of the copy is missing from both, a change is not committed, or a stash is kept, unless the
 * owner says to discard it.
 */
final class CopyCleanup
{
    /** Branches whose last commit the project does not have: [branch => what to run]. @var array<string, string> */
    public array $unsaved = [];

    /** Files changed or added in the copy and not committed. @var list<string> */
    public array $uncommitted = [];

    public bool $stashed = false;

    /** The database cleanup drops: the one init created, never the project's. */
    public ?string $database = null;

    public ?string $source = null;

    /** Whether the project has git (else an upgrade is kept with gradus export). */
    public bool $projectGit = false;

    public function __construct(public readonly string $copy, private readonly Shell $shell = new Shell())
    {
    }

    /** Looks at the copy; throws when it is not a folder init made (cleanup never removes anything else). */
    public function inspect(): self
    {
        $entry = WorkingCopies::entry($this->copy);
        if ($entry === null || !is_dir("{$this->copy}/.git")) {
            throw new UpgradeFailed("{$this->copy} is not a working copy made by gradus init: cleanup only removes those.");
        }
        $this->source = is_string($entry['source'] ?? null) && is_dir((string) $entry['source']) ? (string) $entry['source'] : null;
        $this->projectGit = $this->source !== null && is_dir("{$this->source}/.git");
        $exported = is_array($entry['exported'] ?? null) ? $entry['exported'] : [];
        self::assertRemovable($this->copy, $this->source);

        $git = fn (array $args, string $dir) => $this->shell->run(['git', ...$args], $dir, 60);
        // Tracked changes and new files git would add (ignored ones, .env and .gradus/, are the copy's own).
        $status = $git(['status', '--porcelain', '--untracked-files=normal'], $this->copy)->output;
        $this->uncommitted = array_values(array_filter(array_map(static fn (string $l) => trim(substr($l, 3)), explode("\n", rtrim($status)))));
        $this->stashed = trim($git(['stash', 'list'], $this->copy)->output) !== '';

        foreach (array_filter(explode("\n", trim($git(['for-each-ref', '--format=%(refname:short) %(objectname)', 'refs/heads'], $this->copy)->output))) as $line) {
            [$branch, $sha] = explode(' ', $line, 2);
            // Without git in the project, its start branch is the project as it was (one commit), which it still has.
            if (!$this->projectGit && $branch === ($entry['startBranch'] ?? null) && trim($git(['rev-list', '--count', $sha], $this->copy)->output) === '1') {
                continue;
            }
            // Kept in the project, or written out by gradus export at this very commit.
            if (!$this->projectHas($sha) && !(($exported['branch'] ?? null) === $branch && ($exported['commit'] ?? null) === $sha)) {
                $this->unsaved[$branch] = $this->projectGit ? "git fetch {$this->copy} {$branch}:{$branch}" : "gradus export {$this->copy} --branch={$branch}";
            }
        }

        $database = $entry['database'] ?? null;
        if (is_array($database) && ($database['createdByInit'] ?? false) === true && is_string($database['name'] ?? null)) {
            $own = $this->source !== null ? (CopyEnvironment::read("{$this->source}/.env")['DB_DATABASE'] ?? '') : '';
            // Never the project's database, whatever the files say.
            if ($database['name'] !== '' && $database['name'] !== $own) {
                $this->database = $database['name'];
            }
        }

        return $this;
    }

    /** Nothing would be lost: every commit is in the project, nothing uncommitted, no stash. */
    public function safe(): bool
    {
        return $this->unsaved === [] && $this->uncommitted === [] && !$this->stashed;
    }

    /** Drops the copy's database, with the credentials in the copy's .env (read before the folder goes). */
    public function dropDatabase(): void
    {
        if ($this->database === null) {
            return;
        }
        $env = CopyEnvironment::read("{$this->copy}/.env");
        $client = (new \Symfony\Component\Process\ExecutableFinder())->find('mysql') ?? (new \Symfony\Component\Process\ExecutableFinder())->find('mariadb')
            ?? throw new UpgradeFailed("mysql not found in PATH: drop the database {$this->database} by hand.");
        $process = new Process(
            [$client, '--host=' . ($env['DB_HOST'] ?? '127.0.0.1'), '--port=' . ($env['DB_PORT'] ?? '3306'), '--user=' . ($env['DB_USERNAME'] ?? 'root'), '-e', 'DROP DATABASE IF EXISTS `' . str_replace('`', '``', $this->database) . '`'],
            null,
            ['MYSQL_PWD' => $env['DB_PASSWORD'] ?? ''],
            null,
            120,
        );
        \Gradus\Console\Activity::run($process, "Dropping the database {$this->database}", private: true);
        if (!$process->isSuccessful()) {
            throw new UpgradeFailed("The database {$this->database} could not be dropped: " . trim($process->getErrorOutput()));
        }
    }

    /** Removes the copy's folder (symbolic links are removed, never followed). */
    public function removeFolder(): void
    {
        self::assertRemovable($this->copy, $this->source);
        self::remove($this->copy);
        WorkingCopies::forget($this->copy);
    }

    /** The folder must be a copy init made, and never the project, a parent of it, the home folder or a root. */
    public static function assertRemovable(string $copy, ?string $source): void
    {
        $real = realpath($copy);
        $home = realpath((string) (getenv('HOME') ?: getenv('USERPROFILE') ?: '')) ?: null;
        if ($real === false || !is_file("{$real}/.gradus/copy.json")
            || substr_count(trim(str_replace('\\', '/', $real), '/'), '/') < 1
            || $real === $home
            || ($source !== null && (realpath($source) === $real || str_starts_with((realpath($source) ?: $source) . '/', $real . '/')))) {
            throw new UpgradeFailed("Refusing to remove {$copy}: it is not a working copy made by gradus init, or it holds the project.");
        }
    }

    private function projectHas(string $sha): bool
    {
        if ($this->source === null || !$this->projectGit) {
            return false;
        }
        if (!$this->shell->run(['git', 'cat-file', '-e', "{$sha}^{commit}"], $this->source, 30)->ok()) {
            return false;
        }

        // The commit must be on a branch or tag of the project, not only lying in its object store.
        return trim($this->shell->run(['git', 'for-each-ref', '--contains', $sha, '--format=%(refname)', 'refs/heads', 'refs/tags', 'refs/remotes'], $this->source, 60)->output) !== '';
    }

    private static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @chmod($path, 0666);
            if (!@unlink($path)) {
                throw new UpgradeFailed("Could not remove {$path}.");
            }

            return;
        }
        foreach (scandir($path) ?: [] as $item) {
            if ($item !== '.' && $item !== '..') {
                self::remove("{$path}/{$item}");
            }
        }
        if (!@rmdir($path)) {
            throw new UpgradeFailed("Could not remove {$path}.");
        }
    }
}
