<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Project\AppFolders;
use Gradus\Upgrade\StepContext;

/**
 * Filament 3 loads its own scripts and styles, and only its panel asks for them by itself. An app that uses Filament's forms,
 * tables or notifications on its own pages answers 200 and does nothing in the browser until (Filament 3 upgrade guide):
 * - its layouts have @filamentStyles and @filamentScripts, beside Livewire's directives;
 * - its assets no longer import Filament 2's files (dist/module.esm), which are gone: the build stops on them;
 * - composer install publishes Filament's files (artisan filament:upgrade), not only composer update.
 */
final class FilamentAssetsRule implements CodeRule
{
    private const PUBLISH = '@php artisan filament:upgrade';
    /** With the line before it, and its arguments whole: @livewireScripts(['nonce' => csp_nonce()]). */
    private const STYLES = '/(?<![^\n])([^\n]*?)(?<![\w@])(?:@livewireStyles\b[ \t]*(\((?:[^()\'"]++|\'[^\']*+\'|"[^"]*+"|(?2))*+\))?|<livewire:styles\s*\/?>)/';
    private const SCRIPTS = '/(?<![^\n])([^\n]*?)(?<![\w@])(?:@livewireScript(?:s|Config)\b[ \t]*(\((?:[^()\'"]++|\'[^\']*+\'|"[^"]*+"|(?2))*+\))?|<livewire:scripts\s*\/?>)/';
    private const OLD = '(?:[^\'"\n]*\/)?vendor\/filament\/[\w-]+\/dist\/module\.esm';

    public function id(): string
    {
        return 'filament3-assets';
    }

    public function title(): string
    {
        return 'Filament 3: its scripts and styles on the app\'s own pages (@filamentStyles, @filamentScripts), without Filament 2\'s files in the assets';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->packageReachesMajor('filament/filament', 3) || $step->packageReachesMajor('filament/support', 3);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = $notes = $assets = [];
        $outside = self::usedOutsideThePanel($projectPath);
        foreach (self::assets($projectPath) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            $new = str_ends_with($relative, 'css') ? self::inStyles($code) : self::inScript($code);
            if ($new !== $code) {
                file_put_contents($absolute, $new);
                $changed[] = $assets[] = $relative;
                $outside = $outside || !str_ends_with($relative, 'css');
            }
            foreach (self::missing($new, dirname($absolute), $projectPath) as $import) {
                $notes[] = "{$relative} imports {$import}, which the new version of the package does not have: npm run build stops there. See the package's upgrade guide for what takes its place.";
            }
        }
        $layouts = [];
        foreach ($outside ? BladeFiles::in($projectPath) : [] as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            // Filament's own views, copied into the app: the panel's layouts, which Filament 3 draws anew.
            if (str_contains($relative, 'views/vendor/')) {
                continue;
            }
            $new = self::inView($code);
            if (stripos($new, '</body>') !== false && str_contains($new, '@filamentStyles') !== str_contains($new, '@filamentScripts')) {
                $notes[] = "{$relative} has only one of @filamentStyles and @filamentScripts: unless a partial it includes has the other, add it, or Filament's forms and notifications do nothing there.";
            }
            if ($new === $code) {
                continue;
            }
            file_put_contents($absolute, $new);
            $changed[] = $layouts[] = $relative;
        }
        if ($outside && $layouts === [] && !self::hasDirectives($projectPath)) {
            $notes[] = 'The app uses Filament on its own pages, and Gradus found no layout with Livewire\'s directives to add @filamentStyles and @filamentScripts to: put them in the layout of those pages, or its forms and notifications do nothing in the browser.';
        }
        if ($layouts !== []) {
            $notes[] = 'Filament\'s forms, tables and notifications on the app\'s own pages (' . implode(', ', $layouts) . ') now use Filament 3\'s scripts and styles. Look at those pages in a browser: their colors may need Filament\'s Tailwind preset (https://filamentphp.com/docs/3.x/forms/installation).';
        }
        if ($assets !== []) {
            $notes[] = 'Build the assets again (npm install, npm run build): ' . implode(', ', $assets) . ' no longer import(s) Filament 2\'s files.';
        }
        if (self::publish($projectPath, $notes)) {
            $changed[] = 'composer.json';
        }
        sort($changed);

        return new RuleOutcome($changed, $notes);
    }

