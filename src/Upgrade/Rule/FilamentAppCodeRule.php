<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node;
use PhpParser\Node\Stmt;

/**
 * Filament 2's names in the app's own code and views, which filament/upgrade leaves as they are:
 * - route names have the panel's id: route('filament.resources.posts.index') → filament.admin.resources.posts.index;
 * - the panel's texts moved from filament:: to filament-panels::, only where the new version still has that text;
 * - <x-filament::widgets> → <x-filament-widgets::widgets>, still without the widgets canView() hides;
 * - $this->notify() and Filament::notify() → Notification::make()…->send();
 * - a page with an address of its own, getRoutes() with one Route::get(), says it in getRoutePath();
 * - copies of Filament 2's views in resources/views/vendor that nothing uses any more, or that would replace a component
 *   of Filament 3, go; those the app had changed stay, and are listed.
 */
final class FilamentAppCodeRule implements CodeRule
{
    private const VIEWS = 'resources/views/vendor';
    private const CHANGED_VIEWS = '.gradus/filament-views.json';

    public function id(): string
    {
        return 'filament3-app-code';
    }

    public function title(): string
    {
        return 'Filament 3: route names with the panel\'s id, the panel\'s texts, widgets, notifications and page addresses in the app\'s own code';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->packageReachesMajor('filament/filament', 3);
    }

