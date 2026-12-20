<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Laravel 11 made AuthenticationException::redirectTo() take the request. Exception handlers that copied Laravel 10's
 * unauthenticated() call it without one ("Too few arguments to function …::redirectTo(), 0 passed"): every page behind
 * a login fails for guests. The request the handler already has is passed.
 */
final class AuthenticationRedirectRule implements CodeRule
{
    public function id(): string
    {
        return 'laravel11-authentication-redirect';
    }

    public function title(): string
    {
        return 'Laravel 11: AuthenticationException::redirectTo() gets the request it now takes';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->reachesLaravel(11);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = [];
        foreach (PhpFiles::in($projectPath, ['app', 'src', 'bootstrap']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (!str_contains($code, 'AuthenticationException') || !str_contains($code, 'redirectTo()') || ($stmts = SourceEdits::parse($code)) === null) {
                continue;
            }
            $edits = new SourceEdits();
            foreach (SourceEdits::walk($stmts) as $node) {
                if (!$node instanceof Expr\MethodCall || !$node->name instanceof Node\Identifier || $node->name->toString() !== 'redirectTo' || $node->args !== []
                    || !$node->var instanceof Expr\Variable || !is_string($node->var->name)) {
                    continue;
                }
                $function = $node->getAttribute('parent');
                while ($function instanceof Node && !$function instanceof Node\FunctionLike) {
                    $function = $function->getAttribute('parent');
                }
                if (!$function instanceof Node\FunctionLike) {
                    continue;
                }
                $exception = null;
                $request = null;
                foreach ($function->getParams() as $param) {
                    $type = $param->type instanceof Node\Name ? strtolower(ClassIndex::resolved($param->type)) : '';
                    if ($param->var instanceof Expr\Variable && $param->var->name === $node->var->name && str_ends_with($type, 'authenticationexception')) {
                        $exception = $param;
                    }
                    if ($param->var instanceof Expr\Variable && $param->var->name === 'request') {
                        $request = $param;
                    }
                }
                if ($exception !== null && $request !== null) {
                    $edits->insert((int) strpos($code, '(', $node->name->getEndFilePos()) + 1, '$request');
                }
            }
            if (!$edits->isEmpty()) {
                file_put_contents($absolute, $edits->applyTo($code));
                $changed[] = $relative;
            }
        }

        return new RuleOutcome($changed);
    }
}
