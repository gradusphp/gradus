<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\Shell;
use Gradus\Upgrade\StepContext;
use PhpParser\Node;
use PhpParser\Node\Expr;

/**
 * Two routes with the same name: up to Laravel 10 the name resolves to the last one registered,
 * in Laravel 12 to the first (and `route:cache` refuses duplicates). Seen in a real app: route()
 * calls started building a different URL and threw for a missing parameter.
 *
 * Runs on the old version, before Composer: it asks the app which route each name resolves to today.
 * Preferred fix: move that route's definition before the others, so "first" and "last" agree and every
 * route keeps its name (Route::currentRouteName(), menus and language links stay the same). Only when the
 * URIs cannot match the same paths, since definition order also decides matching. Otherwise ->name() is
 * removed from the other routes: their URLs keep working, but pages that read their name change.
 */
final class DuplicateRouteNamesRule implements CodeRule
{
    private const VERBS = ['get', 'post', 'put', 'patch', 'delete', 'options', 'any', 'match'];

    public function __construct(private readonly Shell $shell)
    {
    }

    public function id(): string
    {
        return 'duplicate-route-names';
    }

    public function title(): string
    {
        return 'Routes: one route per name (Laravel 11+ resolves duplicate names differently)';
    }

    public function appliesTo(StepContext $step): bool
    {
        return array_filter($step->majorsReached, static fn (int $m) => $m >= 11) !== [] && (int) $step->step->from <= 10;
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $routes = $this->registeredRoutes($projectPath, $step->phpBinary);
        $notes = [];
        foreach ($routes as $route) {
            if (str_contains($route['uri'], '{$')) {
                $notes[] = "Route URI \"{$route['uri']}\" contains \"{\$\": a typo for a parameter, or a literal path? Laravel treats it differently across versions.";
            }
        }

        $byName = [];
        foreach ($routes as $route) {
            // "api." is a group's name prefix on routes that have no name of their own: nothing calls route('api.').
            if ($route['name'] !== null && !str_ends_with($route['name'], '.')) {
                $byName[$route['name']][] = $route;
            }
        }
        $groups = array_filter($byName, static fn (array $group) => count($group) > 1);
        if ($groups === []) {
            return new RuleOutcome([], $notes);
        }

        $changed = $unlocated = [];
        $definitions = $this->namedDefinitions($projectPath);
        $edits = [];
        $sources = [];
        foreach ($groups as $name => $group) {
            // Same URI for all (custom /logout + Auth::routes()): route() builds the same URL whichever wins.
            if (count(array_unique(array_map(static fn (array $r) => trim((string) $r['uri'], '/'), $group))) === 1) {
                continue;
            }
            // Each route of the group must be located unambiguously: its definition is the best match of no other route.
            $located = [];
            foreach ($group as $route) {
                $definition = self::bestDefinition($definitions, $route);
                $owners = $definition === null ? [] : array_filter($routes, static fn (array $r) => self::bestDefinition($definitions, $r) === $definition);
                if ($definition === null || count($owners) !== 1) {
                    $unlocated[$name] = "Route name \"{$name}\" is used by several routes; could not locate {$route['uri']} unambiguously: fix the duplicate name by hand.";
                    continue 2;
                }
                $located[] = [$route, $definition];
            }
            $winner = array_values(array_filter($located, static fn (array $p) => $p[0]['winner']))[0] ?? null;
            $losers = array_values(array_filter($located, static fn (array $p) => !$p[0]['winner']));
            if ($winner === null) {
                continue;
            }
            [$winnerRoute, $winnerDef] = $winner;

            $file = $winnerDef['file'];
            $code = $sources[$file] ??= (string) file_get_contents("{$projectPath}/{$file}");
            [$from, $to] = self::wholeLines($code, $winnerDef['stmtStart'], $winnerDef['stmtEnd']);
            // Only whole lines move: nothing else may share them (a trailing // comment travels along).
            $ownLines = trim(substr($code, $from, $winnerDef['stmtStart'] - $from)) === ''
                && preg_match('#^\s*(//.*)?$#', substr($code, $winnerDef['stmtEnd'], $to - $winnerDef['stmtEnd']));
            if ($ownLines && self::canReorder($winner, $losers)) {
                $first = min(array_map(static fn (array $p) => $p[1]['stmtStart'], $losers));
                [$insertAt] = self::wholeLines($code, $first, $first);
                $edits[$file] ??= new SourceEdits();
                $edits[$file]->replace($from, $to, '');
                $edits[$file]->insert($insertAt, substr($code, $from, $to - $from));
                $notes[] = "Route name \"{$name}\": the definition of {$winnerRoute['uri']} moved before the other route(s) with that name, so Laravel 11+ resolves it to the same route as today. Every route keeps its name.";
                continue;
            }

            foreach ($losers as [$route, $definition]) {
                $edits[$definition['file']] ??= new SourceEdits();
                $edits[$definition['file']]->replace($definition['nameStart'], $definition['nameEnd'], '');
                $notes[] = "Route {$route['uri']} no longer carries the name \"{$name}\" (it pointed to {$winnerRoute['uri']} on the current version). Pages that read the current route's name (menus, language links) change on {$route['uri']}: review them.";
            }
        }
        foreach (self::loadedTwice(array_intersect_key($groups, $unlocated)) as $prefix => $names) {
            $unlocated = array_diff_key($unlocated, array_flip($names));
            $some = implode(', ', array_slice($names, 0, 3)) . (count($names) > 3 ? ', …' : '');
            $notes[] = count($names) . " route names ({$some}) each belong to two routes with the same address, one of them under \"{$prefix}/\": the same routes file seems to be loaded twice. From Laravel 11 route('{$names[0]}') leads to {$prefix}/, today it does not (forms and links on pages change address). In the code that loads the routes, register the ones under \"{$prefix}/\" last, or give their group a name prefix.";
        }
        $notes = [...$notes, ...array_values($unlocated)];
        foreach ($edits as $file => $fileEdits) {
            $absolute = "{$projectPath}/{$file}";
            file_put_contents($absolute, $fileEdits->applyTo($sources[$file] ?? (string) file_get_contents($absolute)));
            $changed[] = $file;
        }

        return new RuleOutcome($changed, $notes);
    }

