<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * PHP 8.6 deprecates the old aliases of is_int(), is_float() and floatval(): they are renamed, in PHP files (parsed) and
 * in the PHP of Blade templates, also where their name is passed as a callback (array_map('doubleval', …)). An alias
 * and its function are the same function, on every PHP.
 *
 * What needs a person is listed, one note per kind: the names PHP now takes for itself (clamp()), session handlers PHP
 * warns about (Laravel turns a warning into an exception), and the other deprecations found in the app's code.
 */
final class PhpEightSixRule implements CodeRule
{
    private const ALIASES = ['is_integer' => 'is_int', 'is_long' => 'is_int', 'is_double' => 'is_float', 'doubleval' => 'floatval'];
    /** Functions and collection methods that call the function a string names (every(), contains() and others read it as a key). */
    private const CALLERS = ['array_map', 'array_filter', 'array_walk', 'call_user_func', 'call_user_func_array', 'array_any', 'array_all', 'array_find', 'map', 'filter', 'transform', 'each', 'pipe'];
    private const NATIVE = ['clamp', 'grapheme_strrev'];
    private const DEPRECATED = [
        'spl_object_hash' => 'spl_object_id(), which returns an int',
        'spl_classes' => 'ReflectionExtension::getClassNames()',
        'metaphone' => 'a library',
        'strcoll' => 'Collator::compare()',
    ];

    public function id(): string
    {
        return 'php86-deprecations';
    }

