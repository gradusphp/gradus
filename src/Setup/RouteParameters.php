<?php

declare(strict_types=1);

namespace Gradus\Setup;

use Gradus\Baseline\Route;
use Gradus\Upgrade\Rule\ClassIndex;
use PhpParser\Node;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;

/**
 * Values for the required parameters of the app's GET routes, so the baseline records /contacts/{contact} too: the
 * first row of the table route model binding would look in ({contact} → contacts.id, {post:slug} → posts.slug,
 * {company_id} → companies.id). From
 * the copy's database, read only. A parameter with no match is left out: those pages are skipped, as before.
 */
final class RouteParameters
{
    /**
     * @param list<Route> $routes
     * @param array<string, string> $env the copy's .env
     * @param string|null $projectPath the copy: Filament's pages say in the code which model their {record} is
     * @return array<string, string> parameter => value; admin/posts/{record} => value when each address has its own
     */
    public static function guess(array $routes, array $env, ?string $projectPath = null): array
    {
        $wanted = [];
        $records = $projectPath === null ? [] : self::filamentRecords($routes, $projectPath);
        foreach ($routes as $route) {
            if (!in_array('GET', $route->methods, true)) {
                continue;
            }
            if (preg_match_all('/\{(\w+)(?::(\w+))?\}/', $route->uri, $m, PREG_SET_ORDER)) {
                foreach ($m as $p) {
                    $wanted[$p[1]] ??= $p[2] ?? 'id';
                }
            }
        }
        if (($wanted === [] && $records === []) || ($pdo = self::connect($env)) === null) {
            return [];
        }
        $prefix = $env['DB_PREFIX'] ?? '';
        $values = [];
        $q = static fn (string $i) => $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql' ? '`' . str_replace('`', '', $i) . '`' : '"' . str_replace('"', '', $i) . '"';
        foreach ($records as $address => [$table, $column]) {
            // A record in the trash is on no page: the first that is not, where the table has a trash.
            foreach ([' WHERE ' . $q('deleted_at') . ' IS NULL', ''] as $where) {
                try {
                    $value = $pdo->query('SELECT ' . $q($column) . ' FROM ' . $q($prefix . $table) . $where . ' ORDER BY 1 LIMIT 1')?->fetchColumn();
                } catch (\PDOException) {
                    continue;
                }
                if ($value !== false && $value !== null && $value !== '') {
                    $values[$address] = (string) $value;
                    break;
                }
            }
        }
        foreach ($wanted as $name => $column) {
            $snake = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $name));
            // {company_id}, {companyId}: the id of a company.
            $names = $column === 'id' && preg_match('/^(\w+)_id$/', $snake, $m) ? [$snake, $m[1]] : [$snake];
            foreach (array_unique(array_merge(...array_map(static fn (string $n) => [self::plural($n), $n], $names))) as $table) {
                try {
                    $value = $pdo->query('SELECT ' . $q($column) . ' FROM ' . $q($prefix . $table) . ' ORDER BY 1 LIMIT 1')?->fetchColumn();
                } catch (\PDOException) {
                    continue;
                }
                if ($value !== false && $value !== null && $value !== '') {
                    $values[$name] = (string) $value;
                    break;
                }
            }
        }

        return $values;
    }

    /**
     * Every Filament resource calls its parameter {record}: which table it is in, the page's class says ($resource, and
     * its $model), and by which column the model (getRouteKeyName()).
     *
     * @param list<Route> $routes
     * @return array<string, array{string, string}> address up to {record} => table and column
     */
    private static function filamentRecords(array $routes, string $projectPath): array
    {
        $index = null;
        $found = [];
        foreach ($routes as $route) {
            $end = strpos($route->uri, '{record}');
            if ($end === false || !in_array('GET', $route->methods, true) || !str_contains($route->action, '\\Pages\\')) {
                continue;
            }
            $address = substr($route->uri, 0, $end) . '{record}';
            $index ??= new ClassIndex($projectPath);
            $page = $index->declaration((string) strtok($route->action, '@'))['node'] ?? null;
            $resource = self::classIn($page, 'resource');
            $model = $resource === null ? null : self::classIn($index->declaration($resource)['node'] ?? null, 'model')
                ?? 'App\\Models\\' . preg_replace('/Resource$/', '', substr((string) strrchr("\\{$resource}", '\\'), 1));
            $class = $model === null ? null : $index->declaration($model)['node'] ?? null;
            if (isset($found[$address]) || !$class instanceof Stmt\Class_) {
                continue;
            }
            $table = self::propertyOf($class, 'table');
            $key = $class->getMethod('getRouteKeyName')?->stmts[0] ?? null;
            $primary = self::propertyOf($class, 'primaryKey');
            $snake = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', (string) $class->name));
            $found[$address] = [$table instanceof String_ ? $table->value : self::plural($snake),
                $key instanceof Stmt\Return_ && $key->expr instanceof String_ ? $key->expr->value : ($primary instanceof String_ ? $primary->value : 'id')];
        }

        return $found;
    }

    private static function classIn(?Node $class, string $property): ?string
    {
        $value = $class instanceof Stmt\Class_ ? self::propertyOf($class, $property) : null;

        return match (true) {
            $value instanceof Node\Expr\ClassConstFetch && $value->class instanceof Node\Name => ClassIndex::resolved($value->class),
            $value instanceof String_ => ltrim($value->value, '\\'),
            default => null,
        };
    }

    private static function propertyOf(Stmt\Class_ $class, string $name): ?Node\Expr
    {
        foreach ($class->getProperties() as $property) {
            foreach ($property->props as $prop) {
                if ($prop->name->toString() === $name) {
                    return $prop->default;
                }
            }
        }

        return null;
    }

    /** @param array<string, string> $env */
    private static function connect(array $env): ?\PDO
    {
        try {
            return match ($env['DB_CONNECTION'] ?? 'mysql') {
                'mysql', 'mariadb' => new \PDO(sprintf('mysql:host=%s;port=%s;dbname=%s', $env['DB_HOST'] ?? '127.0.0.1', $env['DB_PORT'] ?? '3306', $env['DB_DATABASE'] ?? ''), $env['DB_USERNAME'] ?? 'root', $env['DB_PASSWORD'] ?? '', [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]),
                'sqlite' => new \PDO('sqlite:' . ($env['DB_DATABASE'] ?? ''), null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]),
                'pgsql' => new \PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $env['DB_HOST'] ?? '127.0.0.1', $env['DB_PORT'] ?? '5432', $env['DB_DATABASE'] ?? ''), $env['DB_USERNAME'] ?? '', $env['DB_PASSWORD'] ?? '', [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]),
                default => null,
            };
        } catch (\PDOException) {
            return null;
        }
    }

    private static function plural(string $word): string
    {
        return match (true) {
            str_ends_with($word, 'y') && !preg_match('/[aeiou]y$/', $word) => substr($word, 0, -1) . 'ies',
            (bool) preg_match('/(s|x|z|ch|sh)$/', $word) => $word . 'es',
            default => $word . 's',
        };
    }
}