    /**
     * Names whose two routes differ by a prefix only, which today's version does not choose: three or more with the same one.
     *
     * @param array<string, list<array{name: ?string, uri: string, methods: list<string>, winner: bool}>> $groups
     * @return array<string, list<string>> prefix => names
     */
    private static function loadedTwice(array $groups): array
    {
        $prefixes = [];
        foreach ($groups as $name => $group) {
            $uris = array_values(array_unique(array_map(static fn (array $r) => trim((string) $r['uri'], '/'), $group)));
            $winner = array_values(array_filter($group, static fn (array $r) => $r['winner']))[0]['uri'] ?? null;
            if (count($uris) !== 2 || $winner === null) {
                continue;
            }
            $winner = trim((string) $winner, '/');
            $other = $uris[0] === $winner ? $uris[1] : $uris[0];
            if ($winner === '' ? $other !== '' : str_ends_with($other, "/{$winner}")) {
                $prefixes[$winner === '' ? $other : substr($other, 0, -strlen("/{$winner}"))][] = (string) $name;
            }
        }

        return array_filter($prefixes, static fn (array $names) => count($names) >= 3);
    }

    /** @return list<array{name: ?string, uri: string, methods: list<string>, winner: bool}> in registration order */
    private function registeredRoutes(string $projectPath, string $php): array
    {
        $script = tempnam(sys_get_temp_dir(), 'lu-routes-') . '.php';
        file_put_contents($script, <<<'PHP'
            <?php
            chdir($argv[1]);
            // The class loader the app itself starts with: usually vendor/autoload.php, but artisan may name its own (Juzaweb).
            require preg_match('/^\s*require(?:_once)?\b[\s(]*__DIR__\s*\.\s*[\'"]\/([\w.\/-]*autoload\.php)[\'"]/m', (string) @file_get_contents('artisan'), $autoload) && is_file($autoload[1]) ? $autoload[1] : 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $collection = $app['router']->getRoutes();
            $out = [];
            foreach ($collection->getRoutes() as $route) {
                $name = $route->getName();
                $out[] = ['name' => $name, 'uri' => $route->uri(), 'methods' => $route->methods(), 'winner' => $name !== null && $collection->getByName($name) === $route];
            }
            echo "\n@@ROUTES@@" . json_encode($out);
            PHP);
        try {
            $result = $this->shell->run([$php, $script, $projectPath], $projectPath, 120);
        } finally {
            @unlink($script);
        }
        // Anything the app prints while booting comes before the marker.
        $marker = strrpos($result->output, '@@ROUTES@@');
        $routes = $marker !== false ? json_decode(substr($result->output, $marker + strlen('@@ROUTES@@')), true) : null;
        if (!is_array($routes)) {
            throw new \Gradus\Upgrade\UpgradeFailed("Could not list the app's routes:\n" . $result->tail());
        }

        return $routes;
    }

