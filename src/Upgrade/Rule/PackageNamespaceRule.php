<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;

/**
 * A package whose new major moved its namespace (laravel-debugbar 4: Barryvdh\Debugbar → Fruitcake\LaravelDebugbar):
 * the app's references follow, in code and in strings (a provider registered by name). From data/rector.json,
 * "packages" entries with rename_namespace, applied when the step moves the package to that major. Entries with
 * rename_class move one class the same way (laravel-dompdf 2: Facade → Facade\Pdf): an import keeps its short name.
 */
final class PackageNamespaceRule implements CodeRule
{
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
        return $this->renames($step) !== [] || $this->renames($step, 'rename_class') !== [];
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
        $renames = $this->renames($step);
        $classes = $this->renames($step, 'rename_class');
        foreach (PhpFiles::in($projectPath, ['app', 'config', 'routes', 'bootstrap', 'database', 'tests', 'src']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            $new = $code;
            foreach ($renames as $old => $replacement) {
                // As written in code and single-quoted strings (one backslash), and in double-quoted ones (two).
                foreach ([1, 2] as $width) {
                    $sep = str_repeat('\\', $width);
                    $from = str_replace('\\', $sep, $old);
                    $to = str_replace('\\', $sep, $replacement);
                    // Not inside a longer name (Foo\Barryvdh\…), but a leading backslash is fine (\Barryvdh\…).
                    $new = (string) preg_replace_callback('/(?<!\w)(?<!\w\\\\)' . preg_quote($from, '/') . '(?=' . preg_quote($sep, '/') . '|[^\w\\\\]|$)/', static fn () => $to, $new);
                }
            }
            foreach ($classes as $old => $replacement) {
                // An import without an alias keeps the short name the code uses: use New as Old;
                $short = substr((string) strrchr('\\' . $old, '\\'), 1);
                $new = (string) preg_replace('/^(\s*use\s+)\\\\?' . preg_quote($old, '/') . '\s*;/mi', '$1' . str_replace('\\', '\\\\', $replacement) . " as {$short};", $new);
                foreach ([1, 2] as $width) {
                    $sep = str_repeat('\\', $width);
                    $from = str_replace('\\', $sep, $old);
                    $to = str_replace('\\', $sep, $replacement);
                    // The class itself, not a longer name nor a namespace below it (Facade\Pdf stays).
                    $new = (string) preg_replace_callback('/(?<!\w)(?<!\w\\\\)' . preg_quote($from, '/') . '(?=[^\w\\\\]|$)/', static fn () => $to, $new);
                }
            }
            if ($new !== $code) {
                file_put_contents($absolute, $new);
                $changed[] = $relative;
            }
        }

        return new RuleOutcome($changed, []);
    }
}
