<?php

declare(strict_types=1);

namespace LaravelUpgrader\Upgrade\Rule;

use LaravelUpgrader\Upgrade\StepContext;
use PhpParser\Node;
use PhpParser\Node\Expr;

/**
 * PHP 8.5 deprecates PDO::MYSQL_ATTR_* in favor of Pdo\Mysql::ATTR_* (PHP 8.4+). The replacement keeps
 * working on the PHP the app runs today, as in the Laravel 13 skeleton's config/database.php.
 */
final class PdoMysqlConstantsRule implements CodeRule
{
    public function id(): string
    {
        return 'php85-pdo-mysql-constants';
    }

    public function title(): string
    {
        return 'PHP 8.5: PDO::MYSQL_ATTR_* → Pdo\Mysql::ATTR_* (valid on older PHP too)';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->reachesPhp('8.5');
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = [];
        foreach (PhpFiles::in($projectPath, ['app', 'config', 'database', 'routes', 'bootstrap']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (!str_contains($code, 'MYSQL_ATTR_') || ($stmts = SourceEdits::parse($code)) === null) {
                continue;
            }
            $edits = new SourceEdits();
            foreach (SourceEdits::walk($stmts) as $node) {
                if (!$node instanceof Expr\ClassConstFetch || !$node->class instanceof Node\Name || !$node->name instanceof Node\Identifier) {
                    continue;
                }
                $class = strtolower(ltrim((string) ($node->class->getAttribute('resolvedName') ?? $node->class)->toString(), '\\'));
                $constant = $node->name->toString();
                if ($class !== 'pdo' || !str_starts_with($constant, 'MYSQL_ATTR_') || self::alreadyGuarded($node)) {
                    continue;
                }
                $new = 'ATTR_' . substr($constant, strlen('MYSQL_ATTR_'));
                $edits->replace($node->getStartFilePos(), $node->getEndFilePos() + 1, "(PHP_VERSION_ID >= 80500 ? \\Pdo\\Mysql::{$new} : \\PDO::{$constant})");
            }
            if (!$edits->isEmpty()) {
                file_put_contents($absolute, $edits->applyTo($code));
                $changed[] = $relative;
            }
        }

        return new RuleOutcome($changed);
    }

    private static function alreadyGuarded(Node $node): bool
    {
        $parent = $node->getAttribute('parent');

        return $parent instanceof Expr\Ternary && str_contains((string) json_encode($parent->cond), 'PHP_VERSION_ID');
    }
}
