<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Project\AppFolders;
use Gradus\Project\LocalModules;
use Gradus\Upgrade\StepContext;

/**
 * A package whose new major moved its namespace (laravel-debugbar 4: Barryvdh\Debugbar → Fruitcake\LaravelDebugbar):
 * the app's references follow, in code and in strings (a provider registered by name). From data/rector.json,
 * "packages" entries with rename_namespace, applied when the step moves the package to that major. Entries with
 * rename_class move one class the same way (laravel-dompdf 2: Facade → Facade\Pdf): an import keeps its short name.
 *
 * Without an entry, the packages themselves say it (turbo-laravel 2: Tonysm\TurboLaravel → HotwiredLaravel\TurboLaravel):
 * the folder that held the old namespace holds a new one, and nothing installed has the old one any more. Then a
 * name follows only if the new release has that class or function.
 */
final class PackageNamespaceRule implements CodeRule
{
    private const ASIDE = '.gradus/package-namespaces.json';

    /** @var list<array<string, mixed>> */
    private array $entries;

    public function __construct(?string $file = null)
    {
        $data = json_decode((string) file_get_contents($file ?? dirname(__DIR__, 3) . '/data/rector.json'), true);
        $this->entries = array_values(array_filter($data['packages'] ?? [], static fn (array $e) => isset($e['rename_namespace']) || isset($e['rename_class'])));
    }

    public function id(): string
    {
        return 'package-namespaces';
    }

    public function title(): string
    {
        return 'Package namespaces and classes that moved with a new major (laravel-debugbar 4, laravel-dompdf 2: the same classes, new names)';
    }

    public function appliesTo(StepContext $step): bool
    {
        return true; // what packages moved on their own is read from vendor/, in apply()
    }

