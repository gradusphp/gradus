<?php

declare(strict_types=1);

namespace Gradus\Upgrade;

use Gradus\Baseline\Baseline;
use Gradus\Baseline\Route;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

/**
 * The pages and actions that run a file of the app, from the routes recorded before the upgrade: what a broken class
 * takes down, also where the baseline opens nothing (saving a form). Only what the code shows: a controller, method by
 * method, or a class a controller names. For the rest it says that no route tells.
 */
final class AffectedRoutes
{
    private const SHOWN = 8;

    /** @var array<string, bool> route key => the baseline opened it and saw its content */
    private array $opened = [];

    /** @var array<string, string>|null class => file, for the controllers of the routes */
    private ?array $controllers = null;

    /** @param list<Route> $routes @param list<\Gradus\Baseline\Snapshot> $snapshots */
    public function __construct(private readonly string $path, private readonly array $routes, array $snapshots = [])
    {
        foreach ($snapshots as $snapshot) {
            if (!$snapshot->failed() && $snapshot->status < 300 && ($route = $this->routeOf($snapshot->path)) !== null) {
                $this->opened[$route->key()] = true;
            }
        }
    }

    public static function fromBaseline(string $path, string $baselineDir): ?self
    {
        try {
            $baseline = Baseline::load($baselineDir);
        } catch (\Throwable) {
            return null;
        }

        return new self($path, $baseline->routes, array_values($baseline->snapshots));
    }

    /**
     * What to write under a file: who uses it, and what the baseline does not check.
     *
     * @param (callable(string): bool)|null $broken whether a piece of the file's code is broken; null: the whole class is
     * @return list<string>
     */
    public function describe(string $file, ?callable $broken = null): array
    {
        [$routes, $through] = $this->reaching($file, $broken);
        if ($routes === []) {
            return ['no route leads straight to it: Gradus cannot tell which pages use it'];
        }
        $names = [];
        $unseen = [];
        foreach ($routes as $route) {
            $name = implode('|', array_diff($route->methods, ['HEAD'])) . ' /' . ltrim($route->uri, '/');
            $names[$name] = $name;
            if (!isset($this->opened[$route->key()])) {
                $unseen[$name] = $name;
            }
        }
        $by = 'used at least by' . ($through !== [] ? ' (through ' . implode(', ', array_slice($through, 0, 3)) . (count($through) > 3 ? ', …' : '') . ')' : '') . ': ' . self::list($names);
        if ($unseen === []) {
            return [$by];
        }

        return [$by, (count($unseen) === count($names) ? '' : self::list($unseen) . ': ') . 'not checked by the baseline, try ' . (count($unseen) === 1 ? 'it' : 'them') . ' by hand once the file is fixed'];
    }

    /** @return array{list<Route>, list<string>} the routes, and the controllers in between */
    private function reaching(string $file, ?callable $broken): array
    {
        $class = self::classIn((string) @file_get_contents("{$this->path}/{$file}"));
        if ($class === null) {
            return [[], []];
        }
        $direct = $this->routesTo($class, $file, $broken);
        if ($direct !== [] || in_array($file, $this->controllers(), true)) {
            return [$direct, []];
        }
        $routes = $through = [];
        foreach ($this->controllers() as $controller => $controllerFile) {
            $names = static fn (string $code): bool => self::names($code, $class);
            if ($names((string) file_get_contents("{$this->path}/{$controllerFile}")) && ($found = $this->routesTo($controller, $controllerFile, $names)) !== []) {
                $routes = [...$routes, ...$found];
                $through[] = $controllerFile;
            }
        }

        return [$routes, $through];
    }

    /** @return list<Route> */
    private function routesTo(string $class, string $file, ?callable $broken): array
    {
        $methods = $broken === null ? null : self::methodsWith((string) file_get_contents("{$this->path}/{$file}"), $broken);

        return array_values(array_filter($this->routes, static function (Route $route) use ($class, $methods): bool {
            [$at, $method] = explode('@', $route->action, 2) + [1 => '__invoke'];

            return strcasecmp(ltrim($at, '\\'), $class) === 0 && ($methods === null || in_array(strtolower($method), $methods, true));
        }));
    }

