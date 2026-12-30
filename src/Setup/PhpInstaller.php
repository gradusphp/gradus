<?php

declare(strict_types=1);

namespace Gradus\Setup;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Installs the PHP versions and extensions an upgrade needs, with the platform's own package manager (Homebrew, apt
 * with Ondřej Surý's packages, dnf with Remi's, winget), from the recipes in data/php-install.json. It never runs
 * anything on its own: plan() returns the commands, the caller shows them and asks, and run() executes them in the
 * terminal (so sudo asks for its password itself; Gradus never sees it).
 */
final class PhpInstaller
{
    /** @var array<string, mixed> */
    private array $recipes;

    /**
     * @param string|null $platform a key of data/php-install.json; detected when null
     * @param array{id?: string, like?: string, version?: string}|null $os /etc/os-release fields; read when null
     */
    public function __construct(private ?string $platform = null, private ?array $os = null, ?string $dataFile = null, private readonly ?\Closure $probe = null, private readonly ?string $brewPrefix = null)
    {
        $this->recipes = json_decode((string) file_get_contents($dataFile ?? dirname(__DIR__, 2) . '/data/php-install.json'), true);
        $this->os ??= self::osRelease();
        $this->platform ??= $this->detect();
    }

    public function platform(): ?string
    {
        return $this->platform;
    }

    public function label(): string
    {
        return $this->platform !== null ? (string) $this->recipes[$this->platform]['label'] : 'none';
    }

    /**
     * @param list<string> $versions minors to install (8.1)
     * @param array<string, list<string>> $extensions minor => extensions missing on it (as `php -m` names them)
     * @param array<string, string> $installed minor => binary of the PHP already there
     */
    public function plan(array $versions, array $extensions = [], array $installed = []): InstallPlan
    {
        $plan = new InstallPlan();
        if ($this->platform === null) {
            foreach ($versions as $v) {
                $plan->manual[] = "PHP {$v}: no supported package manager found (Homebrew, apt, dnf). Install it by hand and pass --php-binary={$v}=/path/to/php.";
            }

            return $plan;
        }
        $recipe = $this->recipes[$this->platform];
        $versions = array_values(array_diff(array_unique($versions), array_keys($installed)));
        $all = array_values(array_unique([...$versions, ...array_keys(array_filter($extensions))]));

        if (isset($recipe['repository']) && $all !== [] && $this->repositoryMissing($recipe['repository'], $all[0])) {
            $setup = $recipe['repository']['setup'] ?? ($recipe['repository'][$this->isFedora() ? 'setup_fedora' : 'setup_rhel'] ?? []);
            foreach ($setup as $command) {
                $plan->add('Add the PHP package repository (' . $recipe['label'] . ')', $this->fill($command, []));
            }
        }
        $replaced = [];
        foreach ($versions as $v) {
            if (isset($recipe['php_min']) && version_compare($v, $recipe['php_min'], '<')) {
                $plan->manual[] = "PHP {$v} has no {$recipe['label']} package: install it by hand and pass --php-binary={$v}=/path/to/php.";
                continue;
            }
            if ($this->platform === 'brew' && ($main = $this->replacesMainPhp($v, $plan)) !== null) {
                $replaced[$v] = $main;
                continue;
            }
            foreach ($recipe['php'] as $command) {
                $plan->add("PHP {$v}", $this->fill($command, ['v' => $v]));
            }
        }
        $map = is_string($recipe['extensions']) ? $this->recipes[$recipe['extensions'] . '_extensions'] : $recipe['extensions'];
        foreach ($extensions as $v => $names) {
            $packages = [];
            foreach (array_unique($names) as $ext) {
                $ext = strtolower($ext);
                if (array_key_exists($ext, $map) && $map[$ext] === null) {
                    continue;
                }
                if (!isset($map[$ext]) && in_array($v, $versions, true) && ($recipe['fresh_includes_builtins'] ?? false)) {
                    continue; // installed right now, with the extensions its build includes
                }
                if (!isset($map[$ext]) || $recipe['extension'] === []) {
                    $hint = $recipe['builtin_hint'] ?? "No {$recipe['label']} package known for {ext}: install it for PHP {v} by hand (pecl install {ext}).";
                    $plan->manual[] = strtr($hint, ['{ext}' => $ext, '{v}' => $v]);
                    continue;
                }
                $packages[$map[$ext]] = true;
            }
            // A PHP about to take the place of Homebrew's own main one comes from Homebrew too.
            $binary = $installed[$v] ?? $replaced[$v] ?? null;
            $core = $binary !== null && isset($recipe['extension_core']) && self::fromHomebrewCore($binary);
            foreach (array_keys($packages) as $pkg) {
                if (isset($installed[$v])) {
                    $plan->expect[$installed[$v]][] = $pkg;
                }
                foreach ($core ? $recipe['extension_core'] : $recipe['extension'] as $command) {
                    $plan->add("PHP {$v}: {$pkg}", $this->fill($command, ['v' => $v, 'pkg' => $pkg, 'bin_dir' => $binary !== null ? dirname($binary) : '']));
                }
            }
        }
        $plan->dedupe();

        return $plan;
    }

