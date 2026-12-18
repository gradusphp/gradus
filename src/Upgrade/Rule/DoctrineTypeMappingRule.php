<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt;

/**
 * Migrations that changed a column of a table with an enum first told Doctrine DBAL to read enum as string:
 * DB::getDoctrineSchemaManager()->getDatabasePlatform()->registerDoctrineTypeMapping('enum', 'string'). Laravel 11
 * changes columns itself, without Doctrine, and knows enum: the line is gone with what it was for.
 */
final class DoctrineTypeMappingRule implements CodeRule
{
    public function id(): string
    {
        return 'laravel11-doctrine-type-mapping';
    }

    public function title(): string
    {
        return 'Laravel 11: registerDoctrineTypeMapping() removed (columns are changed without Doctrine DBAL)';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->reachesLaravel(11);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = [];
        foreach (PhpFiles::in($projectPath, ['app', 'database', 'src']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (!str_contains($code, 'registerDoctrineTypeMapping') || ($stmts = SourceEdits::parse($code)) === null) {
                continue;
            }
            $edits = new SourceEdits();
            foreach (SourceEdits::walk($stmts) as $node) {
                if (!$node instanceof Stmt\Expression || !self::isMapping($node->expr)) {
                    continue;
                }
                $start = $node->getStartFilePos();
                $end = $node->getEndFilePos() + 1;
                // The whole line, when the statement is alone on it.
                $before = strrpos(substr($code, 0, $start), "\n");
                $lineStart = $before === false ? 0 : $before + 1;
                if (trim(substr($code, $lineStart, $start - $lineStart)) === '' && preg_match('/\G[ \t]*\R/', $code, $m, 0, $end)) {
                    [$start, $end] = [$lineStart, $end + strlen($m[0])];
                }
                $edits->replace($start, $end, '');
            }
            if (!$edits->isEmpty()) {
                file_put_contents($absolute, $edits->applyTo($code));
                $changed[] = $relative;
            }
        }

        return new RuleOutcome($changed);
    }

    /** ….getDoctrineSchemaManager()->getDatabasePlatform()->registerDoctrineTypeMapping(…), in one chain: nothing else uses its parts. */
    private static function isMapping(Expr $expr): bool
    {
        if (!$expr instanceof Expr\MethodCall || !$expr->name instanceof Identifier || $expr->name->toString() !== 'registerDoctrineTypeMapping') {
            return false;
        }
        for ($node = $expr->var; $node instanceof Expr\MethodCall; $node = $node->var) {
            if ($node->name instanceof Identifier && str_starts_with($node->name->toString(), 'getDoctrine')) {
                return true;
            }
        }

        return $node instanceof Expr\StaticCall && $node->name instanceof Identifier && str_starts_with($node->name->toString(), 'getDoctrine');
    }
}
