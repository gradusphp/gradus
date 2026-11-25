<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node;
use PhpParser\Node\Expr;

/**
 * Two Laravel 10 changes with a one-to-one replacement (upgrade guide):
 * - `$table->ulid()` without a name now makes a column named `ulid`; it used to be named `uuid`. The migration gets
 *   the name it always had, `ulid('uuid')`, so a database built from the migrations (the tests') is the same.
 * - `Redirect::home()` and `redirect()->home()` were removed: they redirected to the route named `home`, which is
 *   what `route('home')` does.
 */
final class UlidAndRedirectHomeRule implements CodeRule
{
    public function id(): string
    {
        return 'laravel10-ulid-redirect-home';
    }

    public function title(): string
    {
        return 'Laravel 10: ulid() keeps its column name (uuid); Redirect::home() → route(\'home\')';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->reachesLaravel(10);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = [];
        foreach (PhpFiles::in($projectPath, ['app', 'routes', 'database', 'src']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            $migration = str_starts_with($relative, 'database/migrations/');
            if ((!$migration || !str_contains($code, 'ulid')) && !str_contains($code, 'home(') || ($stmts = SourceEdits::parse($code)) === null) {
                continue;
            }
            $edits = new SourceEdits();
            foreach (SourceEdits::walk($stmts) as $node) {
                $name = ($node instanceof Expr\MethodCall || $node instanceof Expr\StaticCall) && $node->name instanceof Node\Identifier ? strtolower($node->name->toString()) : null;
                if ($name === 'ulid' && $migration && $node instanceof Expr\MethodCall && $node->var instanceof Expr\Variable && $node->getArgs() === []) {
                    $edits->insert(self::openParen($code, $node) + 1, "'uuid'");
                } elseif ($name === 'home' && self::isRedirect($node)) {
                    $open = self::openParen($code, $node);
                    $edits->replace($node->name->getStartFilePos(), $open + 1, "route('home'" . ($node->getArgs() !== [] ? ', [], ' : ''));
                }
            }
            if (!$edits->isEmpty()) {
                file_put_contents($absolute, $edits->applyTo($code));
                $changed[] = $relative;
            }
        }

        return new RuleOutcome($changed);
    }

    /** Redirect::home() (the facade, or its global alias) or redirect()->home(). */
    private static function isRedirect(Node $node): bool
    {
        if ($node instanceof Expr\StaticCall && $node->class instanceof Node\Name) {
            return in_array(strtolower(ClassIndex::resolved($node->class)), ['redirect', 'illuminate\support\facades\redirect'], true);
        }

        return $node instanceof Expr\MethodCall && $node->var instanceof Expr\FuncCall && $node->var->name instanceof Node\Name
            && strtolower($node->var->name->toString()) === 'redirect' && $node->var->getArgs() === [];
    }

    private static function openParen(string $code, Expr\MethodCall|Expr\StaticCall $call): int
    {
        return (int) strpos($code, '(', $call->name->getEndFilePos() + 1);
    }
}