    /**
     * Homebrew has no package of its own for the newest PHP: php@8.6 is another name of `php`, its main one, and
     * installing it replaces the version `php` holds. That version is installed first under its own name, and what
     * changes is said. Returns the path of the main PHP, or null when nothing is replaced.
     */
    private function replacesMainPhp(string $v, InstallPlan $plan): ?string
    {
        $prefix = $this->brewPrefix ?? (is_dir('/opt/homebrew/opt') ? '/opt/homebrew' : '/usr/local');
        $main = realpath("{$prefix}/opt/php/bin/php");
        if ($main === false || !preg_match('~/php/(\d+\.\d+)\.~', $main, $m) || version_compare($m[1], $v, '>=')
            || version_compare($v, \Gradus\Data\VersionCatalog::default()->latestPhp(), '<')) {
            return null;
        }
        $tap = self::fromHomebrewCore($main) ? '' : 'shivammathur/php/';
        // opt/php@8.5 may be only another name of the main one (Homebrew links a formula's aliases there).
        if (!str_contains((string) realpath("{$prefix}/opt/php@{$m[1]}/bin/php"), "/php@{$m[1]}/")) {
            $plan->add("PHP {$m[1]} under its own name, to keep it", ['brew', 'install', "{$tap}php@{$m[1]}"]);
        }
        $plan->add("PHP {$v}, in place of {$m[1]} as Homebrew's main PHP", ['brew', 'install', "{$tap}php@{$v}"]);
        $plan->warnings[] = "Homebrew has PHP {$v} only as its main PHP, so `php` in the terminal, and the sites Valet runs on it, move from {$m[1]} to {$v}. To go back: brew unlink php && brew link --force --overwrite php@{$m[1]} (Valet: valet use php@{$m[1]}).";

        return "{$prefix}/opt/php/bin/php";
    }

    /** True for a PHP installed from Homebrew's own formulae (its install receipt names the tap). */
    private static function fromHomebrewCore(string $binary): bool
    {
        $real = realpath($binary);
        $receipt = $real === false ? null : json_decode((string) @file_get_contents(dirname($real, 2) . '/INSTALL_RECEIPT.json'), true);

        return is_array($receipt) && ($receipt['source']['tap'] ?? null) === 'homebrew/core';
    }

    /** Runs the plan's commands in order, attached to the terminal when there is one. Stops at the first failure. */
    public function run(InstallPlan $plan, callable $write): bool
    {
        foreach ($plan->steps as [$why, $command]) {
            $write("> {$why}: " . self::display($command));
            $process = new Process($command, null, null, null, 3600);
            if (Process::isTtySupported()) {
                $process->setTty(true);
            }
            $process->run(Process::isTtySupported() ? null : static function (string $type, string $out) use ($write): void {
                $write(rtrim($out));
            });
            if (!$process->isSuccessful()) {
                $write("Failed ({$process->getExitCode()}): " . self::display($command));

                return false;
            }
        }

        return true;
    }

    /** @param list<string> $command */
    public static function display(array $command): string
    {
        return implode(' ', array_map(static fn (string $a) => preg_match('/^[\w@%+=:,.\/-]+$/', $a) ? $a : escapeshellarg($a), $command));
    }

    private function detect(): ?string
    {
        $finder = new ExecutableFinder();
        if (PHP_OS_FAMILY === 'Darwin') {
            return $finder->find('brew') !== null ? 'brew' : null;
        }
        if (PHP_OS_FAMILY === 'Windows') {
            return $finder->find('winget') !== null ? 'winget' : null;
        }
        $id = strtolower($this->os['id'] ?? '');
        $like = strtolower($this->os['like'] ?? '');
        if ($finder->find('apt-get') !== null) {
            return $id === 'ubuntu' || str_contains($like, 'ubuntu') ? 'apt-ubuntu' : 'apt-debian';
        }
        if ($finder->find('dnf') !== null && ($id === 'fedora' || str_contains($like, 'rhel') || str_contains($like, 'fedora') || in_array($id, ['rhel', 'rocky', 'almalinux', 'centos'], true))) {
            return 'dnf-remi';
        }
        if ($finder->find('brew') !== null) {
            return 'brew';
        }

        return null;
    }

    /** @param array<string, mixed> $repository */
    private function repositoryMissing(array $repository, string $version): bool
    {
        $command = $this->fill($repository['check'], ['v' => $version]);
        $output = $this->probe !== null ? (string) ($this->probe)($command) : (static function (array $c): string {
            $p = new Process($c, null, null, null, 60);
            $p->run();

            return $p->getOutput() . $p->getErrorOutput();
        })($command);

        return trim($output) === '' ? (bool) ($repository['missing_when_empty'] ?? false) : str_contains($output, (string) $repository['missing_when']);
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $values
     * @return list<string>
     */
    private function fill(array $command, array $values): array
    {
        $v = $values['v'] ?? '';

        return array_map(fn (string $a) => strtr($a, ['{v}' => $v, '{vv}' => str_replace('.', '', $v), '{pkg}' => $values['pkg'] ?? '', '{bin_dir}' => $values['bin_dir'] ?? '', '{os_version}' => (string) (int) ($this->os['version'] ?? '')]), $command);
    }

    private function isFedora(): bool
    {
        return strtolower($this->os['id'] ?? '') === 'fedora';
    }

    /** @return array{id?: string, like?: string, version?: string} */
    private static function osRelease(): array
    {
        $text = @file_get_contents('/etc/os-release');
        if ($text === false) {
            return [];
        }
        preg_match_all('/^(ID|ID_LIKE|VERSION_ID)="?([^"\n]*)"?$/m', $text, $m, PREG_SET_ORDER);
        $fields = [];
        foreach ($m as [, $key, $value]) {
            $fields[['ID' => 'id', 'ID_LIKE' => 'like', 'VERSION_ID' => 'version'][$key]] = $value;
        }

        return $fields;
    }
}
