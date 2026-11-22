<?php

declare(strict_types=1);

namespace LaravelUpgrader\Upgrade\Rule;

use LaravelUpgrader\Upgrade\StepContext;
use PhpParser\Node;
use PhpParser\Node\Expr;

/**
 * Laravel 10: database expressions can no longer be cast to strings, so a connection's statement(), select() & co.
 * no longer take DB::raw(): "PDO::prepare(): Argument #1 ($query) must be of type string, Expression given".
 * The raw SQL goes in as the string it always was:
 *
 *     DB::statement(DB::raw('PRAGMA foreign_keys = ON'))   →   DB::statement('PRAGMA foreign_keys = ON')
 *     $db->select($db->raw($sql))                          →   $db->select($sql)
 *
 * Only calls on the connection (the DB facade, DB::connection(…), or the object raw() is called on). The query
 * builder's ->select(DB::raw('count(*)')) still takes expressions and is left alone.
 */
final class RawExpressionQueriesRule implements CodeRule
{
    private const CONNECTION_METHODS = ['statement', 'select', 'selectone', 'selectfromwriteconnection', 'selectresultsets', 'scalar', 'cursor',
        'unprepared', 'insert', 'update', 'delete', 'affectingstatement'];

    public function id(): string
    {
        return 'raw-expression-queries';
    }

    public function title(): string
    {
        return 'Laravel 10: raw SQL passed to DB::statement()/select() as a string instead of DB::raw()';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->reachesLaravel(10);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = [];
        foreach (PhpFiles::in($projectPath, ['app', 'src', 'database', 'routes', 'tests', 'config']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (!str_contains($code, 'raw(') || ($stmts = SourceEdits::parse($code)) === null) {
                continue;
            }
            $edits = new SourceEdits();
            foreach (SourceEdits::walk($stmts) as $node) {
                if (!($node instanceof Expr\StaticCall || $node instanceof Expr\MethodCall) || !$node->name instanceof Node\Identifier
                    || !in_array(strtolower($node->name->toString()), self::CONNECTION_METHODS, true)) {
                    continue;
                }
                $raw = $node->args[0]->value ?? null;
                if (!($raw instanceof Expr\StaticCall || $raw instanceof Expr\MethodCall) || !$raw->name instanceof Node\Identifier
                    || strtolower($raw->name->toString()) !== 'raw' || count($raw->args) !== 1 || !$raw->args[0] instanceof Node\Arg) {
                    continue;
                }
                if (!self::sameConnection($code, $node, $raw)) {
                    continue;
                }
                $edits->replace($raw->getStartFilePos(), $raw->getEndFilePos() + 1, SourceEdits::text($code, $raw->args[0]->value));
            }
            if (!$edits->isEmpty()) {
                $new = $edits->applyTo($code);
                if (SourceEdits::parse($new) !== null) {
                    file_put_contents($absolute, $new);
                    $changed[] = $relative;
                }
            }
        }

        return new RuleOutcome($changed, []);
    }

    /** The outer call runs on the connection raw() comes from: both on the DB facade, or on the same object. */
    private static function sameConnection(string $code, Expr\StaticCall|Expr\MethodCall $call, Expr\StaticCall|Expr\MethodCall $raw): bool
    {
        $rawIsFacade = $raw instanceof Expr\StaticCall && self::isDbFacade($raw->class);
        if ($call instanceof Expr\StaticCall) {
            return self::isDbFacade($call->class) && ($rawIsFacade || self::onFacadeConnection($raw));
        }
        // DB::connection('x')->select(DB::raw(…))
        if (self::onFacadeConnection($call) && $rawIsFacade) {
            return true;
        }

        return $raw instanceof Expr\MethodCall && SourceEdits::text($code, $raw->var) === SourceEdits::text($code, $call->var);
    }

    private static function onFacadeConnection(Expr $call): bool
    {
        return $call instanceof Expr\MethodCall && $call->var instanceof Expr\StaticCall && self::isDbFacade($call->var->class)
            && $call->var->name instanceof Node\Identifier && strtolower($call->var->name->toString()) === 'connection';
    }

    private static function isDbFacade(Node $class): bool
    {
        if (!$class instanceof Node\Name) {
            return false;
        }
        $name = ltrim(strtolower(($class->getAttribute('resolvedName') ?? $class)->toString()), '\\');

        return in_array($name, ['db', 'illuminate\support\facades\db'], true);
    }
}
