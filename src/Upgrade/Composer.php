<?php

declare(strict_types=1);

namespace Gradus\Upgrade;

/**
 * Composer, run with the PHP binary of the step. --no-security-blocking only for an intermediate major
 * the user explicitly asked to stop on (--allow-insecure-intermediate): it is never deployed.
 */
final class Composer
{
    private readonly string $composer;

    /** @var list<string> Composer plugins that arrived with an update and were left off */
    public array $pluginsTurnedOff = [];

    public function __construct(private readonly string $path, private readonly Shell $shell, ?string $composer = null)
    {
        // Gradus's own Composer, at the tested version (data/composer.json), unless one is given.
        $this->composer = ComposerBinary::resolve($composer);
    }

    /**
     * Rewrites constraints through Composer itself, so composer.json keeps its formatting.
     *
     * @param array<string, string> $constraints
     */
    public function require(string $php, array $constraints, bool $dev): void
    {
        if ($constraints === []) {
            return;
        }
        // What only the app's own modules require stays theirs: the constraint changes there.
        $json = json_decode((string) @file_get_contents("{$this->path}/composer.json"), true);
        $own = ($json['require'] ?? []) + ($json['require-dev'] ?? []);
        $constraints = array_diff_key($constraints, array_diff_key(array_flip(\Gradus\Project\LocalModules::write($this->path, $constraints)), $own));
        if ($constraints === []) {
            return;
        }
        $args = ['require', '--no-update', '--no-interaction', '--no-scripts'];
        if ($dev) {
            $args[] = '--dev';
        }
        foreach ($constraints as $name => $constraint) {
            $args[] = "{$name}:{$constraint}";
        }
        $this->must($php, $args);
    }

    /** @param list<string> $packages removed from composer.json only; the next update drops them from the lock */
    public function remove(string $php, array $packages, bool $dev): void
    {
        \Gradus\Project\LocalModules::remove($this->path, $packages);
        $json = json_decode((string) @file_get_contents("{$this->path}/composer.json"), true);
        $packages = array_values(array_filter($packages, static fn (string $p) => isset($json['require'][$p]) || isset($json['require-dev'][$p])));
        if ($packages !== []) {
            $this->must($php, ['remove', ...$packages, '--no-update', '--no-interaction', '--no-scripts', ...($dev ? ['--dev'] : [])]);
        }
    }

    /** Composer installs releases with these advisories from now on: the owner knows them. @param list<string> $ids */
    public function acceptAdvisories(string $php, array $ids): void
    {
        $this->must($php, ['config', '--no-plugins', '--json', '--merge', 'policy.advisories.ignore-id', (string) json_encode($ids)]);
    }

    /** Adds a "path" repository (a local fork) ahead of Packagist, so it provides its package. */
    public function addPathRepository(string $php, string $relative): void
    {
        $name = 'local-' . preg_replace('/[^a-z0-9]+/', '-', strtolower($relative));
        $this->must($php, ['config', '--no-plugins', "repositories.{$name}", json_encode(['type' => 'path', 'url' => $relative, 'options' => ['symlink' => false]])]);
    }

    /** Symfony Flex's own limit on the Symfony components. */
    public function setSymfonyRequire(string $php, string $constraint): void
    {
        $this->must($php, ['config', '--no-plugins', 'extra.symfony.require', $constraint]);
    }

    public function allowPlugin(string $php, string $plugin): void
    {
        $this->must($php, ['config', '--no-plugins', "allow-plugins.{$plugin}", 'true']);
    }

    /** Resolve the lock for this PHP (the lowest the step must still run on), whatever binary runs Composer. */
    /** @param string $version a minor (8.1, written 8.1.0) or a full version (8.1.34) */
    public function setPlatformPhp(string $php, string $version): void
    {
        $this->must($php, ['config', 'platform.php', substr_count($version, '.') >= 2 ? $version : "{$version}.0"]);
    }

