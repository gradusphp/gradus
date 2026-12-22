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
 * The same for a route that runs a seeder (Invextry's /demo → (new DevDemo())->run(), which starts with truncate()).
 */
final class DatabaseResets
{
    private const RESETS = '/[\'"\s](migrate:(?:fresh|refresh|reset|rollback)|db:wipe)\b|(?:->|::)(dropAllTables)\s*\(|[\'"\s](db:seed)\b|(?:->|::)(truncate)\s*\(\s*\)/';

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
                    if (($command = self::resetIn($code, $code) === null ? null : self::runs($code, $method)) !== null) {
                        $found[$route->uri] = $command;
                    }
                }
            }
        }

        return $found;
    }

    /** The command, or the seeder, a piece of a file runs. */
    private static function resetIn(string $piece, string $file): ?string
    {
        if (preg_match(self::RESETS, $piece, $m)) {
            return (string) array_values(array_filter(array_slice($m, 1), static fn (string $x) => $x !== ''))[0];
        }
        preg_match_all('/^use\s+Database\\\\Seeders\\\\(?:\w+\\\\)*(\w+)(?:\s+as\s+(\w+))?\s*;/m', $file, $uses, PREG_SET_ORDER);
        foreach ($uses as $use) {
            $name = $use[2] ?? $use[1];
            if (preg_match('/\bnew\s+' . $name . '\b|\b' . $name . '::class\b/', $piece)) {
                return $name;
            }
        }

        return preg_match('/\bnew\s+(\\\\?Database\\\\Seeders\\\\[\w\\\\]+|\w+Seeder)\b/', $piece, $m) ? $m[1] : null;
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
            if (($command = self::resetIn($methods[$name], $code)) !== null) {
                return $command;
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
            foreach (self::resetIn($code, $code) !== null ? SourceEdits::walk(SourceEdits::parse($code) ?? []) : [] as $node) {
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
                            && ($command = self::resetIn(SourceEdits::text($code, $argument->value), $code)) !== null) {
                            $found[$uri] = $command;
                        }
                    }
                }
            }
        }

        return $found;
    }
}
