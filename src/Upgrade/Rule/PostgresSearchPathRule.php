<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar\String_;

/**
 * Laravel 9 renamed the Postgres connection's `schema` option (the search path) to `search_path`: under the old name
 * it is ignored, and queries run against the public schema instead of the app's. The key is renamed in
 * config/database.php, in each pgsql connection that has `schema` and no `search_path`.
 */
final class PostgresSearchPathRule implements CodeRule
{
    public function id(): string
    {
        return 'laravel9-postgres-search-path';
    }

    public function title(): string
    {
        return 'Laravel 9: the Postgres connection\'s `schema` option is `search_path`';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->reachesLaravel(9);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $file = "{$projectPath}/config/database.php";
        $code = is_file($file) ? (string) file_get_contents($file) : '';
        if (!str_contains($code, 'pgsql') || ($stmts = SourceEdits::parse($code)) === null) {
            return new RuleOutcome([]);
        }
        $edits = new SourceEdits();
        foreach (SourceEdits::walk($stmts) as $node) {
            if (!$node instanceof Expr\Array_) {
                continue;
            }
            $keys = [];
            foreach ($node->items as $item) {
                if ($item?->key instanceof String_) {
                    $keys[$item->key->value] = $item;
                }
            }
            $driver = $keys['driver'] ?? null;
            if ($driver === null || !$driver->value instanceof String_ || $driver->value->value !== 'pgsql' || !isset($keys['schema']) || isset($keys['search_path'])) {
                continue;
            }
            $key = $keys['schema']->key;
            $quote = $code[$key->getStartFilePos()];
            $edits->replace($key->getStartFilePos(), $key->getEndFilePos() + 1, "{$quote}search_path{$quote}");
        }
        if ($edits->isEmpty()) {
            return new RuleOutcome([]);
        }
        file_put_contents($file, $edits->applyTo($code));

        return new RuleOutcome(['config/database.php']);
    }
}