    /** @return list<array{file: string, uri: string, verb: string, nameStart: int, nameEnd: int}> ->name() calls on Route::verb(uri) */
    private function namedDefinitions(string $projectPath): array
    {
        $definitions = [];
        foreach (PhpFiles::in($projectPath, ['routes']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            $stmts = SourceEdits::parse($code);
            if ($stmts === null) {
                continue;
            }
            foreach (SourceEdits::walk($stmts) as $node) {
                if (!$node instanceof Expr\MethodCall || !$node->name instanceof Node\Identifier || $node->name->toString() !== 'name') {
                    continue;
                }
                $root = $node->var;
                while ($root instanceof Expr\MethodCall) {
                    $root = $root->var;
                }
                if (!$root instanceof Expr\StaticCall || !$root->name instanceof Node\Identifier || !$root->class instanceof Node\Name
                    || strtolower($root->class->getLast()) !== 'route' || !in_array(strtolower($root->name->toString()), self::VERBS, true)) {
                    continue;
                }
                $verb = strtolower($root->name->toString());
                $uriArg = $root->args[$verb === 'match' ? 1 : 0] ?? null;
                if (!$uriArg instanceof Node\Arg || !$uriArg->value instanceof Node\Scalar\String_) {
                    continue;
                }
                $statement = $node;
                while ($statement !== null && !$statement instanceof Node\Stmt\Expression) {
                    $statement = $statement->getAttribute('parent');
                }
                if ($statement === null) {
                    continue;
                }
                $definitions[] = [
                    'file' => $relative,
                    'uri' => trim($uriArg->value->value, '/'),
                    'verb' => $verb,
                    'nameStart' => $node->var->getEndFilePos() + 1,
                    'nameEnd' => $node->getEndFilePos() + 1,
                    'stmtStart' => $statement->getStartFilePos(),
                    'stmtEnd' => $statement->getEndFilePos() + 1,
                    // Top-level statements have no parent node: the file itself is their block.
                    'block' => ($parent = $statement->getAttribute('parent')) !== null ? spl_object_id($parent) : 0,
                    'chainRoot' => $root === $node->var,
                ];
            }
        }

        return $definitions;
    }

    /**
     * Moving a definition is safe when all routes of the name are defined in the same block and none of their URIs
     * can match a path another one matches (different segment counts, no optional parameters): then the order
     * only decides which route the name resolves to.
     *
     * @param array{array, array} $winner
     * @param list<array{array, array}> $losers
     */
    private static function canReorder(array $winner, array $losers): bool
    {
        [$winnerRoute, $winnerDef] = $winner;
        $segments = static fn (string $uri) => count(array_filter(explode('/', trim($uri, '/')), 'strlen'));
        if (str_contains($winnerRoute['uri'], '?}')) {
            return false;
        }
        foreach ($losers as [$route, $definition]) {
            if ($definition['file'] !== $winnerDef['file'] || $definition['block'] !== $winnerDef['block']
                || $definition['stmtStart'] > $winnerDef['stmtStart'] || str_contains($route['uri'], '?}')
                || $segments($route['uri']) === $segments($winnerRoute['uri'])) {
                return false;
            }
        }

        return true;
    }

    /** @return array{int, int} the full lines holding [$start, $end): from the line start to after its newline */
    private static function wholeLines(string $code, int $start, int $end): array
    {
        $lineStart = strrpos(substr($code, 0, $start), "\n");
        $lineStart = $lineStart === false ? 0 : $lineStart + 1;
        $newline = strpos($code, "\n", max($end - 1, $start));

        return [$lineStart, $newline === false ? strlen($code) : $newline + 1];
    }

    /**
     * The most specific definition for a route: the longest URI that the route's URI ends with.
     * A tie means two definitions could be this route: none is chosen.
     */
    private static function bestDefinition(array $definitions, array $route): ?array
    {
        $best = null;
        $tie = false;
        foreach ($definitions as $definition) {
            if (!self::matches($definition, $route)) {
                continue;
            }
            if ($best === null || strlen($definition['uri']) > strlen($best['uri'])) {
                [$best, $tie] = [$definition, false];
            } elseif (strlen($definition['uri']) === strlen($best['uri'])) {
                $tie = true;
            }
        }

        return $tie ? null : $best;
    }

    /** @param array{uri: string, verb: string} $definition */
    private static function matches(array $definition, array $route): bool
    {
        $uri = trim((string) $route['uri'], '/');
        // Route::get('/') only matches the root route: inside a prefix group it lands on the prefix, which says nothing.
        if ($definition['uri'] === '' ? $uri !== '' : ($uri !== $definition['uri'] && !str_ends_with($uri, '/' . $definition['uri']))) {
            return false;
        }
        $methods = array_map('strtolower', (array) ($route['methods'] ?? []));

        return in_array($definition['verb'], ['any', 'match'], true) || in_array($definition['verb'], $methods, true);
    }
}