    public function title(): string
    {
        return 'PHP 8.6: is_integer(), is_long(), is_double() and doubleval() → is_int(), is_float() and floatval() (the same functions)';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->reachesPhp('8.6');
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $files = $declared = [];
        foreach (PhpFiles::in($projectPath, ['app', 'bootstrap', 'config', 'database', 'routes', 'src', 'tests']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (($stmts = SourceEdits::parse($code)) === null) {
                continue;
            }
            $files[$relative] = [$absolute, $code, $stmts];
            foreach (SourceEdits::walk($stmts) as $node) {
                if ($node instanceof Stmt\Function_ && isset($node->namespacedName)) {
                    $declared[strtolower($node->namespacedName->toString())] = true;
                }
            }
        }

        $changed = $found = [];
        foreach ($files as $relative => [$absolute, $code, $stmts]) {
            $edits = new SourceEdits();
            foreach (SourceEdits::walk($stmts) as $node) {
                self::rename($node, $code, $declared, $edits);
                foreach (self::review($node, $code, $declared) as $kind) {
                    $found[$kind][] = "{$relative}:{$node->getStartLine()}";
                }
            }
            if (!$edits->isEmpty()) {
                file_put_contents($absolute, $edits->applyTo($code));
                $changed[] = $relative;
            }
        }
        $names = implode('|', array_keys(self::ALIASES));
        foreach (BladeFiles::in($projectPath) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (!preg_match("/\\b(?:{$names})\\s*\\(/i", $code)) {
                continue;
            }
            $edits = new SourceEdits();
            foreach (BladeSegments::of($code) as [$offset, $php, $prefix]) {
                preg_match_all("/(?<![\\w\\\\>:\$'\"])({$names})(?=\\s*\\()/i", substr($php, $prefix), $m, PREG_OFFSET_CAPTURE);
                foreach ($m[1] as [$name, $at]) {
                    $edits->replace($offset + $at, $offset + $at + strlen($name), self::ALIASES[strtolower($name)]);
                }
            }
            if (!$edits->isEmpty()) {
                file_put_contents($absolute, $edits->applyTo($code));
                $changed[] = $relative;
            }
        }

        $notes = [];
        foreach ($found as $kind => $places) {
            $places = array_values(array_unique($places));
            $notes[] = implode(', ', array_slice($places, 0, 5)) . (count($places) > 5 ? ' and ' . (count($places) - 5) . ' more' : '') . ": {$kind}";
        }

        return new RuleOutcome($changed, $notes);
    }

    /** @param array<string, true> $declared functions the app declares, with their namespace */
    private static function rename(Node $node, string $code, array $declared, SourceEdits $edits): void
    {
        if (($name = self::nativeCall($node, $declared)) !== null && isset(self::ALIASES[$name])) {
            $written = SourceEdits::text($code, $node->name);
            $edits->replace($node->name->getStartFilePos(), $node->name->getEndFilePos() + 1, (str_starts_with($written, '\\') ? '\\' : '') . self::ALIASES[$name]);
        }
        $caller = match (true) {
            $node instanceof Expr\FuncCall && $node->name instanceof Node\Name => $node->name->getLast(),
            ($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall) && $node->name instanceof Node\Identifier => $node->name->toString(),
            default => null,
        };
        if ($caller === null || !in_array(strtolower($caller), self::CALLERS, true)) {
            return;
        }
        // The callback comes first or, in PHP's own array functions but array_map(), second.
        $position = $node instanceof Expr\FuncCall && !in_array(strtolower($caller), ['array_map', 'call_user_func', 'call_user_func_array'], true) ? 1 : 0;
        $callback = ($node->args[$position] ?? null) instanceof Node\Arg ? $node->args[$position]->value : null;
        if ($callback instanceof Node\Scalar\String_ && isset(self::ALIASES[$alias = strtolower(ltrim($callback->value, '\\'))])) {
            $edits->replace($callback->getStartFilePos(), $callback->getEndFilePos() + 1, "'" . self::ALIASES[$alias] . "'");
        }
    }

    /**
     * @param array<string, true> $declared
     * @return iterable<string> what to say about the node
     */
    private static function review(Node $node, string $code, array $declared): iterable
    {
        if ($node instanceof Stmt\Function_ && isset($node->namespacedName) && in_array($name = strtolower($node->namespacedName->toString()), self::NATIVE, true)) {
            yield self::guarded($node)
                ? "{$name}() is PHP's own function from 8.6, so this one is no longer declared: check that PHP's gives the same result (clamp(\$value, \$min, \$max)), or rename it."
                : "{$name}() is PHP's own function from 8.6, and declaring it again stops the app: rename it, or use PHP's (clamp(\$value, \$min, \$max)).";
        }
        if (($node instanceof Stmt\Function_ || $node instanceof Stmt\ClassLike) && in_array($name = strtolower((string) $node->name), ['let', 'is'], true)) {
            yield "'{$name}' as the name of a function or a class is deprecated in PHP 8.6: rename it.";
        }
        if ($node instanceof Stmt\ClassMethod && in_array($name = strtolower($node->name->toString()), ['__construct', '__destruct'], true)) {
            foreach (self::ownStatements($node->stmts ?? []) as $inner) {
                if ($inner instanceof Stmt\Return_ && $inner->expr !== null) {
                    yield "{$name}() returns a value, deprecated in PHP 8.6: nothing receives it, so leave out the return and keep what it calls.";
                    break;
                }
            }
        }
        if ($node instanceof Stmt\Finally_) {
            foreach (self::ownStatements($node->stmts) as $inner) {
                if ($inner instanceof Stmt\Return_) {
                    yield 'a return inside finally is deprecated in PHP 8.6: it hides the exception. Return after the try block.';
                    break;
                }
            }
        }
        if ($node instanceof Stmt\Class_ && $node->extends === null && self::isSessionHandler($node) && ($node->getMethod('create_sid') === null || $node->getMethod('validateId') === null) && $node->getTraitUses() === []) {
            yield 'a session handler without create_sid() and validateId(): PHP 8.6 warns when it loads the class, and Laravel makes an exception of a warning. Add both methods.';
        }
        if (($name = self::nativeCall($node, $declared)) !== null) {
            if (isset(self::DEPRECATED[$name])) {
                yield "{$name}() is deprecated in PHP 8.6 (it still works): use " . self::DEPRECATED[$name] . '.';
            } elseif (str_starts_with($name, 'mb_ereg') || $name === 'mb_split') {
                yield 'the mb_ereg functions are deprecated in PHP 8.6 (they still work): use preg_* with the u modifier.';
            } elseif ($name === 'define' && count($node->args) > 2) {
                yield 'the third argument of define() is deprecated in PHP 8.6, and ignored since 8.0: leave it out.';
            } elseif ($name === 'session_start') {
                yield "PHP's own sessions (not Laravel's) get safer defaults in PHP 8.6: their cookie is SameSite=Lax and hidden from JavaScript. Check a form or a payment page of another site that posts back here.";
            }
        }
        if ($node instanceof Expr\ConstFetch && strtoupper($node->name->getLast()) === 'SORT_LOCALE_STRING') {
            yield 'SORT_LOCALE_STRING is deprecated in PHP 8.6 (it still works): sort with Collator.';
        }
        if ($node instanceof Expr\MethodCall && $node->name instanceof Node\Identifier && in_array(strtolower($node->name->toString()), ['fgetcsv', 'fputcsv', 'setcsvcontrol', 'getcsvcontrol'], true) && preg_match('/\bSpl(?:Temp)?FileObject\b/', $code)) {
            yield 'the CSV methods of SplFileObject are deprecated in PHP 8.6 (they still work): use fgetcsv() and fputcsv(), or a library.';
        }
    }

    /**
     * The name of PHP's own function a call reaches, in lower case; null for a method, an imported function or one the
     * app declares in the same namespace.
     *
     * @param array<string, true> $declared
     */
    private static function nativeCall(Node $node, array $declared): ?string
    {
        if (!$node instanceof Expr\FuncCall || !$node->name instanceof Node\Name) {
            return null;
        }
        $resolved = $node->name->getAttribute('resolvedName');
        $name = strtolower(ltrim(($resolved ?? $node->name)->toString(), '\\'));
        $local = $node->name->getAttribute('namespacedName');
        if (str_contains($name, '\\') || ($local !== null && isset($declared[strtolower($local->toString())]) && str_contains($local->toString(), '\\'))) {
            return null;
        }

        return $name;
    }

    /** True inside if (! function_exists('…')). */
    private static function guarded(Node $node): bool
    {
        for ($parent = $node->getAttribute('parent'); $parent instanceof Node; $parent = $parent->getAttribute('parent')) {
            if ($parent instanceof Stmt\If_) {
                foreach (SourceEdits::walk([$parent->cond]) as $inner) {
                    if ($inner instanceof Expr\FuncCall && $inner->name instanceof Node\Name && strtolower($inner->name->getLast()) === 'function_exists') {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private static function isSessionHandler(Stmt\Class_ $class): bool
    {
        foreach ($class->implements as $interface) {
            if (strtolower(ltrim(($interface->getAttribute('resolvedName') ?? $interface)->toString(), '\\')) === 'sessionhandlerinterface') {
                return true;
            }
        }

        return false;
    }

    /**
     * The nodes of a body, without those of the functions and classes written inside it.
     *
     * @param array<mixed> $nodes
     * @return iterable<Node>
     */
    private static function ownStatements(array $nodes): iterable
    {
        foreach ($nodes as $node) {
            if (!$node instanceof Node || $node instanceof Node\FunctionLike || $node instanceof Stmt\ClassLike) {
                continue;
            }
            yield $node;
            foreach ($node->getSubNodeNames() as $name) {
                yield from self::ownStatements(is_array($node->{$name}) ? $node->{$name} : [$node->{$name}]);
            }
        }
    }
}
