<?php

declare(strict_types=1);

namespace Gradus\Baseline;

use Gradus\Upgrade\Rule\PhpFiles;
use Gradus\Upgrade\Rule\SourceEdits;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;

/**
 * GET routes whose own code empties the database (seen: api/command/refresh-seed → Artisan::call('migrate:refresh --seed')).
 * Nothing in the address says so, and one visit takes away the data, and the test user, every other page is compared with.
 */
final class DatabaseResets
{
    private const RESETS = '/[\'"\s](migrate:(?:fresh|refresh|reset|rollback)|db:wipe)\b|(?:->|::)(dropAllTables)\s*\(/';

    /**
     * @param list<Route> $routes
     * @return array<string, string> route URI => the command it runs
     */
    public static function in(string $projectPath, array $routes): array
    {
        $composer = json_decode((string) @file_get_contents("{$projectPath}/composer.json"), true);
        $prefixes = (array) ($composer['autoload']['psr-4'] ?? []) + ['App\\' => 'app/'];
        $found = [];
        $closures = null;
        foreach ($routes as $route) {
            if (!in_array('GET', $route->methods, true) || !$route->isApplicationRoute()) {
                continue;
            }
            if ($route->action === 'Closure') {
                foreach ($closures ??= self::closures($projectPath) as $uri => $command) {
                    if ($route->uri === $uri || str_ends_with('/' . $route->uri, "/{$uri}")) {
                        $found[$route->uri] = $command;
                    }
                }
                continue;
            }
            [$class, $method] = array_pad(explode('@', $route->action, 2), 2, '__invoke');
            foreach ($prefixes as $prefix => $folders) {
                foreach (str_starts_with($class, (string) $prefix) ? (array) $folders : [] as $folder) {
                    $code = (string) @file_get_contents("{$projectPath}/" . rtrim((string) $folder, '/') . '/' . str_replace('\\', '/', substr($class, strlen((string) $prefix))) . '.php');
                    if (preg_match(self::RESETS, $code) && ($command = self::runs($code, $method)) !== null) {
                        $found[$route->uri] = $command;
                    }
                }
            }
        }

        return $found;
    }

    /** What the method runs, itself or through another method of its class. */
    private static function runs(string $code, string $method): ?string
    {
        $methods = [];
        foreach (SourceEdits::walk(SourceEdits::parse($code) ?? []) as $node) {
            if ($node instanceof Stmt\ClassMethod) {
                $methods[strtolower($node->name->toString())] = SourceEdits::text($code, $node);
            }
        }
        $todo = [strtolower($method)];
        $seen = [];
        while (($name = array_shift($todo)) !== null) {
            if (isset($seen[$name]) || !isset($methods[$name])) {
                continue;
            }
            $seen[$name] = true;
            if (preg_match(self::RESETS, $methods[$name], $m)) {
                return $m[1] !== '' ? $m[1] : $m[2];
            }
            preg_match_all('/(?:\$this->|self::|static::)(\w+)\s*\(/', $methods[$name], $calls);
            $todo = [...$todo, ...array_map('strtolower', $calls[1])];
        }

        return null;
    }

    /** @return array<string, string> address in the route files => the command its closure runs */
    private static function closures(string $projectPath): array
    {
        $found = [];
        foreach (PhpFiles::in($projectPath, ['routes']) as $file) {
            $code = (string) file_get_contents($file);
            foreach (preg_match(self::RESETS, $code) ? SourceEdits::walk(SourceEdits::parse($code) ?? []) : [] as $node) {
                if (!$node instanceof Expr\StaticCall && !$node instanceof Expr\MethodCall) {
                    continue;
                }
                $arguments = array_values(array_filter($node->args, static fn (Node $a) => $a instanceof Node\Arg));
                if ($node->name instanceof Node\Identifier && in_array($node->name->toString(), ['get', 'any', 'match'], true)) {
                    $uri = null;
                    foreach ($arguments as $argument) {
                        if ($uri === null && $argument->value instanceof Scalar\String_) {
                            $uri = trim($argument->value->value, '/');
                        } elseif ($uri !== null && $uri !== '' && ($argument->value instanceof Expr\Closure || $argument->value instanceof Expr\ArrowFunction)
                            && preg_match(self::RESETS, SourceEdits::text($code, $argument->value), $m)) {
                            $found[$uri] = $m[1] !== '' ? $m[1] : $m[2];
                        }
                    }
                }
            }
        }

        return $found;
    }
}