    /** Before the update: the namespaces of the packages the app requires, and the folders they are in. */
    public static function setAside(string $projectPath): void
    {
        $found = [];
        foreach (array_keys(LocalModules::requirements($projectPath) + LocalModules::requirements($projectPath, dev: true)) as $package) {
            if (($folders = self::namespacesOf($projectPath, (string) $package)) !== []) {
                $found[$package] = $folders;
            }
        }
        @mkdir("{$projectPath}/.gradus", 0700, true);
        file_put_contents("{$projectPath}/" . self::ASIDE, json_encode($found, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /** @return array<string, string> folder in the package => namespace */
    private static function namespacesOf(string $projectPath, string $package): array
    {
        $json = json_decode((string) @file_get_contents("{$projectPath}/vendor/{$package}/composer.json"), true);
        $folders = [];
        foreach ((array) ($json['autoload']['psr-4'] ?? []) as $namespace => $folder) {
            if (is_string($folder) && strlen((string) $namespace) > 4) {
                $folders[trim($folder, './')] = rtrim((string) $namespace, '\\');
            }
        }

        return $folders;
    }

    /** @return array<string, array{new: string, folder: string, package: string}> old namespace => where it went */
    private function movedByPackages(string $projectPath): array
    {
        $before = json_decode((string) @file_get_contents("{$projectPath}/" . self::ASIDE), true) ?: [];
        $lock = json_decode((string) @file_get_contents("{$projectPath}/composer.lock"), true) ?: [];
        $installed = [];
        foreach ([...$lock['packages'] ?? [], ...$lock['packages-dev'] ?? []] as $package) {
            foreach (array_keys(($package['autoload']['psr-4'] ?? []) + ($package['autoload']['psr-0'] ?? [])) as $namespace) {
                $installed[] = rtrim((string) $namespace, '\\');
            }
        }
        $moved = [];
        foreach ($before as $package => $folders) {
            $now = self::namespacesOf($projectPath, (string) $package);
            foreach ($folders as $folder => $old) {
                $new = $now[$folder] ?? null;
                $still = array_filter($installed, static fn (string $n) => $n === $old || str_starts_with($n, "{$old}\\") || str_starts_with($old, "{$n}\\"));
                if ($new !== null && $new !== $old && $still === []) {
                    $moved[$old] = ['new' => $new, 'folder' => rtrim("{$projectPath}/vendor/{$package}/{$folder}", '/'), 'package' => (string) $package];
                }
            }
        }

        return $moved;
    }

    /** True when the new release has this name ("Models\Broadcasts", or the function "dom_id") below its namespace. */
    private static function has(string $folder, string $name): bool
    {
        if (is_file($folder . '/' . str_replace('\\', '/', $name) . '.php') || is_dir($folder . '/' . str_replace('\\', '/', $name))) {
            return true;
        }
        foreach (str_contains($name, '\\') ? [] : (glob("{$folder}/*.php") ?: []) as $file) {
            if (preg_match('/^\s*function\s+' . preg_quote($name, '/') . '\s*\(/mi', (string) file_get_contents($file))) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, string> old namespace => new */
    private function renames(StepContext $step, string $kind = 'rename_namespace'): array
    {
        $renames = [];
        foreach ($this->entries as $entry) {
            if (isset($entry[$kind]) && $step->packageReachesMajor((string) $entry['package'], (int) $entry['major'])) {
                $renames += $entry[$kind];
            }
        }

        return $renames;
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = [];
        $left = [];
        $moved = $this->movedByPackages($projectPath);
        $renames = $this->renames($step);
        $moved = array_diff_key($moved, $renames);
        $classes = $this->renames($step, 'rename_class');
        $files = [...PhpFiles::in($projectPath, ['app', 'config', 'routes', 'bootstrap', 'database', 'tests', 'src', ...($moved !== [] ? ['resources'] : [])])];
        // A browser that listens to a package's broadcast event names its class.
        foreach ($moved !== [] && is_dir("{$projectPath}/resources") ? AppFolders::files("{$projectPath}/resources") : [] as $file) {
            if (preg_match('/\.(?:js|ts|jsx|tsx|vue)$/', $file->getFilename())) {
                $files[substr($file->getPathname(), strlen($projectPath) + 1)] = $file->getPathname();
            }
        }
        foreach ($files as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            $new = $code;
            foreach ($moved as $old => $to) {
                $new = (string) preg_replace_callback('/(?<!\w)(?<!\w\\\\)(?<!\w\\\\\\\\)' . str_replace('\\\\', '(\\\\{1,2})', preg_quote($old, '/')) . '((?:\\\\{1,2}\w+)+)/', static function (array $m) use ($to, $relative, &$left): string {
                    $name = ltrim(str_replace('\\\\', '\\', (string) end($m)), '\\');
                    if (!self::has($to['folder'], $name)) {
                        $left[$to['package']][] = "{$relative} ({$name})";

                        return $m[0];
                    }
                    $double = str_starts_with((string) end($m), '\\\\');

                    return str_replace('\\', $double ? '\\\\' : '\\', $to['new']) . end($m);
                }, $new);
            }
            foreach ($renames as $old => $replacement) {
                // As written in code and single-quoted strings (one backslash), and in double-quoted ones (two).
                foreach ([1, 2] as $width) {
                    $sep = str_repeat('\\', $width);
                    $from = str_replace('\\', $sep, $old);
                    $to = str_replace('\\', $sep, $replacement);
                    // Not inside a longer name (Foo\Barryvdh\…), but a leading backslash is fine (\Barryvdh\…).
                    $new = (string) preg_replace_callback('/(?<!\w)(?<!\w\\\\)(?<!\w\\\\\\\\)' . preg_quote($from, '/') . '(?=' . preg_quote($sep, '/') . '|[^\w\\\\]|$)/', static fn () => $to, $new);
                }
            }
            foreach ($classes as $old => $replacement) {
                // An import without an alias keeps the short name the code uses: use New as Old;
                $short = substr((string) strrchr('\\' . $old, '\\'), 1);
                $new = (string) preg_replace('/^(\s*use\s+)\\\\?' . preg_quote($old, '/') . '\s*;/mi', '$1' . str_replace('\\', '\\\\', $replacement) . (str_ends_with($replacement, "\\{$short}") ? ';' : " as {$short};"), $new);
                foreach ([1, 2] as $width) {
                    $sep = str_repeat('\\', $width);
                    $from = str_replace('\\', $sep, $old);
                    $to = str_replace('\\', $sep, $replacement);
                    // The class itself, not a longer name nor a namespace below it (Facade\Pdf stays).
                    $new = (string) preg_replace_callback('/(?<!\w)(?<!\w\\\\)(?<!\w\\\\\\\\)' . preg_quote($from, '/') . '(?=[^\w\\\\]|$)/', static fn () => $to, $new);
                }
            }
            if ($new !== $code) {
                file_put_contents($absolute, $new);
                $changed[] = $relative;
            }
        }

        $notes = [];
        foreach ($left as $package => $where) {
            $notes[] = "{$package} moved its classes to another namespace, and some the app uses have no counterpart there: " . implode(', ', array_slice(array_unique($where), 0, 5)) . '.';
        }

        return new RuleOutcome($changed, $notes);
    }
}