    /** @param list<string> $packages only these (and what they need), or all when empty */
    public function update(string $php, bool $allowInsecure = false, array $packages = []): ShellResult
    {
        // As with install: the scripts run in a fresh process, after the new vendor/ is in place (an old framework's
        // ComposerScripts loaded by Composer itself break on the new one's classes).
        $update = $this->run($php, ['update', ...$packages, '--with-all-dependencies', '--no-interaction', '--no-progress', '--no-scripts', ...($allowInsecure ? ['--no-security-blocking'] : [])]);
        // Composer's plugins load the app's own functions, and then their new version ("Cannot redeclare Amp\\delay()"): the
        // process dies half way, with the new lock already written. A fresh one installs it.
        if (!$update->ok() && preg_match('/Cannot (?:redeclare|declare class)/', $update->output . $update->errorOutput)) {
            $update = $this->run($php, ['install', '--no-interaction', '--no-progress', '--no-scripts']);
        }
        // The same, for an app that had no plugin at all and a lock from before Composer 2.2: the message names none. The
        // lock is the new one by now, and installing it says which plugin it is.
        if (!$update->ok() && str_contains((string) preg_replace('/\s+/', '', $update->output . $update->errorOutput), 'generatedbeforetheallow-pluginssecurityfeature')) {
            $update = $this->run($php, ['install', '--no-interaction', '--no-progress', '--no-scripts']);
        }
        // A package that came in with a Composer plugin the project never decided about stops the install half way, with the
        // new lock already written. Off, as the project never had it: its owner can turn it on.
        for ($i = 0; $i < 5 && !$update->ok() && ($plugin = self::undecidedPlugin($update->output . $update->errorOutput)) !== null; $i++) {
            $this->must($php, ['config', '--no-plugins', "allow-plugins.{$plugin}", 'false']);
            $this->pluginsTurnedOff[] = $plugin;
            $update = $this->run($php, ['install', '--no-interaction', '--no-progress', '--no-scripts']);
        }
        if (!$update->ok()) {
            return $update;
        }
        // The autoloader is written before the scripts run: a script failing here (package:discover on an app the
        // new major breaks) is the app's breakage, which the step's verification reports, not a resolution failure.
        $this->run($php, ['dump-autoload', '--no-interaction']);

        return $update;
    }

    /** The plugin Composer refused because composer.json says neither yes nor no to it. */
    public static function undecidedPlugin(string $output): ?string
    {
        return preg_match('#([a-z0-9_.-]+/[a-z0-9_.-]+) contains a Composer plugin which is (?:currently not in your allow-plugins config|blocked by your allow-plugins config)#', (string) preg_replace('/\s+/', ' ', $output), $m) ? $m[1] : null;
    }

    /** Copies the local forks into vendor/ again after their code changed (path repositories without symlinks). @param list<string> $packages */
    public function reinstall(string $php, array $packages): ShellResult
    {
        return $this->run($php, ['reinstall', ...$packages, '--no-interaction', '--no-progress', '--no-scripts']);
    }

    /** Installs exactly what composer.lock says (switching to another branch's lock). */
    public function install(string $php): ShellResult
    {
        return $this->withLockedPluginsAllowed(function () use ($php): ShellResult {
            // Switching between locks of different majors: Composer's own process has already loaded the old
            // framework's ComposerScripts (and its helper functions), so running the scripts there fails ("undefined
            // function join_paths"). Install without scripts, then let a fresh process dump the autoloader and run them.
            $install = $this->run($php, ['install', '--no-interaction', '--no-progress', '--no-scripts']);
            if (!$install->ok()) {
                return $install;
            }

            return $this->run($php, ['dump-autoload', '--no-interaction']);
        });
    }