    /**
     * The methods that run the broken code, also through another method of the class; null for all of them (it is in the
     * constructor, or in the class itself: a trait, its parent).
     *
     * @return list<string>|null lower case
     */
    private static function methodsWith(string $code, callable $broken): ?array
    {
        try {
            $tree = (new ParserFactory())->createForHostVersion()->parse($code) ?? [];
        } catch (\Throwable) {
            return null;
        }
        $finder = new NodeFinder();
        $imports = '';
        foreach ($finder->findInstanceOf($tree, Node\Stmt\Use_::class) as $use) {
            $imports .= substr($code, $use->getStartFilePos(), $use->getEndFilePos() - $use->getStartFilePos() + 1) . "\n";
        }
        $bodies = [];
        $rest = $code;
        foreach ($finder->findInstanceOf($tree, Node\Stmt\ClassMethod::class) as $method) {
            $length = $method->getEndFilePos() - $method->getStartFilePos() + 1;
            $bodies[$method->name->toLowerString()] = substr($code, $method->getStartFilePos(), $length);
            $rest = substr_replace($rest, str_repeat(' ', $length), $method->getStartFilePos(), $length);
        }
        if ($broken($rest)) {
            return null;
        }
        $found = array_keys(array_filter($bodies, static fn (string $body) => $broken("<?php\n{$imports}\nclass X {\n{$body}\n}\n")));
        do {
            $count = count($found);
            foreach ($found === [] ? [] : $bodies as $name => $body) {
                if (!in_array($name, $found, true) && preg_match('/(?:\$this\s*->|(?:self|static)::)\s*(?:' . implode('|', $found) . ')\s*\(/i', $body)) {
                    $found[] = $name;
                }
            }
        } while (count($found) > $count);

        return $found === [] || in_array('__construct', $found, true) ? null : $found;
    }

    /** Whether the code names the class: written in full, or imported and then used. */
    private static function names(string $code, string $class): bool
    {
        $name = preg_quote($class, '/');
        $rest = (string) preg_replace('/^\s*use\s+\\\\?' . $name . '(?:\s+as\s+\w+)?\s*;/m', '', $code);
        if (preg_match('/(?<![\w\\\\])\\\\?' . $name . '(?![\w\\\\])/', $rest)) {
            return true;
        }
        if (!preg_match('/^\s*use\s+\\\\?' . $name . '(?:\s+as\s+(\w+))?\s*;/m', $code, $import)) {
            return false;
        }

        return preg_match('/(?<![\w\\\\$>])' . preg_quote($import[1] ?? substr((string) strrchr('\\' . $class, '\\'), 1), '/') . '\b/', $rest) === 1;
    }

    /** @return array<string, string> */
    private function controllers(): array
    {
        if ($this->controllers !== null) {
            return $this->controllers;
        }
        $this->controllers = [];
        $folders = (array) (json_decode((string) @file_get_contents("{$this->path}/composer.json"), true)['autoload']['psr-4'] ?? []);
        foreach ($this->routes as $route) {
            $class = ltrim(explode('@', $route->action)[0], '\\');
            foreach (isset($this->controllers[$class]) ? [] : $folders as $prefix => $dirs) {
                foreach (str_starts_with($class, (string) $prefix) ? (array) $dirs : [] as $dir) {
                    $file = ltrim(rtrim((string) $dir, '/') . '/' . str_replace('\\', '/', substr($class, strlen((string) $prefix))) . '.php', './');
                    if (is_file("{$this->path}/{$file}")) {
                        $this->controllers[$class] = $file;
                    }
                }
            }
        }

        return $this->controllers;
    }

    private static function classIn(string $code): ?string
    {
        if (!preg_match('/^\s*(?:(?:abstract|final|readonly)\s+)*(?:class|interface|trait|enum)\s+(\w+)/mi', $code, $class)) {
            return null;
        }

        return (preg_match('/^\s*(?:<\?php\s+)?(?:declare\([^)]*\);\s*)?namespace\s+([\w\\\\]+)\s*[;{]/mi', $code, $m) ? "{$m[1]}\\" : '') . $class[1];
    }

    /** The GET route a recorded address belongs to: the one written that way before one with parameters. */
    private function routeOf(string $address): ?Route
    {
        $address = trim((string) strtok($address, '?'), '/');
        $match = null;
        foreach ($this->routes as $route) {
            if (!in_array('GET', $route->methods, true)) {
                continue;
            }
            $uri = trim($route->uri, '/');
            if ($uri === $address) {
                return $route;
            }
            $pattern = '';
            foreach ($uri === '' ? [] : explode('/', $uri) as $i => $segment) {
                $slash = $i > 0 ? '/' : '';
                $part = implode('[^/]+', array_map(static fn (string $s) => preg_quote($s, '#'), preg_split('/\{\w+\??\}/', $segment) ?: []));
                $pattern .= str_contains($segment, '?}') ? "(?:{$slash}{$part})?" : $slash . $part;
            }
            if ($match === null && preg_match("#^{$pattern}$#", $address)) {
                $match = $route;
            }
        }

        return $match;
    }

    /** @param array<string, string> $names */
    private static function list(array $names): string
    {
        return implode(', ', array_slice($names, 0, self::SHOWN)) . (count($names) > self::SHOWN ? ' and ' . (count($names) - self::SHOWN) . ' more' : '');
    }
}