    /** The directives beside Livewire's, in a page that can hold components and in the partials a layout includes. */
    public static function inView(string $blade): string
    {
        $comments = [];
        $code = (string) preg_replace_callback('/\{\{--.*?--\}\}|<!--.*?-->/s', static function (array $m) use (&$comments): string {
            $comments[] = $m[0];

            return "\x01" . (count($comments) - 1) . "\x01";
        }, $blade);
        // A whole page with no place for a component has Livewire's directives and nothing to use them.
        if (stripos($code, '</body>') !== false && !preg_match('/\$slot\b|@yield\b|@livewire\s*\(|<livewire:(?!styles|scripts)|@include|\$this->/', $code)) {
            return $blade;
        }
        if (!str_contains($code, '@filamentStyles')) {
            $code = self::beside(self::STYLES, '@filamentStyles', $code);
        }
        if (!str_contains($code, '@filamentScripts')) {
            $code = self::beside(self::SCRIPTS, '@filamentScripts', $code);
        }

        return (string) preg_replace_callback('/\x01(\d+)\x01/', static fn (array $m): string => $comments[(int) $m[1]], $code);
    }

    private static function beside(string $pattern, string $directive, string $code): string
    {
        // On a line of its own where Livewire's is, otherwise right after it.
        return preg_replace_callback($pattern, static fn (array $m): string => rtrim($m[0], " \t") . (trim($m[1]) === '' ? "\n{$m[1]}" : ' ') . $directive
            . substr($m[0], strlen(rtrim($m[0], " \t"))), $code, 1) ?? $code;
    }

    /** Filament 2's Alpine plugins: @filamentScripts registers Filament 3's. */
    public static function inScript(string $code): string
    {
        $new = $code;
        preg_match_all('/^[ \t]*import\s+(\w+)\s+from\s+[\'"]' . self::OLD . '(?:\.js)?[\'"][ \t]*;?[ \t]*(?:\r?\n|$)/m', $code, $imports, PREG_SET_ORDER);
        foreach ($imports as [$line, $name]) {
            $without = str_replace($line, '', $new);
            $without = (string) preg_replace('/^[ \t]*(?:window\.)?Alpine\.plugin\(\s*' . $name . '\s*\)[ \t]*;?[ \t]*(?:\r?\n|$)/m', '', $without);
            $without = (string) preg_replace('/(?<=[\[,\s])' . $name . '\s*,\s*|,\s*' . $name . '(?=\s*,?\s*\])/', '', $without);
            // Used in some other way: left to people, with the note on the missing file.
            if (!preg_match('/\b' . $name . '\b/', $without)) {
                $new = $without;
            }
        }

        return $new;
    }

    public static function inStyles(string $code): string
    {
        return (string) preg_replace('/^[ \t]*@import\s+(?:url\(\s*)?[\'"]' . self::OLD . '(?:\.css)?[\'"]\s*\)?[ \t]*;?[ \t]*(?:\r?\n|$)/m', '', $code);
    }

    /** Files under vendor/ the asset imports and that are not there. @return list<string> */
    private static function missing(string $code, string $folder, string $projectPath): array
    {
        // Nothing installed (a copy without vendor/): nothing can be said.
        if (!is_dir("{$projectPath}/vendor/filament")) {
            return [];
        }
        $missing = [];
        preg_match_all('/^[ \t]*(?:import\b[^\'"\n;]*|@import\s+(?:url\(\s*)?)[\'"]((?:\.{1,2}\/)+vendor\/[^\'"\n*]+)[\'"]/m', $code, $m);
        foreach ($m[1] as $import) {
            if (array_filter(['', '.js', '.css', '.scss', '/index.js'], static fn (string $end) => is_file("{$folder}/{$import}{$end}")) === []) {
                $missing[] = $import;
            }
        }

        return array_values(array_unique($missing));
    }

