<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;

/**
 * Backpack 6 split the admin panel's look from the rest: its settings went from config/backpack/base.php to ui.php, its
 * views to a theme package (data/companions.json installs the one that looks like Backpack 5), and the "backpack::" view
 * namespace is gone. The app's settings and its own versions of those views follow, or the panel would lose its name,
 * logo and menu without an error (Backpack 6 upgrade guide, steps 3, 8, 9, 18.B, 20, 21 and 24).
 */
final class BackpackSixRule implements CodeRule
{
    private const BASE = 'config/backpack/base.php';
    private const UI = 'config/backpack/ui.php';
    private const THEME = 'theme-coreuiv2';
    private const VIEWS = 'resources/views/vendor/backpack';
    /** Settings of base.php nothing reads any more. */
    private const GONE = ['cachebusting_string', 'view_namespace'];
    private const CLASSES = ['header_class' => 'header', 'body_class' => 'body', 'sidebar_class' => 'sidebar', 'footer_class' => 'footer'];
    private const VIEW = 'backpack::((?:layouts|inc|auth|errors|widgets)\.[\w.\-]+|blank|dashboard|my_account)';

    public function id(): string
    {
        return 'backpack6-panel';
    }

    public function title(): string
    {
        return 'Backpack 6: the panel\'s settings in config/backpack/ui.php, and the app\'s own panel views where the theme looks for them';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->packageReachesMajor('backpack/crud', 6);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $package = "{$projectPath}/vendor/backpack/crud/src/config/backpack/ui.php";
        $theme = "{$projectPath}/vendor/backpack/" . self::THEME;
        if (!is_file($package) || !is_dir($theme)) {
            return new RuleOutcome([], ['Backpack 6 moved the panel\'s settings to config/backpack/ui.php and its views to themes: follow steps 8, 9, 20 and 21 of https://backpackforlaravel.com/docs/6.x/upgrade-guide for the theme this app uses.']);
        }
        $changed = $notes = [];
        $write = static function (string $file, string $code) use ($projectPath, &$changed): void {
            @mkdir(dirname("{$projectPath}/{$file}"), 0777, true);
            if (file_put_contents("{$projectPath}/{$file}", $code) !== false) {
                $changed[] = $file;
            }
        };

        $moved = array_keys(self::settings((string) file_get_contents($package)));
        if (is_file("{$projectPath}/" . self::BASE) && !is_file("{$projectPath}/" . self::UI)) {
            $base = (string) file_get_contents("{$projectPath}/" . self::BASE);
            $namespace = isset(self::settings($base)['view_namespace']) ? trim(SourceEdits::text($base, self::settings($base)['view_namespace']->value), '\'"') : 'backpack::';
            if ($namespace !== 'backpack::') {
                $notes[] = "The panel took its views from {$namespace} (view_namespace in " . self::BASE . '), which is now the theme\'s: ' . self::UI . ' says backpack.' . self::THEME . '::. Move the app\'s views to ' . self::VIEWS . '/' . self::THEME . ', or name your own theme there.';
            }
            [$newBase, $ui, $classes] = self::split($base, (string) file_get_contents($package));
            if ($newBase !== $base) {
                $write(self::BASE, $newBase);
                $write(self::UI, $ui);
                $config = (string) @file_get_contents("{$theme}/config/" . self::THEME . '.php');
                if (($own = self::withClasses($config, $classes)) !== $config) {
                    $write('config/backpack/' . self::THEME . '.php', $own);
                }
            }
        }

        foreach (is_dir("{$projectPath}/" . self::VIEWS . '/base') && !is_dir("{$projectPath}/" . self::VIEWS . '/ui') ? iterator_to_array(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("{$projectPath}/" . self::VIEWS . '/base', \FilesystemIterator::SKIP_DOTS)), false) : [] as $view) {
            $name = substr($view->getPathname(), strlen("{$projectPath}/" . self::VIEWS . '/base/'));
            // The theme comes before "ui": its own version of a view would win over the app's.
            $to = $name === 'inc/sidebar_content.blade.php' ? 'ui/inc/menu_items.blade.php' : (is_file("{$theme}/resources/views/{$name}") ? self::THEME : 'ui') . "/{$name}";
            @mkdir(dirname("{$projectPath}/" . self::VIEWS . "/{$to}"), 0777, true);
            if (rename($view->getPathname(), "{$projectPath}/" . self::VIEWS . "/{$to}")) {
                array_push($changed, self::VIEWS . "/base/{$name}", self::VIEWS . "/{$to}");
                if (preg_match('#^(?:layouts/|auth/|inc/(?:head|scripts|styles|main_header|sidebar|menu)\.)#', $name)) {
                    $notes[] = self::VIEWS . "/{$to} is the app's own version of a view the theme rewrote: compare it with vendor/backpack/" . self::THEME . "/resources/views/{$name} (scripts and styles load in another way).";
                }
            }
        }
        foreach (['', '/inc', '/layouts', '/auth', '/widgets'] as $folder) {
            @rmdir("{$projectPath}/" . self::VIEWS . "/base{$folder}");
        }
        @rmdir("{$projectPath}/" . self::VIEWS . '/base');