    /**
     * Composer 2.11 refuses, without a terminal, a lock written before Composer 2.2 when composer.json has no
     * allow-plugins ("Your composer.lock was generated before the allow-plugins security feature…"): most apps from
     * before 2022. For this run only, the plugins the lock already installs (they ran with every Composer before) are
     * allowed; composer.json is put back byte for byte afterwards. upgrade allows them for good, as its own commit.
     *
     * @param callable(): ShellResult $run
     */
    private function withLockedPluginsAllowed(callable $run): ShellResult
    {
        $file = "{$this->path}/composer.json";
        $original = @file_get_contents($file);
        $json = is_string($original) ? json_decode($original) : null;
        $config = $json instanceof \stdClass ? ($json->config ?? new \stdClass()) : null;
        if (!$config instanceof \stdClass || property_exists($config, 'allow-plugins')) {
            return $run();
        }
        $lock = json_decode((string) @file_get_contents("{$this->path}/composer.lock"), true) ?: [];
        $plugins = [];
        foreach ([...($lock['packages'] ?? []), ...($lock['packages-dev'] ?? [])] as $package) {
            if (($package['type'] ?? '') === 'composer-plugin' && is_string($package['name'] ?? null)) {
                $plugins[$package['name']] = true;
            }
        }
        // Plugins still in vendor/ from the lock before (back from an upgraded branch): Composer asks about them too,
        // though this install takes them away. Off: they are not this lock's.
        $vendor = json_decode((string) @file_get_contents("{$this->path}/vendor/composer/installed.json"), true) ?: [];
        foreach ((array) ($vendor['packages'] ?? $vendor) as $package) {
            if (is_array($package) && ($package['type'] ?? '') === 'composer-plugin' && is_string($package['name'] ?? null)) {
                $plugins[$package['name']] ??= false;
            }
        }
        if ($plugins === []) {
            return $run();
        }
        $config->{'allow-plugins'} = (object) $plugins;
        $json->config = $config;
        file_put_contents($file, json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        try {
            return $run();
        } finally {
            file_put_contents($file, $original);
        }
    }

    /** Refreshes the lock's content hash after a config change, without touching any package. */
    public function updateLockHash(string $php): ShellResult
    {
        $result = $this->run($php, ['update', '--lock', '--no-interaction', '--no-progress', '--no-scripts']);

        // Composer resolves everything again even for this, and a dev branch that moved on since the lock was made
        // (krayin/rest-api dev-master, now for a newer PHP) makes it fail. No package is to change: the hash alone is
        // written, and kept only if Composer agrees the lock is up to date.
        return $result->ok() || !$this->writeLockHash($php) ? $result : new ShellResult($result->command, 0, 'Lock hash refreshed without resolving again.', '');
    }

    private function writeLockHash(string $php): bool
    {
        $file = "{$this->path}/composer.lock";
        $original = (string) @file_get_contents($file);
        $json = json_decode((string) @file_get_contents("{$this->path}/composer.json"), true);
        if (!is_array($json) || !preg_match('/"content-hash": "[0-9a-f]{32}"/', $original)) {
            return false;
        }
        // Composer's Locker::getContentHash.
        $relevant = array_intersect_key($json, array_flip(['name', 'version', 'require', 'require-dev', 'conflict', 'replace', 'provide', 'minimum-stability', 'prefer-stable', 'repositories', 'extra']));
        $platform = $json['config']['platform'] ?? null;
        if ($platform !== null) {
            $relevant['config']['platform'] = $platform;
        }
        ksort($relevant);
        $lock = (string) preg_replace('/"content-hash": "[0-9a-f]{32}"/', '"content-hash": "' . md5((string) json_encode($relevant)) . '"', $original, 1);
        if (isset($platform['php'])) {
            $overrides = '"platform-overrides": {' . "\n        \"php\": \"{$platform['php']}\"\n    }";
            $lock = preg_match('/"platform-overrides": \{[^}]*\}/', $lock)
                ? (string) preg_replace('/("platform-overrides": \{[^}]*"php": ")[^"]*/', '${1}' . $platform['php'], $lock, 1)
                : (string) preg_replace('/("platform-dev": (?:\{[^}]*\}|\[\]))/', '$1,' . "\n    {$overrides}", $lock, 1);
        }
        file_put_contents($file, $lock);
        if (json_decode($lock) !== null && $this->run($php, ['validate', '--no-check-all', '--no-check-publish', '--no-interaction'])->ok()) {
            return true;
        }
        file_put_contents($file, $original);

        return false;
    }

    public function checkPlatformReqs(string $php): ShellResult
    {
        return $this->run($php, ['check-platform-reqs', '--lock', '--no-interaction']);
    }

    /** @param list<string> $args */
    private function run(string $php, array $args): ShellResult
    {
        // Scripts that call a bare `php artisan …` (not `@php`) run whatever `php` is first on PATH: put the step's
        // PHP there, so the app is never booted by another version (seen: Akaunting's post-update-cmd on PHP 8.5).
        $path = dirname($php) . PATH_SEPARATOR . (string) getenv('PATH');

        return $this->shell->run([$php, $this->composer, ...$args], $this->path, 1800, ['COMPOSER_NO_INTERACTION' => '1', 'PATH' => $path]);
    }

    /** @param list<string> $args */
    private function must(string $php, array $args): void
    {
        $result = $this->run($php, $args);
        if (!$result->ok()) {
            throw new UpgradeFailed("composer {$args[0]} failed:\n" . $result->tail());
        }
    }
}