    /** Forms, tables or notifications of Filament in a component or a view of the app, not in its panel. */
    private static function usedOutsideThePanel(string $projectPath): bool
    {
        foreach (BladeFiles::in($projectPath) as $relative => $absolute) {
            if (!str_contains($relative, 'views/vendor/') && preg_match('/@livewire\s*\(\s*[\'"](?:filament\.)?(?:livewire\.)?notifications[\'"]|<livewire:notifications\b/', (string) file_get_contents($absolute))) {
                return true;
            }
        }
        $index = null;
        foreach (PhpFiles::in($projectPath, ['app', 'src']) as $absolute) {
            $code = (string) file_get_contents($absolute);
            if (!preg_match('/\bInteractsWith(?:Forms|Table|Infolists|Actions)\b/', $code) || ($stmts = SourceEdits::parse($code)) === null) {
                continue;
            }
            foreach (SourceEdits::walk($stmts) as $class) {
                if ($class instanceof \PhpParser\Node\Stmt\Class_ && $class->getTraitUses() !== [] && !self::extendsFilament($index ??= new ClassIndex($projectPath), $class)
                    && array_filter($class->getTraitUses(), static fn ($use) => array_filter($use->traits, static fn ($t) => str_starts_with(ClassIndex::resolved($t), 'Filament\\')) !== []) !== []) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function extendsFilament(ClassIndex $index, \PhpParser\Node\Stmt\Class_ $class, int $depth = 0): bool
    {
        if ($class->extends === null || $depth > 8) {
            return false;
        }
        $parent = ClassIndex::resolved($class->extends);
        if (str_starts_with($parent, 'Filament\\')) {
            return true;
        }
        $declaration = $index->declaration($parent);

        return ($declaration['node'] ?? null) instanceof \PhpParser\Node\Stmt\Class_ && self::extendsFilament($index, $declaration['node'], $depth + 1);
    }

    private static function hasDirectives(string $projectPath): bool
    {
        foreach (BladeFiles::in($projectPath) as $relative => $absolute) {
            if (!str_contains($relative, 'views/vendor/') && str_contains((string) file_get_contents($absolute), '@filamentScripts')) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, string> relative => absolute */
    private static function assets(string $projectPath): array
    {
        $found = [];
        foreach (['resources/js', 'resources/css', 'resources/sass', 'resources/scss'] as $folder) {
            foreach (is_dir("{$projectPath}/{$folder}") ? AppFolders::files("{$projectPath}/{$folder}") : [] as $file) {
                if (in_array($file->getExtension(), ['js', 'ts', 'mjs', 'css', 'scss'], true) && !str_contains($file->getFilename(), '.min.')) {
                    $found[substr($file->getPathname(), strlen($projectPath) + 1)] = $file->getPathname();
                }
            }
        }
        ksort($found);

        return $found;
    }

    /**
     * Servers run composer install, which only post-autoload-dump follows: where Filament's own installer puts it.
     *
     * @param list<string> $notes
     */
    private static function publish(string $projectPath, array &$notes): bool
    {
        $file = "{$projectPath}/composer.json";
        $json = (string) @file_get_contents($file);
        $hooks = (array) (json_decode($json, true)['scripts']['post-autoload-dump'] ?? []);
        if (preg_grep('/filament:(?:upgrade|assets)/', array_filter($hooks, 'is_string')) !== []) {
            return false;
        }
        $line = json_encode(self::PUBLISH, JSON_UNESCAPED_SLASHES);
        $new = (string) preg_replace_callback('/("post-autoload-dump"\s*:\s*\[)(.*?"(?=\s*\]))(\s*\])/s', static function (array $m) use ($line): string {
            preg_match('/\n([ \t]*)"/', $m[2], $indent);

            return $m[1] . $m[2] . ',' . (isset($indent[1]) ? "\n{$indent[1]}" : ' ') . $line . $m[3];
        }, $json, 1);
        if ($new === $json || !in_array(self::PUBLISH, (array) (json_decode($new, true)['scripts']['post-autoload-dump'] ?? []), true)) {
            $notes[] = 'Filament 3\'s scripts and styles are files in public/, published by php artisan filament:upgrade: add it to "post-autoload-dump" in composer.json, so that every composer install does it.';

            return false;
        }
        file_put_contents($file, $new);
        $notes[] = 'composer install now publishes Filament\'s scripts and styles in public/ (php artisan filament:upgrade, in composer.json).';

        return true;
    }
}
