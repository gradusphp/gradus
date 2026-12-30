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
        'mysqli_stmt_init' => 'mysqli_prepare()',
        'mysqli_get_charset' => 'mysqli_character_set_name()',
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
        $files = $declared = $types = [];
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
                if (($node instanceof Stmt\Interface_ || $node instanceof Stmt\Trait_) && isset($node->namespacedName)) {
                    $types[strtolower($node->namespacedName->toString())] = $node;
                }
            }
        }

        $changed = $found = [];
        foreach ($files as $relative => [$absolute, $code, $stmts]) {
            $edits = new SourceEdits();
            foreach (SourceEdits::walk($stmts) as $node) {
                self::rename($node, $code, $declared, $edits, 0);
                foreach (self::review($node, $code, $declared, $types) as $kind) {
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
            if (!preg_match("/\\b(?:{$names})\\b/i", $code)) {
                continue;
            }
            $edits = new SourceEdits();
            foreach (self::bladePhp($code) as [$offset, $inside]) {
                // What stands in a directive or an echo may be an expression, a loop's head, a list or statements.
                foreach (['<?php return ' => ';', '<?php foreach (' => ') {}', '<?php f(' => ');', "<?php\n" => ''] as $before => $after) {
                    $php = $before . $inside . $after;
                    if (preg_match("/\\b(?:{$names})\\b/i", $inside) && ($stmts = SourceEdits::parse($php)) !== null) {
                        foreach (SourceEdits::walk($stmts) as $node) {
                            self::rename($node, $php, $declared, $edits, $offset - strlen($before));
                        }
                        break;
                    }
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

    /** @return iterable<array{int, string}> offset and text of the PHP in a Blade template */
    private static function bladePhp(string $template): iterable
    {
        foreach (BladeSegments::of($template) as [$offset, $php, $prefix]) {
            $inside = substr($php, $prefix);
            $inside = str_starts_with($php, '<?php return ') ? substr($inside, 0, -1) : $inside;
            // An escaped echo, @{{ … }}, is for JavaScript.
            if (!preg_match('/@\{(?:\{|!!)$/', substr($template, max(0, $offset - 4), min(4, $offset)))) {
                yield [$offset, $inside];
            }
        }
        preg_match_all('/@php\s*\(((?:[^()\'"]++|\'(?:[^\'\\\\]|\\\\.)*+\'|"(?:[^"\\\\]|\\\\.)*+"|\((?1)\))*+)\)/s', $template, $short, PREG_OFFSET_CAPTURE);
        preg_match_all('/<\?(?:php\b|=)(.*?)(?:\?>|\z)/s', $template, $tags, PREG_OFFSET_CAPTURE);
        foreach ([...$short[1], ...$tags[1]] as [$inside, $offset]) {
            yield [$offset, $inside];
        }
        preg_match_all('/<x-[\w.:-]+(?:"[^"]*"|\'[^\']*\'|[^>"\'])*+>/', $template, $components, PREG_OFFSET_CAPTURE);
        foreach ($components[0] as [$tag, $at]) {
            preg_match_all('/\s:[\w.-]+="([^"]*)"/', $tag, $attributes, PREG_OFFSET_CAPTURE);
            foreach ($attributes[1] as [$inside, $offset]) {
                yield [$at + $offset, $inside];
            }
        }
    }

    /**
     * @param array<string, true> $declared functions the app declares, with their namespace
     * @param int $shift where $code starts in the file being edited
     */
    private static function rename(Node $node, string $code, array $declared, SourceEdits $edits, int $shift): void
    {
        if (($name = self::nativeCall($node, $declared)) !== null && isset(self::ALIASES[$name])) {
            $written = SourceEdits::text($code, $node->name);
            $edits->replace($shift + $node->name->getStartFilePos(), $shift + $node->name->getEndFilePos() + 1, (str_starts_with($written, '\\') ? '\\' : '') . self::ALIASES[$name]);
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
            $quote = $code[$callback->getStartFilePos()];
            $edits->replace($shift + $callback->getStartFilePos(), $shift + $callback->getEndFilePos() + 1, $quote . self::ALIASES[$alias] . $quote);
        }
    }

    /**
     * @param array<string, true> $declared
     * @param array<string, Stmt\Interface_|Stmt\Trait_> $types the app's interfaces and traits
     * @return iterable<string> what to say about the node
     */
    private static function review(Node $node, string $code, array $declared, array $types): iterable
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
                if ($inner instanceof Expr\Yield_ || $inner instanceof Expr\YieldFrom) {
                    yield "{$name}() is a generator, deprecated in PHP 8.6: its code never runs. Move it to a method.";
                    break;
                }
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
        if ($node instanceof Stmt\Class_ && $node->extends === null && self::isSessionHandler($node->implements, $types) && !self::hasSessionMethods($node, $types)) {
            yield 'a session handler without create_sid() and validateId(): PHP 8.6 warns when it loads the class, and Laravel makes an exception of a warning. Add both methods.';
        }
        if (($name = self::nativeCall($node, $declared)) !== null) {
            if (isset(self::DEPRECATED[$name])) {
                yield "{$name}() is deprecated in PHP 8.6 (it still works): use " . self::DEPRECATED[$name] . '.';
            } elseif (str_starts_with($name, 'mb_ereg') || str_starts_with($name, 'mb_regex') || $name === 'mb_split') {
                yield 'the mb_ereg and mb_regex functions are deprecated in PHP 8.6 (they still work): use preg_* with the u modifier.';
            } elseif ($name === 'define' && count($node->args) > 2) {
                yield 'the third argument of define() is deprecated in PHP 8.6, and ignored since 8.0: leave it out.';
            } elseif (in_array($name, ['usort', 'uasort', 'uksort'], true) && ($node->args[1] ?? null) instanceof Node\Arg && $node->args[1]->value instanceof Node\Scalar\String_ && strtolower($node->args[1]->value->value) === 'strcoll') {
                yield 'strcoll() is deprecated in PHP 8.6 (it still works): sort with Collator.';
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

    /**
     * @param array<Node\Name> $interfaces
     * @param array<string, Stmt\Interface_|Stmt\Trait_> $types
     * @param array<string, true> $seen
     */
    private static function isSessionHandler(array $interfaces, array $types, array $seen = []): bool
    {
        foreach ($interfaces as $interface) {
            $name = self::resolved($interface);
            if ($name === 'sessionhandlerinterface') {
                return true;
            }
            if (!isset($seen[$name]) && ($types[$name] ?? null) instanceof Stmt\Interface_ && self::isSessionHandler($types[$name]->extends, $types, [...$seen, $name => true])) {
                return true;
            }
        }

        return false;
    }

    /**
     * True when the class has both methods, itself or from its traits; also when a trait is a library's, whose methods
     * are not known here.
     *
     * @param array<string, Stmt\Interface_|Stmt\Trait_> $types
     */
    private static function hasSessionMethods(Stmt\Class_ $class, array $types): bool
    {
        $from = [$class];
        $seen = [];
        for ($i = 0; $i < count($from); $i++) {
            foreach ($from[$i]->getTraitUses() as $use) {
                foreach ($use->traits as $trait) {
                    $name = self::resolved($trait);
                    if (!($types[$name] ?? null) instanceof Stmt\Trait_) {
                        return true;
                    }
                    if (!isset($seen[$name])) {
                        $seen[$name] = true;
                        $from[] = $types[$name];
                    }
                }
            }
        }
        $has = static fn (string $method): bool => array_filter($from, static fn (Stmt\ClassLike $c) => $c->getMethod($method) !== null) !== [];

        return $has('create_sid') && $has('validateId');
    }

    private static function resolved(Node\Name $name): string
    {
        return strtolower(ltrim(($name->getAttribute('resolvedName') ?? $name)->toString(), '\\'));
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
