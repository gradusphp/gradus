<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;

/**
 * Laravel 10 no longer reads the public path from a 'path.public' container binding: an app that moved its public
 * folder (public_html on shared hosting) that way gets public_path() pointing to public/ again, and its assets and
 * uploads break. The upgrade guide's replacement keeps the same folder:
 *
 *     $this->app->bind('path.public', fn () => base_path('public_html'));   →   $this->app->usePublicPath(base_path('public_html'));
 *
 * bind(), singleton() and instance() are handled when the folder is an expression without variables (a closure that
 * only returns it, or the value itself). Other shapes are listed.
 */
final class PublicPathBindingRule implements CodeRule
{
    public function id(): string
    {
        return 'laravel10-use-public-path';
    }

    public function title(): string
    {
        return 'Laravel 10: a \'path.public\' binding becomes usePublicPath() (same public folder)';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->reachesLaravel(10);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = [];
        $notes = [];
        foreach (PhpFiles::in($projectPath, ['app', 'bootstrap', 'src']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (!str_contains($code, 'path.public') || ($stmts = SourceEdits::parse($code)) === null) {
                continue;
            }
            $edits = new SourceEdits();
            foreach (SourceEdits::walk($stmts) as $call) {
                if (!$call instanceof Expr\MethodCall || !$call->name instanceof Node\Identifier || !in_array(strtolower($call->name->toString()), ['bind', 'singleton', 'instance'], true)) {
                    continue;
                }
                $args = $call->getArgs();
                if (count($args) < 2 || !$args[0]->value instanceof String_ || $args[0]->value->value !== 'path.public') {
                    continue;
                }
                $folder = self::folder($args[1]->value);
                if ($folder === null) {
                    $notes[] = "{$relative}:{$call->getStartLine()}: binds 'path.public' in a way this rule does not rewrite; Laravel 10 ignores it: call \$app->usePublicPath(…) with the same folder.";
                    continue;
                }
                $edits->replace($call->getStartFilePos(), $call->getEndFilePos() + 1, SourceEdits::text($code, $call->var) . '->usePublicPath(' . SourceEdits::text($code, $folder) . ')');
            }
            if (!$edits->isEmpty()) {
                file_put_contents($absolute, $edits->applyTo($code));
                $changed[] = $relative;
            }
        }

        return new RuleOutcome($changed, $notes);
    }

    /** The folder expression: the value itself, or what a closure only returns; null when it uses variables. */
    private static function folder(Expr $value): ?Expr
    {
        if ($value instanceof Expr\ArrowFunction) {
            $value = $value->expr;
        } elseif ($value instanceof Expr\Closure) {
            if (count($value->stmts) !== 1 || !$value->stmts[0] instanceof Stmt\Return_ || $value->stmts[0]->expr === null) {
                return null;
            }
            $value = $value->stmts[0]->expr;
        }
        foreach (SourceEdits::walk([$value]) as $node) {
            if ($node instanceof Expr\Variable || $node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction) {
                return null;
            }
        }

        return $value;
    }
}
