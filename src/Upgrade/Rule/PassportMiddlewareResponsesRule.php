<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;

/**
 * Passport 13 answers its routes (tokens included) with Symfony's Response, not Laravel's: it has no header() and no
 * cookie(). A middleware of the app that calls them on what $next() gives back, as most hand-written CORS ones do, fails
 * on them. tap($next($request), fn ($answer) => $answer->headers->add([…])) does the same on any response. Nor has it the
 * property exception, which Laravel's responses carry: read with ?? null, it is simply not there.
 */
final class PassportMiddlewareResponsesRule implements CodeRule
{
    private string $code = '';

    public function id(): string
    {
        return 'passport13-middleware-responses';
    }

    public function title(): string
    {
        return 'Passport 13: middleware sets headers and cookies on any response (header() and cookie() are only Laravel\'s)';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->packageReachesMajor('laravel/passport', 13);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = [];
        $notes = [];
        foreach (PhpFiles::in($projectPath, ['app', 'src']) as $relative => $absolute) {
            $this->code = (string) file_get_contents($absolute);
            if (!str_contains($relative, 'Middleware') || !preg_match('/->(?:(?:header|cookie|withCookie|withHeaders|content)\(|exception\b)/', $this->code) || ($stmts = SourceEdits::parse($this->code)) === null) {
                continue;
            }
            $edits = new SourceEdits();
            foreach (SourceEdits::walk($stmts) as $node) {
                // A method the middleware hands the response to.
                if ($node instanceof Node\Stmt\ClassMethod && $node->name->toLowerString() !== 'handle' && array_filter($node->params, static fn (Node\Param $p) => $p->var instanceof Expr\Variable && $p->var->name === 'response') !== []) {
                    $this->reads($node->stmts ?? [], ['response' => true], $edits);
                    continue;
                }
                if (!$node instanceof Node\FunctionLike || $node instanceof Expr\ArrowFunction || ($next = self::next($node)) === null) {
                    continue;
                }
                $answers = self::answers($node->getStmts() ?? [], $next);
                $this->reads($node->getStmts() ?? [], $answers, $edits);
                foreach (SourceEdits::walk($node->getStmts() ?? []) as $call) {
                    // The outermost call of a chain: …->header(a, b)->header(c, d)
                    if (!self::isSetter($call) || ($call->getAttribute('parent') instanceof Expr\MethodCall && self::isSetter($call->getAttribute('parent')))) {
                        continue;
                    }
                    $chain = [];
                    for ($base = $call; self::isSetter($base); $base = $base->var) {
                        array_unshift($chain, $base);
                    }
                    if (!self::isNextCall($base, $next) && !($base instanceof Expr\Variable && is_string($base->name) && isset($answers[$base->name]))) {
                        continue;
                    }
                    $setters = array_map($this->setter(...), $chain);
                    if (in_array(null, $setters, true)) {
                        $notes[] = "{$relative}:{$call->getStartLine()} sets a header or cookie on the response in a way only Laravel's responses know, and Passport 13 answers with Symfony's: use \$response->headers->set() there.";
                        continue;
                    }
                    $body = count($setters) === 1 ? $setters[0] : '[' . implode(', ', $setters) . ']';
                    $edits->replace($call->getStartFilePos(), $call->getEndFilePos() + 1, 'tap(' . SourceEdits::text($this->code, $base) . ", fn (\$answer) => {$body})");
                }
            }
            if (!$edits->isEmpty()) {
                file_put_contents($absolute, $edits->applyTo($this->code));
                $changed[] = $relative;
            }
        }

        return new RuleOutcome($changed, $notes);
    }

    /** The name of handle()'s second parameter, the closure that gives the response. */
    private static function next(Node\FunctionLike $function): ?string
    {
        $parameter = $function->getParams()[1]->var ?? null;

        return $function instanceof Node\Stmt\ClassMethod && $function->name->toLowerString() === 'handle' && $parameter instanceof Expr\Variable && is_string($parameter->name) ? $parameter->name : null;
    }

    private static function isNextCall(?Node $node, string $next): bool
    {
        return $node instanceof Expr\FuncCall && $node->name instanceof Expr\Variable && $node->name->name === $next;
    }

    /** @return array<string, true> variables that only ever hold the response of $next() */
    private static function answers(array $stmts, string $next): array
    {
        $answers = $others = [];
        foreach (SourceEdits::walk($stmts) as $node) {
            if ($node instanceof Expr\Assign && $node->var instanceof Expr\Variable && is_string($node->var->name)) {
                self::isNextCall($node->expr, $next) ? $answers[$node->var->name] = true : $others[$node->var->name] = true;
            }
        }

        return array_diff_key($answers, $others);
    }

    /** What only Laravel's responses have, read from one of these variables. @param array<string, true> $answers */
    private function reads(array $stmts, array $answers, SourceEdits $edits): void
    {
        foreach (SourceEdits::walk($stmts) as $read) {
            if (!($read instanceof Expr\PropertyFetch || $read instanceof Expr\MethodCall) || !$read->name instanceof Identifier || !$read->var instanceof Expr\Variable || !is_string($read->var->name) || !isset($answers[$read->var->name])) {
                continue;
            }
            if ($read instanceof Expr\MethodCall && $read->name->toLowerString() === 'content' && $read->args === []) {
                $edits->replace($read->name->getStartFilePos(), $read->name->getEndFilePos() + 1, 'getContent'); // what content() calls
            } elseif ($read instanceof Expr\PropertyFetch && $read->name->toString() === 'exception' && !self::isGuarded($read)) {
                $edits->replace($read->getStartFilePos(), $read->getEndFilePos() + 1, '(' . SourceEdits::text($this->code, $read) . ' ?? null)');
            }
        }
    }

    /** Already inside isset(), empty() or on the left of ??, or written to. */
    private static function isGuarded(Expr $read): bool
    {
        $parent = $read->getAttribute('parent');

        return $parent instanceof Expr\Isset_ || $parent instanceof Expr\Empty_ || ($parent instanceof Expr\BinaryOp\Coalesce && $parent->left === $read) || ($parent instanceof Expr\Assign && $parent->var === $read);
    }

    private static function isSetter(?Node $node): bool
    {
        return $node instanceof Expr\MethodCall && $node->name instanceof Identifier && in_array($node->name->toLowerString(), ['header', 'cookie', 'withcookie', 'withheaders'], true);
    }

    /** The same on Symfony's header bag, or null when the call is written in a way this rule does not know. */
    private function setter(Expr\MethodCall $call): ?string
    {
        foreach ($call->args as $arg) {
            if (!$arg instanceof Node\Arg || $arg->unpack || $arg->name !== null) {
                return null;
            }
        }
        $args = array_map(fn (Node\Arg $a) => SourceEdits::text($this->code, $a->value), $call->args);
        $method = $call->name instanceof Identifier ? $call->name->toLowerString() : '';

        return match (true) {
            $method === 'header' && in_array(count($args), [2, 3], true) => '$answer->headers->set(' . implode(', ', $args) . ')',
            $method === 'withheaders' && count($args) === 1 && $call->args[0]->value instanceof Expr\Array_ => "\$answer->headers->add({$args[0]})",
            $method !== 'header' && $method !== 'withheaders' && count($args) > 1 => '$answer->headers->setCookie(cookie(' . implode(', ', $args) . '))',
            $method !== 'header' && $method !== 'withheaders' && count($args) === 1 => "\$answer->headers->setCookie({$args[0]})",
            default => null,
        };
    }
}