    /** Before the packages change: which of the app's copies of Filament 2's views are not the package's own any more. */
    public static function setAside(string $projectPath): void
    {
        $file = "{$projectPath}/" . self::CHANGED_VIEWS;
        $version = json_decode((string) @file_get_contents("{$projectPath}/vendor/composer/installed.json"), true);
        foreach ($version['packages'] ?? [] as $package) {
            if (($package['name'] ?? '') === 'filament/filament' && !preg_match('/^v?2\./', (string) ($package['version'] ?? ''))) {
                return; // what an earlier step kept stays
            }
        }
        $changed = $same = [];
        foreach (['filament' => 'filament', 'filament-support' => 'support', 'forms' => 'forms', 'tables' => 'tables', 'notifications' => 'notifications'] as $namespace => $package) {
            $own = "{$projectPath}/vendor/filament/{$package}/resources/views";
            foreach (is_dir($own) ? self::views("{$projectPath}/" . self::VIEWS . "/{$namespace}") : [] as $relative => $absolute) {
                $flat = static fn (string $f): string => (string) preg_replace('/\s+/', '', (string) @file_get_contents($f));
                if ($flat($absolute) !== $flat("{$own}/{$relative}")) {
                    $changed[] = self::VIEWS . "/{$namespace}/{$relative}";
                } else {
                    $same[] = self::VIEWS . "/{$namespace}/{$relative}";
                }
            }
        }
        if ($changed !== [] || $same !== []) {
            @mkdir(dirname($file), 0700, true);
            file_put_contents($file, json_encode(['changed' => $changed, 'same' => $same], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        }
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = $this->dropShadowing($projectPath);
        $id = self::panelId($projectPath);
        $index = new ClassIndex($projectPath);
        $left = [];
        foreach (PhpFiles::in($projectPath, ['app', 'src', 'routes', 'config', 'resources/views']) as $relative => $absolute) {
            if (str_starts_with($relative, self::VIEWS . '/')) {
                continue;
            }
            $code = $new = (string) file_get_contents($absolute);
            if (!str_contains($code, 'ilament') && !str_contains($code, 'notify(')) {
                continue;
            }
            $new = $id === null ? $new : self::routeNames($new, $id);
            $new = self::texts($new, $projectPath);
            $new = str_ends_with($relative, '.blade.php') ? self::widgets($new) : self::classes($new, $index, $relative, $left);
            $left = [...$left, ...self::oldRouteNames($new, $relative, $projectPath)];
            if ($new !== $code) {
                file_put_contents($absolute, $new);
                $changed[] = $relative;
            }
        }

        $notes = $left === [] ? [] : ['Filament 2\'s names Gradus left as they are, not sure what they are: with Filament 3 a route is called filament.<panel id>.resources.…, and notify() is Notification::make()->title(…)->send(). Look at ' . implode('; ', array_slice($left, 0, 10)) . (count($left) > 10 ? '; and ' . (count($left) - 10) . ' more' : '') . '.'];

        return new RuleOutcome($changed, [...self::lostViews($projectPath), ...$notes]);
    }

    /** In every name the call is given, alone or in a list: routeIs('filament.pages.a', 'filament.resources.b.*'). */
    public static function routeNames(string $code, string $id): string
    {
        return (string) preg_replace_callback('/\b(?:route|to_route|routeIs|signedRoute|temporarySignedRoute|redirectToRoute|currentRouteNamed|Route::has|Route::is)\(\s*(?:\[?\s*(?:\'[^\'\n]*+\'|"[^"\n]*+")\s*,?\s*\]?\s*)++/', static fn (array $m): string => (string) preg_replace('/([\'"]filament\.)(?=(?:resources|pages|auth)\.)/', '${1}' . $id . '.', $m[0]), $code);
    }

    /** @return list<string> the names that look like Filament 2's routes and are no view of the app */
    private static function oldRouteNames(string $code, string $file, string $projectPath): array
    {
        $left = [];
        preg_match_all('/[\'"](filament\.(?:resources|pages|auth)\.[\w.*-]+)[\'"]/', $code, $names, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($names as $m) {
            $view = "{$projectPath}/resources/views/" . str_replace('.', '/', $m[1][0]);
            $before = substr($code, max(0, $m[0][1] - 30), min(30, $m[0][1]));
            if (!is_file("{$view}.blade.php") && !is_dir($view) && !preg_match('/view|include|extends|component|config/i', $before)) {
                $left[] = "{$file}:" . (substr_count($code, "\n", 0, $m[0][1]) + 1) . ": {$m[1][0]}";
            }
        }

        return $left;
    }

    private static function texts(string $code, string $projectPath): string
    {
        return (string) preg_replace_callback('/((?:\b(?:__|trans|trans_choice|Lang::get)|@lang)\(\s*[\'"])filament(::([\w\/-]+)\.([\w.-]+)[\'"])/', static function (array $m) use ($projectPath): string {
            $has = static fn (string $package): bool => preg_match('/[\'"]' . preg_quote((string) substr((string) strrchr('.' . $m[4], '.'), 1), '/') . '[\'"]\s*=>/', (string) @file_get_contents("{$projectPath}/vendor/filament/{$package}/resources/lang/en/{$m[3]}.php")) === 1;

            return !$has('support') && $has('filament') ? "{$m[1]}filament-panels{$m[2]}" : $m[0];
        }, $code);
    }

    public static function widgets(string $code): string
    {
        $code = (string) preg_replace_callback('/<x-filament::widgets(?![\w.-])((?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+)>/', static fn (array $m): string => '<x-filament-widgets::widgets'
            . preg_replace('/(?<=\s):widgets="([^"]+)"/', ':widgets="array_filter($1, fn ($widget) => ($widget instanceof \Filament\Widgets\WidgetConfiguration ? $widget->widget : $widget)::canView())"', $m[1]) . '>', $code);

        // Deprecated and empty in Filament 2 already.
        $code = (string) preg_replace('#[ \t]*<x-filament::notification-manager\s*/>[ \t]*\n?#', '', $code);

        return str_replace('</x-filament::widgets>', '</x-filament-widgets::widgets>', $code);
    }

    /** @param list<string> $left calls Gradus is not sure about */
    private static function classes(string $code, ClassIndex $index, string $file, array &$left): string
    {
        if (!preg_match('/notify\(|getRoutes\(|CanNotify/', $code) || ($stmts = SourceEdits::parse($code)) === null) {
            return $code;
        }
        $edits = new SourceEdits();
        $isStatus = static fn (Node $n): bool => ($n instanceof Node\Expr\MethodCall || $n instanceof Node\Expr\StaticCall) && $n->name instanceof Node\Identifier && $n->name->toString() === 'notify' && in_array(count($n->args), [2, 3], true)
            && $n->args[0] instanceof Node\Arg && $n->args[1] instanceof Node\Arg && $n->args[0]->name === null && $n->args[1]->name === null && !$n->args[0]->unpack && !$n->args[1]->unpack;
        $send = static function (Node\Expr\MethodCall|Node\Expr\StaticCall $call) use ($edits, $code): void {
            $status = $call->args[0]->value;
            $edits->replace($call->getStartFilePos(), $call->getEndFilePos() + 1, '\\Filament\\Notifications\\Notification::make()->title(' . SourceEdits::text($code, $call->args[1]->value) . ')->'
                . ($status instanceof Node\Scalar\String_ && in_array($status->value, ['success', 'warning', 'danger', 'info'], true) ? "{$status->value}()" : 'status(' . SourceEdits::text($code, $status) . ')') . '->send()');
        };
        foreach (SourceEdits::walk($stmts) as $node) {
            if ($node instanceof Node\Expr\StaticCall && $node->class instanceof Node\Name && ClassIndex::resolved($node->class) === 'Filament\\Facades\\Filament' && $isStatus($node)) {
                $send($node);
            }
            if (!$node instanceof Stmt\Class_ && !$node instanceof Stmt\Trait_) {
                continue;
            }
            // Only Filament's own notify(): a component of the app may have one of its own, with the same arguments.
            $traits = array_merge([], ...array_map(static fn (Stmt\TraitUse $use) => array_map(ClassIndex::resolved(...), $use->traits), $node->getTraitUses()));
            $filament = $node instanceof Stmt\Class_ && $node->getMethod('notify') === null
                && (in_array('Filament\\Http\\Livewire\\Concerns\\CanNotify', $traits, true) || ($index->libraryParent($node, 'Filament\\') !== null && !$index->appGives($node, ['notify'], 'Filament\\')));
            foreach (SourceEdits::walk($node->stmts) as $call) {
                if ($call instanceof Node\Expr\MethodCall && $call->var instanceof Node\Expr\Variable && $call->var->name === 'this' && $isStatus($call)) {
                    if ($filament) {
                        $send($call);
                    } elseif ($node instanceof Stmt\Trait_ && $node->getMethod('notify') === null) {
                        $left[] = "{$file}:{$call->getStartLine()}: \$this->notify() in a trait";
                    }
                } elseif ($filament && $call instanceof Node\Expr\MethodCall && $call->var instanceof Node\Expr\Variable && $call->name instanceof Node\Identifier && $call->name->toString() === 'notify'
                    && count($call->args) > 1) {
                    $left[] = "{$file}:{$call->getStartLine()}: notify()";
                }
            }
            if (!$node instanceof Stmt\Class_) {
                continue;
            }
            foreach ($node->getTraitUses() as $use) {
                if (count($use->traits) === 1 && $use->adaptations === [] && ClassIndex::resolved($use->traits[0]) === 'Filament\\Http\\Livewire\\Concerns\\CanNotify') {
                    $edits->replace($use->getStartFilePos(), $use->getEndFilePos() + 1, '');
                }
            }
            $method = $node->getMethod('getRoutes');
            $parent = $node->extends === null ? '' : ClassIndex::resolved($node->extends);
            if ($method !== null && $method->isStatic() && $node->getMethod('getRoutePath') === null && preg_match('/^Filament\\\\Pages\\\\(?:Page|Dashboard|SettingsPage)$/', $parent)
                && ($path = self::onlyRoute($method)) !== null) {
                $edits->replace($method->getStartFilePos(), $method->getEndFilePos() + 1, "public static function getRoutePath(): string\n    {\n        return " . var_export($path, true) . ";\n    }");
            }
        }

        return $edits->isEmpty() ? $code : $edits->applyTo($code);
    }

    /** The address in getRoutes(), when it registers this page there and nothing else: its own name, no middleware of its own. */
    private static function onlyRoute(Stmt\ClassMethod $method): ?string
    {
        $return = count($method->stmts ?? []) === 1 ? $method->stmts[0] : null;
        $closure = $return instanceof Stmt\Return_ ? $return->expr : null;
        $body = $closure instanceof Node\Expr\Closure ? $closure->stmts : [];
        $call = count($body) === 1 && $body[0] instanceof Stmt\Expression ? $body[0]->expr : ($closure instanceof Node\Expr\ArrowFunction ? $closure->expr : null);
        while ($call instanceof Node\Expr\MethodCall && $call->name instanceof Node\Identifier) {
            $argument = isset($call->args[0]) && $call->args[0] instanceof Node\Arg ? $call->args[0]->value : null;
            $own = $argument instanceof Node\Expr\StaticCall && $argument->name instanceof Node\Identifier ? $argument->name->toString() : '';
            if (!in_array([$call->name->toString(), $own], [['name', 'getSlug'], ['middleware', 'getMiddlewares']], true)) {
                return null;
            }
            $call = $call->var;
        }
        if (!$call instanceof Node\Expr\StaticCall || !$call->class instanceof Node\Name || !in_array(ClassIndex::resolved($call->class), ['Illuminate\\Support\\Facades\\Route', 'Route'], true)
            || !$call->name instanceof Node\Identifier || $call->name->toString() !== 'get' || count($call->args) !== 2
            || !$call->args[0] instanceof Node\Arg || !$call->args[0]->value instanceof Node\Scalar\String_ || !$call->args[1] instanceof Node\Arg
            || !$call->args[1]->value instanceof Node\Expr\ClassConstFetch || !$call->args[1]->value->class instanceof Node\Name || !in_array($call->args[1]->value->class->toLowerString(), ['static', 'self'], true)) {
            return null;
        }

        return '/' . ltrim($call->args[0]->value->value, '/');
    }

    /** The id of the app's only panel; null with several, or none that says it. */
    private static function panelId(string $projectPath): ?string
    {
        $ids = [];
        foreach (PhpFiles::in($projectPath, ['app']) as $absolute) {
            $code = (string) file_get_contents($absolute);
            if (preg_match('/extends\s+\\\\?(?:Filament\\\\)?PanelProvider\b/', $code)) {
                $ids[] = preg_match('/->id\(\s*[\'"]([\w-]+)[\'"]\s*\)/', $code, $m) ? $m[1] : null;
            }
        }

        return count($ids) === 1 ? $ids[0] : null;
    }

    /** @return list<string> the copies removed: git keeps them */
    private function dropShadowing(string $projectPath): array
    {
        $new = "{$projectPath}/vendor/filament/support/resources/views";
        $gone = [];
        foreach (is_dir($new) ? self::views("{$projectPath}/" . self::VIEWS . '/filament') : [] as $relative => $absolute) {
            $name = substr($relative, 0, -strlen('.blade.php'));
            $folder = str_ends_with($name, '/index') ? substr($name, 0, -6) : $name;
            foreach ([$folder, "{$folder}/index", $folder . '/' . basename($folder)] as $view) {
                if (is_file("{$new}/{$view}.blade.php")) {
                    unlink($absolute);
                    $gone[] = self::VIEWS . "/filament/{$relative}";
                    break;
                }
            }
        }

        // Copies never touched: Filament 3 has its views under other names, so only the app's own pages could still ask for one.
        $same = array_filter(self::kept($projectPath)['same'] ?? [], static fn (string $f) => is_file("{$projectPath}/{$f}"));
        $code = '';
        foreach ($same === [] ? [] : PhpFiles::in($projectPath, ['app', 'src', 'resources/views']) as $relative => $absolute) {
            $code .= in_array($relative, $same, true) ? '' : file_get_contents($absolute);
        }
        foreach ($same as $view) {
            [$namespace, $name] = explode('/', substr($view, strlen(self::VIEWS) + 1, -strlen('.blade.php')), 2);
            $name = str_replace('/', '.', (string) preg_replace('#/index$#', '', $name));
            if (!preg_match('/' . preg_quote($namespace, '/') . '::(?:' . preg_quote($name, '/') . '|' . preg_quote((string) preg_replace('/^components\./', '', $name), '/') . ')(?![\w.-])/', $code)) {
                unlink("{$projectPath}/{$view}");
                $gone[] = $view;
            }
        }

        return $gone;
    }

    /** @return array{changed?: list<string>, same?: list<string>} */
    private static function kept(string $projectPath): array
    {
        return json_decode((string) @file_get_contents("{$projectPath}/" . self::CHANGED_VIEWS), true) ?: [];
    }

    /** @return list<string> */
    private static function lostViews(string $projectPath): array
    {
        $changed = self::kept($projectPath)['changed'] ?? [];
        if ($changed === []) {
            return [];
        }

        return ['The app had its own version of ' . count($changed) . ' view(s) of Filament 2 (' . implode(', ', array_slice(array_map(static fn (string $f) => substr($f, strlen(self::VIEWS) + 1), $changed), 0, 6)) . (count($changed) > 6 ? ', …' : '')
            . '). Filament 3 does not use them: what they showed (a logo, a link, a button) is no longer there. Look at the panel in a browser, and add it back on the panel: brandLogo(), colors(), renderHook() (https://filamentphp.com/docs/3.x/panels/configuration).'];
    }

    /** @return array<string, string> relative to the folder => absolute */
    private static function views(string $folder): array
    {
        $views = [];
        foreach (is_dir($folder) ? new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) : [] as $file) {
            if (str_ends_with($file->getFilename(), '.blade.php')) {
                $views[substr($file->getPathname(), strlen($folder) + 1)] = $file->getPathname();
            }
        }
        ksort($views);

        return $views;
    }
}
