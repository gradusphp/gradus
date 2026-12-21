<?php

declare(strict_types=1);

namespace Gradus\Upgrade;

use Gradus\Project\AppFolders;

/**
 * Filament's authors publish the changes its new majors need as Rector rules (filament/upgrade, MIT): the same ones its
 * own upgrade script applies. Gradus runs them on the files that name Filament, with the versions pinned in
 * data/filament-upgrade, installed on first use into the user's cache: nothing is added to the app.
 */
final class FilamentUpgrade
{
    public const MAJORS = [3, 4, 5];

    public function __construct(private readonly Shell $shell = new Shell(), private readonly ?string $composer = null)
    {
    }

    /**
     * The majors whose rules this step needs: those it reaches or crosses.
     *
     * @param array<string, string> $before locked versions before the step
     * @param array<string, string> $after locked versions now
     * @return list<int>
     */
    public static function majorsFor(array $before, array $after): array
    {
        $major = static fn (array $locked): ?int => preg_match('/^v?(\d+)\./', $locked['filament/support'] ?? $locked['filament/filament'] ?? '', $m) ? (int) $m[1] : null;
        [$from, $to] = [$major($before), $major($after)];

        return $from === null || $to === null || $from < 2 ? [] : array_values(array_filter(self::MAJORS, static fn (int $m) => $m > $from && $m <= $to));
    }

    /** @return list<string> the app's PHP files that name Filament, relative */
    public static function files(string $projectPath, ?array $folders = null): array
    {
        $files = [];
        foreach ($folders ?? AppFolders::with($projectPath, ['app', 'src', 'database', 'routes', 'config', 'tests']) as $folder) {
            foreach (is_dir("{$projectPath}/{$folder}") ? AppFolders::files("{$projectPath}/{$folder}") : [] as $file) {
                if ($file->isFile() && $file->getExtension() === 'php' && !str_ends_with($file->getFilename(), '.blade.php')
                    && str_contains((string) file_get_contents($file->getPathname()), 'Filament\\')) {
                    $files[] = substr($file->getPathname(), strlen($projectPath) + 1);
                }
            }
        }
        sort($files);

        return $files;
    }

    /** @return list<string> the files changed */
    /** @param list<string>|null $folders where, relative to the app: by default the app's own code */
    public function run(string $projectPath, int $major, ?array $folders = null): array
    {
        $files = self::files($projectPath, $folders);
        if ($files === []) {
            return [];
        }
        $rector = (new RectorRunner($this->shell, null, $this->composer, dirname(__DIR__, 2) . "/data/filament-upgrade/v{$major}"))->binary(PHP_BINARY);
        $rules = dirname($rector, 2) . '/filament/upgrade/src/rector.php';
        $config = tempnam(sys_get_temp_dir(), 'lu-filament-') . '.php';
        // A cache of its own, as for the other Rector runs: two upgrades at once empty a shared one under each other's feet.
        $cache = "{$config}.cache";
        file_put_contents($config, "<?php\n// Written by Gradus: Filament's own rules, on the files that use Filament.\nreturn static function (Rector\\Config\\RectorConfig \$config): void {\n"
            . '    (require ' . var_export($rules, true) . ")(\$config);\n"
            . '    $config->cacheDirectory(' . var_export($cache, true) . ");\n"
            . '    $config->paths(' . var_export(array_map(static fn (string $f) => "{$projectPath}/{$f}", $files), true) . ");\n};\n");
        $before = array_map(static fn (string $f) => hash_file('sha256', "{$projectPath}/{$f}"), array_combine($files, $files));
        try {
            $result = $this->shell->run([PHP_BINARY, '-d', 'memory_limit=2G', '-d', 'error_reporting=0', $rector, 'process', "--config={$config}", '--output-format=json', '--no-progress-bar'], $projectPath, 1800);
        } finally {
            @unlink($config);
            @unlink(substr($config, 0, -4));
            $this->shell->run(['rm', '-rf', $cache], sys_get_temp_dir(), 60);
        }
        $changed = array_values(array_filter($files, static fn (string $f) => hash_file('sha256', "{$projectPath}/{$f}") !== $before[$f]));
        if (!$result->ok() && $changed === []) {
            throw new UpgradeFailed("Filament's rules for {$major} did not run:\n" . $result->tail(6));
        }
        if ($major === 3 && $folders === null) {
            $changed = array_values(array_unique([...$changed, ...self::namesOfFilamentThree($projectPath, dirname($rules) . '/heroicon-changes.php')]));
        }

        return $changed;
    }

    /**
     * What Filament's script for 3 does outside its Rector rules (Rector no longer applies its string renames): the
     * Heroicons 1 names, from the table it ships, and the Blade components it renamed.
     *
     * @return list<string> the files changed
     */
    private static function namesOfFilamentThree(string $projectPath, string $table): array
    {
        $icons = is_file($table) ? (static fn () => require $table)() : [];
        $names = (is_array($icons) ? $icons : []) + ['x-filament::page' => 'x-filament-panels::page', 'x-filament::widget' => 'x-filament-widgets::widget'];
        $pattern = '/(?:(?<![\w-])|(?<=<x-))(' . implode('|', array_map(static fn (string $n) => preg_quote($n, '/'), array_keys($names))) . ')(?![\w-])/';
        $changed = [];
        foreach (AppFolders::with($projectPath, ['app', 'src', 'resources/views', 'config']) as $folder) {
            foreach (is_dir("{$projectPath}/{$folder}") ? AppFolders::files("{$projectPath}/{$folder}") : [] as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                $code = (string) file_get_contents($file->getPathname());
                if (!str_contains($code, 'heroicon-') && !str_contains($code, 'x-filament::')) {
                    continue;
                }
                $new = (string) preg_replace_callback($pattern, static fn (array $m) => $names[$m[1]], $code);
                if ($new !== $code) {
                    file_put_contents($file->getPathname(), $new);
                    $changed[] = substr($file->getPathname(), strlen($projectPath) + 1);
                }
            }
        }

        return $changed;
    }
}
