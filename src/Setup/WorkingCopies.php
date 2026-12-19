<?php

declare(strict_types=1);

namespace Gradus\Setup;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Which folders are working copies made by init, and which project each one copies. A shell cannot be moved into the
 * copy when init ends, so the commands that follow guard against the real project instead: run on a project that has
 * a copy, they work on the copy and say so; upgrade refuses a folder that is not a copy at all.
 *
 * Kept in the copy (.gradus/copy.json) and in the user's config (~/.config/gradus/copies.json), never in the
 * project, which init only reads.
 */
final class WorkingCopies
{
    /** Records a copy made by init. */
    public static function remember(string $source, string $copy, string $php, ?string $registry = null): void
    {
        $entry = ['source' => self::real($source), 'copy' => self::real($copy), 'php' => $php, 'created' => date(DATE_ATOM)];
        // Called again as init goes on: what an earlier call recorded (the database it created) is kept.
        $entry += array_diff_key(self::entry($copy) ?? [], $entry);
        @mkdir("{$entry['copy']}/.gradus", 0700, true);
        \Gradus\Baseline\TestUser::keepOutOfGit($entry['copy']);
        file_put_contents("{$entry['copy']}/.gradus/copy.json", json_encode($entry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

        $registry ??= self::registryFile();
        if ($registry === null) {
            return;
        }
        @mkdir(dirname($registry), 0700, true);
        self::change($registry, static fn (array $all) => [...array_filter($all, static fn (array $e) => ($e['copy'] ?? '') !== $entry['copy']), $entry]);
    }

    /**
     * Reads the list, changes it and writes it, one run of Gradus at a time: two that read it together would each write
     * back a list without the other's copy.
     *
     * @param callable(list<array<string, mixed>>): array<array<string, mixed>> $change
     */
    private static function change(string $registry, callable $change): void
    {
        $lock = @fopen("{$registry}.lock", 'c');
        if ($lock !== false) {
            flock($lock, LOCK_EX);
        }
        try {
            $partial = "{$registry}." . getmypid() . '.part';
            file_put_contents($partial, json_encode(array_values($change(self::load($registry))), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
            rename($partial, $registry);
        } finally {
            if ($lock !== false) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /** What init recorded in the copy (.gradus/copy.json), or null for a folder init did not make. @return array<string, mixed>|null */
    public static function entry(string $copy): ?array
    {
        $file = self::real($copy) . '/.gradus/copy.json';
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return is_array($data) ? $data : null;
    }

    /** The database init created for the copy (MySQL/MariaDB): cleanup may drop it, and only it. */
    public static function recordDatabase(string $copy, string $driver, string $name): void
    {
        $entry = self::entry($copy);
        if ($entry === null) {
            return;
        }
        $entry['database'] = ['driver' => $driver, 'name' => $name, 'createdByInit' => true];
        file_put_contents(self::real($copy) . '/.gradus/copy.json', json_encode($entry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    }

    /** The project has no git: the copy's files were copied and its git is its own (cleanup and upgrade say export). */
    public static function recordWithoutGit(string $copy): void
    {
        $entry = self::entry($copy);
        if ($entry === null) {
            return;
        }
        $entry['projectGit'] = false;
        $entry['startBranch'] = 'main';
        file_put_contents(self::real($copy) . '/.gradus/copy.json', json_encode($entry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    }

    /** The PHP version the copy runs on now (its vendor/ is installed for it): recorded when an upgrade ends. */
    public static function recordPhp(string $copy, string $php): void
    {
        $entry = self::entry($copy);
        if ($entry === null || $php === '') {
            return;
        }
        $entry['currentPhp'] = $php;
        file_put_contents(self::real($copy) . '/.gradus/copy.json', json_encode($entry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    }

    /**
     * The PHP version the copy runs on now: after the steps an unfinished upgrade has done, else the one an upgrade
     * ended on, else the one init set the copy up with. Null for a folder init did not make.
     */
    public static function currentPhp(string $copy): ?string
    {
        if (($state = \Gradus\Upgrade\UpgradeState::load(self::real($copy))) !== null) {
            return $state->phpAfterDone();
        }
        $entry = self::entry($copy);
        $php = (string) ($entry['currentPhp'] ?? $entry['php'] ?? '');

        return $php !== '' ? $php : null;
    }

    /**
     * The PHP binary that runs the copy's app: --php-binary when given, else the one for the copy's current version
     * (an old app's copy still runs on its old PHP, whatever `php` is on PATH), else `php`.
     */
    public static function phpBinary(string $copy, ?string $given, ?\Gradus\Upgrade\PhpBinaries $binaries = null): string
    {
        if ($given !== null && $given !== '') {
            return $given;
        }
        $version = self::currentPhp($copy);
        if ($version === null) {
            return 'php';
        }
        try {
            return ($binaries ?? new \Gradus\Upgrade\PhpBinaries(new \Gradus\Upgrade\Shell()))->for($version);
        } catch (\Gradus\Upgrade\UpgradeFailed) {
            return 'php';
        }
    }

    /** The branch the copy was made from (the upgrade starts there). */
    public static function recordStartBranch(string $copy, string $branch): void
    {
        $entry = self::entry($copy);
        if ($entry === null || $branch === '' || $branch === 'HEAD') {
            return;
        }
        $entry['startBranch'] = $branch;
        file_put_contents(self::real($copy) . '/.gradus/copy.json', json_encode($entry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    }

    /** gradus export wrote $commit of $branch into $folder: cleanup takes it as kept. */
    public static function recordExport(string $copy, string $branch, string $commit, string $folder): void
    {
        $entry = self::entry($copy);
        if ($entry === null) {
            return;
        }
        $entry['exported'] = ['branch' => $branch, 'commit' => $commit, 'folder' => $folder, 'at' => date(DATE_ATOM)];
        file_put_contents(self::real($copy) . '/.gradus/copy.json', json_encode($entry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    }

    /** Whether the copy's project has git (copies made before this was recorded: yes). */
    public static function projectHasGit(string $copy): bool
    {
        return (self::entry($copy)['projectGit'] ?? true) !== false;
    }

    /** Removes a copy from the user's registry (cleanup). */
    public static function forget(string $copy, ?string $registry = null): void
    {
        $registry ??= self::registryFile();
        if ($registry === null || !is_file($registry)) {
            return;
        }
        $copy = self::real($copy);
        self::change($registry, static fn (array $all) => array_filter($all, static fn (array $e) => ($e['copy'] ?? '') !== $copy));
    }

    /** A folder Gradus works in: made by init, or one with a recorded baseline (a copy prepared by hand). */
    public static function isCopy(string $path): bool
    {
        $path = self::real($path);
        self::migrateLegacy($path);

        return is_file("{$path}/.gradus/copy.json") || is_file("{$path}/.gradus/baseline/baseline.json");
    }

    /** The newest existing copy of a project, or null. */
    public static function copyOf(string $source, ?string $registry = null): ?string
    {
        $source = self::real($source);
        $registry ??= self::registryFile();
        $entries = $registry !== null ? self::load($registry) : [];
        foreach ($entries as $e) {
            if (($e['source'] ?? '') === $source && is_string($e['copy'] ?? null)) {
                self::migrateLegacy($e['copy']);
            }
        }
        self::migrateLegacy("{$source}-upgrade");
        $found = array_filter($entries, static fn (array $e) => ($e['source'] ?? '') === $source && is_file(($e['copy'] ?? '') . '/.gradus/copy.json'));
        usort($found, static fn (array $a, array $b) => strcmp((string) $b['created'], (string) $a['created']));
        if ($found !== []) {
            return (string) $found[0]['copy'];
        }
        // The default place, for a copy whose registry entry is gone (another HOME, a cleaned config).
        $default = "{$source}-upgrade/.gradus/copy.json";
        if (is_file($default) && (json_decode((string) file_get_contents($default), true)['source'] ?? null) === $source) {
            return "{$source}-upgrade";
        }

        return null;
    }

    /**
     * Run on a project that has a working copy, a command works on the copy instead, and says so. Called first by the
     * commands that take the copy's path ($argument, or the option of that name).
     */
    public static function redirect(InputInterface $input, OutputInterface $output, string $argument = 'path', bool $option = false): void
    {
        $given = (string) ($option ? $input->getOption($argument) : $input->getArgument($argument));
        if ($given === '' || !is_dir($given) || self::isCopy($given)) {
            return;
        }
        $copy = self::copyOf($given);
        if ($copy === null) {
            return;
        }
        $option ? $input->setOption($argument, $copy) : $input->setArgument($argument, $copy);
        // On stderr: a report printed to stdout (audit -f json) stays valid.
        $notice = $output instanceof \Symfony\Component\Console\Output\ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $notice->writeln("<comment>" . self::real($given) . " is the real project, which Gradus only reads: working on its copy, {$copy}</comment>");
        $notice->writeln('');
    }

    /** ~/.config/gradus/copies.json (or the platform's equivalent); null without a home folder. */
    public static function registryFile(): ?string
    {
        $base = getenv('XDG_CONFIG_HOME') ?: (getenv('HOME') ? getenv('HOME') . '/.config' : (getenv('APPDATA') ?: null));

        return $base !== null ? "{$base}/gradus/copies.json" : null;
    }

    /**
     * Gradus was called Lockstep before its first release: a working copy made then keeps its files in .lockstep/.
     * They move once to .gradus/, only in a folder that was a working copy (copy.json or a baseline), never in a project.
     */
    public static function migrateLegacy(string $path): void
    {
        $path = self::real($path);
        self::migrateLegacyBaselineUser($path);
        if (file_exists("{$path}/.gradus") || !(is_file("{$path}/.lockstep/copy.json") || is_file("{$path}/.lockstep/baseline/baseline.json"))) {
            return;
        }
        if (!@rename("{$path}/.lockstep", "{$path}/.gradus")) {
            return;
        }
        if (is_dir("{$path}/.lockstep-brief") && !file_exists("{$path}/.gradus-brief")) {
            @rename("{$path}/.lockstep-brief", "{$path}/.gradus-brief");
        }
        \Gradus\Baseline\TestUser::keepOutOfGit($path);
    }

    /** A baseline recorded under the old name signs in as the old test user: it is the same user, under Gradus's name. */
    private static function migrateLegacyBaselineUser(string $path): void
    {
        foreach (["{$path}/.gradus/baseline/baseline.json", "{$path}/.lockstep/baseline/baseline.json"] as $file) {
            $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            if (!is_array($data) || ($data['login']['username'] ?? null) !== 'lockstep@sandbox.invalid') {
                continue;
            }
            $data['login']['username'] = \Gradus\Baseline\TestUser::EMAIL;
            if (($data['login']['alternate_username'] ?? null) === 'lockstep') {
                $data['login']['alternate_username'] = \Gradus\Baseline\TestUser::USERNAME;
            }
            file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        }
    }

    /** The user's config folder from before the rename (~/.config/lockstep) becomes ~/.config/gradus, once. */
    public static function migrateLegacyConfig(): void
    {
        $base = getenv('XDG_CONFIG_HOME') ?: (getenv('HOME') ? getenv('HOME') . '/.config' : (getenv('APPDATA') ?: null));
        if ($base !== null && is_dir("{$base}/lockstep") && !file_exists("{$base}/gradus")) {
            @rename("{$base}/lockstep", "{$base}/gradus");
        }
    }

    /** @return list<array<string, string>> */
    private static function load(string $registry): array
    {
        $data = is_file($registry) ? json_decode((string) file_get_contents($registry), true) : [];

        return is_array($data) ? array_values(array_filter($data, 'is_array')) : [];
    }

    private static function real(string $path): string
    {
        return rtrim((string) (realpath($path) ?: $path), '/');
    }
}
