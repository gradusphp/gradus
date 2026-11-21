<?php

declare(strict_types=1);

namespace LaravelUpgrader\Upgrade\Rule;

use LaravelUpgrader\Upgrade\Shell;
use LaravelUpgrader\Upgrade\StepContext;
use PhpParser\Node;
use PhpParser\Node\Expr;

/**
 * Two routes with the same name: up to Laravel 10 the name resolves to the last one registered,
 * in Laravel 12 to the first (and `route:cache` refuses duplicates). Seen in a real app: route()
 * calls started building a different URL and threw for a missing parameter.
 *
 * Runs on the old version, before Composer: it asks the app which route each name resolves to today,
 * then removes ->name() from the other routes. Their URLs keep working; the name keeps pointing where
 * it did, on any version.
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
            if ($route['name'] !== null) {
                $byName[$route['name']][] = $route;
            }
        }
        $losers = [];
        foreach ($byName as $name => $group) {
            if (count($group) > 1) {
                foreach ($group as $route) {
                    if (!$route['winner']) {
                        $losers[] = $route;
                    }
                }
            }
        }
        if ($losers === []) {
            return new RuleOutcome([], $notes);
        }

        $changed = [];
        $definitions = $this->namedDefinitions($projectPath);
        $edits = [];
        foreach ($losers as $route) {
            $definition = self::bestDefinition($definitions, $route);
            // The definition must belong to this route only: no other route has it as its best match.
            $owners = $definition === null ? [] : array_filter($routes, static fn (array $r) => self::bestDefinition($definitions, $r) === $definition);
            if ($definition === null || count($owners) !== 1) {
                $notes[] = "Route name \"{$route['name']}\" is used by several routes; could not locate {$route['uri']} unambiguously: remove the duplicate name by hand.";
                continue;
            }
            $edits[$definition['file']] ??= new SourceEdits();
            $edits[$definition['file']]->replace($definition['nameStart'], $definition['nameEnd'], '');
            $notes[] = "Route {$route['uri']} no longer carries the name \"{$route['name']}\" (it pointed to another route on the current version).";
        }
        foreach ($edits as $file => $fileEdits) {
            $absolute = "{$projectPath}/{$file}";
            file_put_contents($absolute, $fileEdits->applyTo((string) file_get_contents($absolute)));
            $changed[] = $file;
        }

        return new RuleOutcome($changed, $notes);
    }

    /** @return list<array{name: ?string, uri: string, methods: list<string>, winner: bool}> in registration order */
    private function registeredRoutes(string $projectPath, string $php): array
    {
        $script = tempnam(sys_get_temp_dir(), 'lu-routes-') . '.php';
        file_put_contents($script, <<<'PHP'
            <?php
            chdir($argv[1]);
            require 'vendor/autoload.php';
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
            throw new \LaravelUpgrader\Upgrade\UpgradeFailed("Could not list the app's routes:\n" . $result->tail());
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
                $definitions[] = [
                    'file' => $relative,
                    'uri' => trim($uriArg->value->value, '/'),
                    'verb' => $verb,
                    'nameStart' => $node->var->getEndFilePos() + 1,
                    'nameEnd' => $node->getEndFilePos() + 1,
                ];
            }
        }

        return $definitions;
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
        // Route::get('/') inside a prefix group says nothing about where it lands: never a match.
        if ($definition['uri'] === '' || ($uri !== $definition['uri'] && !str_ends_with($uri, '/' . $definition['uri']))) {
            return false;
        }
        $methods = array_map('strtolower', (array) ($route['methods'] ?? []));

        return in_array($definition['verb'], ['any', 'match'], true) || in_array($definition['verb'], $methods, true);
    }
}
