<?php

declare(strict_types=1);

namespace Gradus\Setup;

use Gradus\Baseline\Route;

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
     * @return array<string, string> parameter => value
     */
    public static function guess(array $routes, array $env): array
    {
        $wanted = [];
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
        if ($wanted === [] || ($pdo = self::connect($env)) === null) {
            return [];
        }
        $prefix = $env['DB_PREFIX'] ?? '';
        $values = [];
        foreach ($wanted as $name => $column) {
            $snake = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $name));
            // {company_id}, {companyId}: the id of a company.
            $names = $column === 'id' && preg_match('/^(\w+)_id$/', $snake, $m) ? [$snake, $m[1]] : [$snake];
            foreach (array_unique(array_merge(...array_map(static fn (string $n) => [self::plural($n), $n], $names))) as $table) {
                try {
                    $q = static fn (string $i) => $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql' ? '`' . str_replace('`', '', $i) . '`' : '"' . str_replace('"', '', $i) . '"';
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
