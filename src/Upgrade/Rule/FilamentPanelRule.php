<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node;
use PhpParser\Node\Stmt;

/**
 * What Filament 3 asks of an app made for Filament 2 that its own upgrade rules (filament/upgrade) leave to people:
 * - the admin panel is a panel provider now, not config/filament.php: one is written, App\Providers\Filament\
 *   AdminPanelProvider, which reads the same settings from config/filament.php (kept), and registered;
 * - FilamentUser::canAccessFilament() became canAccessPanel(Panel $panel): the same method, the new signature;
 * - a Livewire component outside the panel, or a plain Widget, with a Filament table also needs Filament's forms (HasForms);
 * - a page that repeats a trait its Filament parent now uses itself (InteractsWithForms) stops loading: the copy goes;
 * - a table column's enum($labels) is gone: formatStateUsing() shows the same label, or the state when it has none.
 */
final class FilamentPanelRule implements CodeRule
{
    private const PROVIDER = 'app/Providers/Filament/AdminPanelProvider.php';

    public function id(): string
    {
        return 'filament3-panel';
    }

    public function title(): string
    {
        return 'Filament 3: the admin panel\'s provider from config/filament.php, canAccessPanel(), forms for tables outside the panel';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->packageReachesMajor('filament/filament', 3) || $step->packageReachesMajor('filament/support', 3);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = [];
        $notes = [];
        if ($this->writeProvider($projectPath, self::plugins($projectPath, $step), $notes)) {
            $changed[] = self::PROVIDER;
            $registered = $this->register($projectPath);
            if ($registered !== null) {
                $changed[] = $registered;
            }
        }
        $index = new ClassIndex($projectPath);
        foreach (PhpFiles::in($projectPath, ['app', 'src']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (!str_contains($code, 'canAccessFilament') && !str_contains($code, 'HasTable') && !str_contains($code, 'InteractsWithForms') && !str_contains($code, '->enum(')
                || ($stmts = SourceEdits::parse($code)) === null) {
                continue;
            }
            $edits = new SourceEdits();
            foreach (SourceEdits::walk($stmts) as $class) {
                if ($class instanceof Node\Expr\MethodCall && $class->name instanceof Node\Identifier && $class->name->toString() === 'enum'
                    && count($class->args) === 1 && $class->args[0] instanceof Node\Arg && !$class->args[0]->value instanceof Node\Expr\Closure && self::isColumn($class->var)) {
                    $labels = SourceEdits::text($code, $class->args[0]->value);
                    $edits->replace($class->name->getStartFilePos(), $class->getEndFilePos() + 1, "formatStateUsing(fn (\$state) => ({$labels})[\$state] ?? \$state)");
                    continue;
                }
                if (!$class instanceof Stmt\Class_) {
                    continue;
                }
                $method = $class->getMethod('canAccessFilament');
                if ($method !== null && $class->getMethod('canAccessPanel') === null) {
                    $close = (int) strpos($code, ')', $method->name->getEndFilePos());
                    $edits->replace($method->name->getStartFilePos(), $close + 1, 'canAccessPanel(\\Filament\\Panel $panel)');
                }
                $implements = array_map(static fn (Node\Name $n) => strtolower(ClassIndex::resolved($n)), $class->implements);
                $parent = $class->extends === null ? '' : strtolower(ClassIndex::resolved($class->extends));
                if (in_array('filament\tables\contracts\hastable', $implements, true) && !in_array('filament\forms\contracts\hasforms', $implements, true) 
                    // Filament's own tables, pages and relation managers have the forms; its plain Widget does not.
                    && (!str_starts_with($parent, 'filament\\') || ($index->declaration(ClassIndex::resolved($class->extends)) !== null && !self::parentUses($index, ClassIndex::resolved($class->extends), 'Filament\\Forms\\Concerns\\InteractsWithForms')))) {
                    $edits->insert(end($class->implements)->getEndFilePos() + 1, ', \\Filament\\Forms\\Contracts\\HasForms');
                    $edits->insert((int) strpos($code, '{', $class->name->getEndFilePos()) + 1, "\n    use \\Filament\\Forms\\Concerns\\InteractsWithForms;\n");
                }
                if (str_starts_with($parent, 'filament\\')) {
                    foreach ($class->getTraitUses() as $use) {
                        foreach ($use->traits as $trait) {
                            $name = ClassIndex::resolved($trait);
                            if (count($use->traits) === 1 && $use->adaptations === [] && self::parentUses($index, ClassIndex::resolved($class->extends), $name)) {
                                $edits->replace($use->getStartFilePos(), $use->getEndFilePos() + 1, '');
                            }
                        }
                    }
                }
            }
            if (!$edits->isEmpty()) {
                file_put_contents($absolute, $edits->applyTo($code));
                $changed[] = $relative;
            }
        }

        return new RuleOutcome($changed, $notes);
    }

    /** A chain that starts at a Filament table column's make(). */
    private static function isColumn(Node\Expr $expr): bool
    {
        while ($expr instanceof Node\Expr\MethodCall) {
            $expr = $expr->var;
        }

        return $expr instanceof Node\Expr\StaticCall && $expr->class instanceof Node\Name && str_starts_with(ClassIndex::resolved($expr->class), 'Filament\\Tables\\Columns\\');
    }

    /** True when a class above, in the library, uses the trait itself. */
    private static function parentUses(ClassIndex $index, string $class, string $trait, int $depth = 0): bool
    {
        $declaration = $depth > 12 ? null : $index->declaration($class);
        if ($declaration === null || !$declaration['node'] instanceof Stmt\Class_ || !str_contains(str_replace('\\', '/', $declaration['file']), '/vendor/')) {
            return false;
        }
        foreach ($declaration['node']->getTraitUses() as $use) {
            foreach ($use->traits as $used) {
                if (strcasecmp(ClassIndex::resolved($used), $trait) === 0) {
                    return true;
                }
            }
        }
        $node = $declaration['node'];

        return $node->extends !== null && self::parentUses($index, ClassIndex::resolved($node->extends), $trait, $depth + 1);
    }

    /**
     * Filament 2's plugins were active as soon as they were installed; Filament 3's are registered on the panel. Those
     * of the packages the app itself requires, and had before the step, when make() asks for nothing.
     *
     * @return list<string> class names
     */
    private static function plugins(string $projectPath, StepContext $step): array
    {
        $composer = json_decode((string) @file_get_contents("{$projectPath}/composer.json"), true);
        $installed = json_decode((string) @file_get_contents("{$projectPath}/vendor/composer/installed.json"), true);
        $plugins = [];
        foreach ($installed['packages'] ?? [] as $package) {
            $name = (string) ($package['name'] ?? '');
            if (!isset($composer['require'][$name], $step->lockedBefore[$name]) || str_starts_with($name, 'filament/') || !isset($package['install-path'])) {
                continue;
            }
            foreach ($package['autoload']['psr-4'] ?? [] as $directories) {
                foreach ((array) $directories as $directory) {
                    foreach (glob("{$projectPath}/vendor/composer/{$package['install-path']}/" . rtrim((string) $directory, '/') . '/*.php') ?: [] as $file) {
                        $code = (string) file_get_contents($file);
                        if (!str_contains($code, 'Filament\\Contracts\\Plugin') || ($stmts = SourceEdits::parse($code)) === null) {
                            continue;
                        }
                        foreach (SourceEdits::walk($stmts) as $class) {
                            $make = $class instanceof Stmt\Class_ && !$class->isAbstract() ? $class->getMethod('make') : null;
                            if ($make !== null && $make->isStatic() && array_filter($make->params, static fn (Node\Param $p) => $p->default === null && !$p->variadic) === []
                                && in_array('Filament\\Contracts\\Plugin', array_map(ClassIndex::resolved(...), $class->implements), true)) {
                                $plugins[] = $class->namespacedName->toString();
                            }
                        }
                    }
                }
            }
        }
        sort($plugins);

        return $plugins;
    }

    /**
     * @param list<string> $plugins
     * @param list<string> $notes
     */
    private function writeProvider(string $projectPath, array $plugins, array &$notes): bool
    {
        $config = (string) @file_get_contents("{$projectPath}/config/filament.php");
        if (!preg_match("/'path'\s*=>/", $config) || is_file("{$projectPath}/" . self::PROVIDER) || self::hasPanel($projectPath)) {
            return false;
        }
        @mkdir(dirname("{$projectPath}/" . self::PROVIDER), 0755, true);
        file_put_contents("{$projectPath}/" . self::PROVIDER, str_replace("            ->authMiddleware(", ($plugins === [] ? '' : "            // Filament 2 used these by itself, as soon as they were installed.\n            ->plugins([" . implode(', ', array_map(static fn (string $p) => "\\{$p}::make()", $plugins)) . "])\n") . "            ->authMiddleware(", <<<'PHP'
            <?php

            namespace App\Providers\Filament;

            use Filament\Pages\Auth\Login;
            use Filament\Panel;
            use Filament\PanelProvider;

            /**
             * Written by Gradus for Filament 3: the admin panel Filament 2 built from config/filament.php, with the same settings,
             * still read from that file. Classes Filament 3 no longer has (MirrorConfigToSubpackages) are left out.
             */
            class AdminPanelProvider extends PanelProvider
            {
                public function panel(Panel $panel): Panel
                {
                    $config = config('filament', []);
                    $existing = static fn (array $classes): array => array_values(array_filter($classes, static fn ($class) => is_string($class) && class_exists($class)));
                    $login = $config['auth']['pages']['login'] ?? null;

                    $panel = $panel
                        ->default()
                        ->id('admin')
                        ->path(array_key_exists('path', $config) ? (string) $config['path'] : 'admin')
                        ->domain($config['domain'] ?? null)
                        ->homeUrl($config['home_url'] ?? null)
                        ->brandName($config['brand'] ?? config('app.name'))
                        ->authGuard($config['auth']['guard'] ?? 'web')
                        ->login(is_string($login) && is_a($login, Login::class, true) ? $login : Login::class)
                        ->darkMode((bool) ($config['dark_mode'] ?? false))
                        ->sidebarCollapsibleOnDesktop((bool) ($config['layout']['sidebar']['is_collapsible_on_desktop'] ?? false))
                        ->discoverResources(in: $config['resources']['path'] ?? app_path('Filament/Resources'), for: $config['resources']['namespace'] ?? 'App\\Filament\\Resources')
                        ->discoverPages(in: $config['pages']['path'] ?? app_path('Filament/Pages'), for: $config['pages']['namespace'] ?? 'App\\Filament\\Pages')
                        ->discoverWidgets(in: $config['widgets']['path'] ?? app_path('Filament/Widgets'), for: $config['widgets']['namespace'] ?? 'App\\Filament\\Widgets')
                        ->resources($existing($config['resources']['register'] ?? []))
                        ->pages($existing($config['pages']['register'] ?? []))
                        ->widgets($existing($config['widgets']['register'] ?? []))
                        ->middleware($existing($config['middleware']['base'] ?? []))
                        ->authMiddleware($existing($config['middleware']['auth'] ?? []));
                    if (is_string($config['layout']['max_content_width'] ?? null)) {
                        $panel->maxContentWidth($config['layout']['max_content_width']);
                    }

                    return ($config['database_notifications']['enabled'] ?? false) ? $panel->databaseNotifications() : $panel;
                }
            }

            PHP));
        $notes[] = 'Filament 3: ' . self::PROVIDER . ' is the admin panel now, with the settings of config/filament.php' . ($plugins === [] ? '' : ' and the plugins the app already had (' . implode(', ', array_map(static fn (string $p) => substr((string) strrchr("\\{$p}", '\\'), 1), $plugins)) . ')') . '. A theme, colors, ' . ($plugins === [] ? 'plugins' : 'options of the plugins') . ' and render hooks of Filament 2 are not in it: see https://filamentphp.com/docs/3.x/panels/upgrade-guide.';

        return true;
    }

    private static function hasPanel(string $projectPath): bool
    {
        foreach (PhpFiles::in($projectPath, ['app']) as $absolute) {
            if (preg_match('/extends\s+\\\\?(?:Filament\\\\)?PanelProvider\b/', (string) file_get_contents($absolute))) {
                return true;
            }
        }

        return false;
    }

    /** Added to the providers Laravel loads: bootstrap/providers.php (Laravel 11's), else config/app.php. */
    private function register(string $projectPath): ?string
    {
        $line = 'App\\Providers\\Filament\\AdminPanelProvider::class,';
        foreach (['bootstrap/providers.php' => '/return\s*\[\s*\n/', 'config/app.php' => '/(App\\\\Providers\\\\RouteServiceProvider::class,[^\n]*\n)/'] as $file => $anchor) {
            $code = (string) @file_get_contents("{$projectPath}/{$file}");
            if ($code === '' || str_contains($code, 'AdminPanelProvider')) {
                continue;
            }
            $new = $file === 'bootstrap/providers.php'
                ? (string) preg_replace($anchor, "$0    {$line}\n", $code, 1)
                : (string) preg_replace($anchor, "$1        {$line}\n", $code, 1);
            if ($new !== $code) {
                file_put_contents("{$projectPath}/{$file}", $new);

                return $file;
            }
        }

        return null;
    }
}