        $files = iterator_to_array(PhpFiles::in($projectPath, ['app', 'routes', 'config', 'resources']));
        foreach (BladeFiles::in($projectPath) as $relative => $absolute) {
            $files[is_string($relative) ? $relative : substr($absolute, strlen($projectPath) + 1)] = $absolute;
        }
        foreach ($files as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            $new = self::convert($code, str_ends_with($absolute, '.blade.php'), $moved);
            if ($new !== $code) {
                $write($relative, $new);
            }
        }
        foreach (PhpFiles::in($projectPath, ['app']) as $relative => $absolute) {
            if (preg_match('/[\'"](address_algolia|color_picker)[\'"]/', (string) file_get_contents($absolute), $m)) {
                $notes[] = "{$relative} uses {$m[1]}, which Backpack 6 removed: " . ($m[1] === 'color_picker' ? 'color does the same.' : 'google_address is the closest one.');
            }
        }
        if ($changed !== []) {
            $notes[] = 'Backpack 6 keeps its scripts and styles in storage/app/public/basset: on every deploy run php artisan storage:link and php artisan basset:cache (the first visit downloads them otherwise). public/packages can go, unless the app added files of its own there. composer/package-versions-deprecated can go too, if only config/backpack/base.php used it.';
        }

        return new RuleOutcome(array_values(array_unique($changed)), $notes);
    }

    /**
     * @param string $base the app's config/backpack/base.php (Backpack 4 or 5)
     * @param string $ui the package's own ui.php
     * @return array{string, string, array<string, string>} base.php without what moved, ui.php with the app's values, the
     *                                                      classes of the page's parts (theme's setting => PHP value)
     */
    public static function split(string $base, string $ui): array
    {
        $ours = self::settings($base);
        $theirs = self::settings($ui);
        $classes = [];
        $edits = new SourceEdits();
        $uiEdits = new SourceEdits();
        foreach ($ours as $key => $item) {
            $value = SourceEdits::text($base, $item->value);
            if (isset(self::CLASSES[$key])) {
                $classes[self::CLASSES[$key]] = $value;
            } elseif ($key === 'component_view_namespaces') {
                if (preg_match_all('/[\'"]([\w.\-]+::[\w.\-]*)[\'"]/', $value, $m) && array_diff($m[1], ['backpack::widgets']) !== []) {
                    $uiEdits->insert(self::end($ui), "\n    'component_view_namespaces' => " . str_replace('backpack::widgets', 'backpack.ui::widgets', $value) . ",\n");
                }
            } elseif (isset($theirs[$key]) && in_array($key, ['styles', 'scripts'], true)) {
                // Backpack's own files are the theme's business now; the app's stay.
                $own = array_filter($item->value instanceof Expr\Array_ ? $item->value->items : [], static fn ($i) => $i instanceof Node\ArrayItem && !($i->value instanceof Scalar\String_ && str_starts_with(ltrim($i->value->value, '/'), 'packages/')));
                if ($own !== []) {
                    $uiEdits->replace($theirs[$key]->value->getStartFilePos(), $theirs[$key]->value->getEndFilePos() + 1, "[\n" . implode('', array_map(static fn (Node $i) => '        ' . SourceEdits::text($base, $i) . ",\n", $own)) . '    ]');
                }
            } elseif (isset($theirs[$key]) && !in_array($key, self::GONE, true)) {
                if ($value !== SourceEdits::text($ui, $theirs[$key]->value)) {
                    $uiEdits->replace($theirs[$key]->value->getStartFilePos(), $theirs[$key]->value->getEndFilePos() + 1, $value);
                }
            } elseif (!in_array($key, self::GONE, true)) {
                continue;
            }
            $edits->replace(SourceEdits::itemStart($base, $item), SourceEdits::itemEnd($base, $item), '');
        }
        foreach (['view_namespace', 'view_namespace_fallback'] as $key) {
            if (isset($theirs[$key])) {
                $uiEdits->replace($theirs[$key]->value->getStartFilePos(), $theirs[$key]->value->getEndFilePos() + 1, "'backpack." . self::THEME . "::'");
            }
        }

        return [$edits->applyTo($base), $edits->isEmpty() ? $ui : $uiEdits->applyTo($ui), $classes];
    }

    /**
     * @param list<string> $moved settings that went from base.php to ui.php
     */
    public static function convert(string $code, bool $blade, array $moved): string
    {
        if (!str_contains($code, 'backpack::') && !str_contains($code, 'backpack.base.')) {
            return $code;
        }
        $keys = implode('|', array_map(static fn (string $k) => preg_quote($k, '/'), $moved));
        $code = $keys === '' ? $code : (string) preg_replace("/([\'\"])backpack\.base\.({$keys})(?=[\'\".])/", '$1backpack.ui.$2', $code);
        // Translations keep the name ("backpack::base.dashboard"); a property's default cannot call a function.
        $before = $blade ? '(?<!trans\()(?<!__\()(?<!lang\()(?<!choice\()' : '(?<=view\(|make\()';

        return (string) preg_replace('/' . $before . '([\'"])' . self::VIEW . '\1/', 'backpack_view($1$2$1)', $code);
    }

    /** @param array<string, string> $classes */
    private static function withClasses(string $config, array $classes): string
    {
        $edits = new SourceEdits();
        $theirs = self::settings($config)['classes'] ?? null;
        foreach ($theirs?->value instanceof Expr\Array_ ? $theirs->value->items : [] as $item) {
            $key = $item instanceof Node\ArrayItem && $item->key instanceof Scalar\String_ ? $item->key->value : '';
            if (isset($classes[$key]) && $classes[$key] !== SourceEdits::text($config, $item->value)) {
                $edits->replace($item->value->getStartFilePos(), $item->value->getEndFilePos() + 1, $classes[$key]);
            }
        }

        return $edits->applyTo($config);
    }

    /** @return array<string, Node\ArrayItem> the settings a config file returns, by name */
    private static function settings(string $code): array
    {
        $found = [];
        foreach (SourceEdits::parse($code) ?? [] as $statement) {
            foreach ($statement instanceof Stmt\Return_ && $statement->expr instanceof Expr\Array_ ? $statement->expr->items : [] as $item) {
                if ($item instanceof Node\ArrayItem && $item->key instanceof Scalar\String_) {
                    $found[$item->key->value] = $item;
                }
            }
        }

        return $found;
    }

    /** Where the array a config file returns closes. */
    private static function end(string $code): int
    {
        foreach (SourceEdits::parse($code) ?? [] as $statement) {
            if ($statement instanceof Stmt\Return_ && $statement->expr !== null) {
                return $statement->expr->getEndFilePos();
            }
        }

        return strlen($code);
    }
}
