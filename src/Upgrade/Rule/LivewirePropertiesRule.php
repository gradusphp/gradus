<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Livewire 2 kept what a component wrote to $this->total even when the class had no $total: it reached the view and the
 * next requests. Livewire 3 only knows declared properties, so the view fails with "Undefined variable $total" as soon
 * as the action runs — which no page opened by address shows. The property is declared, empty as it was before.
 *
 * Left as they are, where declaring would change more than it keeps: a name render() also gives to the view (an empty
 * property would hide that value), and arrays holding pages of results or other objects, which Livewire 3 refuses to keep.
 * A declared one that collects such objects ($this->items[] = $item) is reported: Livewire 2 kept them as JSON.
 */
final class LivewirePropertiesRule implements CodeRule
{
    /** Livewire 2's own, public or protected: written by an app they never were properties of the component. */
    private const LIVEWIRES_OWN = ['id', 'page', 'paginators', 'listeners', 'queryString', 'effects', 'redirectTo', 'shouldSkipRender', 'preRenderedView',
        'errorBag', 'eventQueue', 'dispatchQueue', 'forStack', 'computedPropertyCache', 'rules', 'messages', 'validationAttributes', 'validationCustomValues', 'paginationTheme'];

    public function id(): string
    {
        return 'livewire3-undeclared-properties';
    }

    public function title(): string
    {
        return 'Livewire 3: the properties components write without declaring them, declared';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->packageReachesMajor('livewire/livewire', 3);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $index = new ClassIndex($projectPath);
        $components = [];
        foreach (PhpFiles::in($projectPath, ['app']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (str_ends_with($relative, '.blade.php') || !preg_match('/\bextends\b/', $code)) {
                continue;
            }
            foreach (SourceEdits::walk(SourceEdits::parse($code) ?? []) as $class) {
                if ($class instanceof Stmt\Class_ && $class->name !== null && LivewireEventsRule::isComponent($class, $index)) {
                    $components[] = ['file' => $relative, 'code' => $code, 'class' => $class];
                }
            }
        }
        // What the classes below declare: the same property above them, public and untyped, may not fit theirs.
        $below = [];
        foreach ($components as ['class' => $class]) {
            $names = self::declared($class, $index);
            for ($parent = $class, $depth = 0; $parent->extends !== null && $depth < 15; $depth++) {
                $name = ClassIndex::resolved($parent->extends);
                $below[strtolower($name)] = ($below[strtolower($name)] ?? []) + $names;
                $node = $index->declaration($name)['node'] ?? null;
                if (!$node instanceof Stmt\Class_) {
                    break;
                }
                $parent = $node;
            }
        }

        $edits = $codes = $notes = [];
        foreach ($components as ['file' => $file, 'code' => $code, 'class' => $class]) {
            $given = self::givenToTheView($class);
            foreach (self::collectsObjects($class) as $name => $line) {
                $notes[] = "{$file}:{$line}: \${$name} collects objects. Livewire 3 keeps only plain values, models, collections, enums and dates in a public property, and fails with \"Property type not supported\" on any other: if they are something else, keep only what the view needs (a title, an id), or give them to the view from render().";
            }
            $add = [];
            foreach (self::written($class, $index) as $name => $keepable) {
                if (in_array($name, self::LIVEWIRES_OWN, true) || isset($below[strtolower((string) $class->namespacedName)][$name])
                    || self::has($class, $name, $index) || $index->classHasMethod($class, 'get' . str_replace('_', '', ucwords($name, '_')) . 'Property')) {
                    continue;
                }
                if (isset($given[$name]) || !$keepable) {
                    $notes[] = "{$file}: \${$name} is written but not declared, so Livewire 3 forgets it after each request. " . (isset($given[$name])
                        ? 'Not declared here because render() gives the view a value with the same name: check which of the two the view needs.'
                        : 'Not declared here because it holds objects Livewire 3 cannot keep: check that the view still gets it.');
                    continue;
                }
                $add[] = $name;
            }
            if ($add !== []) {
                $codes[$file] = $code;
                self::declare($edits[$file] ??= new SourceEdits(), $code, $class, $add);
            }
        }
        foreach ($edits as $file => $edit) {
            file_put_contents("{$projectPath}/{$file}", $edit->applyTo($codes[$file]));
        }

        return new RuleOutcome(array_keys($edits), $notes);
    }

    /** @param list<string> $names */
    private static function declare(SourceEdits $edits, string $code, Stmt\Class_ $class, array $names): void
    {
        $eol = str_contains($code, "\r\n") ? "\r\n" : "\n";
        $after = null;
        $afterProperty = false;
        foreach ($class->stmts as $stmt) {
            if ($stmt instanceof Stmt\Property || (!$afterProperty && ($stmt instanceof Stmt\TraitUse || $stmt instanceof Stmt\ClassConst))) {
                if ($stmt instanceof Stmt\Property && !$stmt->isPublic() && $afterProperty) {
                    continue; // beside the public ones, when there are any
                }
                $after = $stmt;
                $afterProperty = $stmt instanceof Stmt\Property;
            }
        }
        $first = $after ?? $class->stmts[0];
        $line = substr($code, 0, $first->getStartFilePos());
        $line = substr($line, (int) strrpos("\n{$line}", "\n"));
        $indent = trim($line) === '' ? $line : '    ';
        $lines = implode('', array_map(static fn (string $n) => "{$eol}{$indent}public \${$n};", $names));
        if ($after === null) {
            $edits->insert(strpos($code, '{', ($class->implements !== [] ? end($class->implements) : $class->extends ?? $class->name)->getEndFilePos()) + 1, $lines . $eol);

            return;
        }
        $end = $after->getEndFilePos() + 1;
        // A comment that closes the line stays on it.
        if (preg_match('~\G[ \t]*(?://|#|/\*[^\r\n]*\*/[ \t]*(?=\r?\n))[^\r\n]*~', $code, $m, 0, $end)) {
            $end += strlen($m[0]);
        }
        $edits->insert($end, ($afterProperty ? '' : $eol) . $lines);
    }

    /**
     * The names $this->name = … gives a value to, in the class and in the app's traits it uses.
     *
     * @return array<string, bool> false when a value is one Livewire 3 refuses to keep in a property
     */
    private static function written(Stmt\ClassLike $class, ClassIndex $index, int $depth = 0): array
    {
        $names = [];
        $add = static function (?Node $target, ?Expr $value) use (&$names, &$add): void {
            if ($target instanceof Expr\List_ || $target instanceof Expr\Array_) {
                foreach ($target->items as $item) {
                    $add($item?->value, null);
                }
            } elseif ($target instanceof Expr\PropertyFetch && $target->var instanceof Expr\Variable && $target->var->name === 'this' && $target->name instanceof Node\Identifier) {
                $names[$target->name->toString()] = ($names[$target->name->toString()] ?? true) && self::keepable($value);
            }
        };
        foreach (self::ownCode($class->stmts) as $node) {
            if ($node instanceof Expr\Assign || $node instanceof Expr\AssignRef || $node instanceof Expr\AssignOp\Coalesce) {
                $add($node->var, $node->expr);
            } elseif ($node instanceof Stmt\Foreach_) {
                $add($node->valueVar, null);
                $add($node->keyVar, null);
            }
        }
        foreach ($depth < 8 ? $class->getTraitUses() : [] as $use) {
            foreach ($use->traits as $trait) {
                $declaration = $index->declaration(ClassIndex::resolved($trait));
                if ($declaration !== null && !str_contains(str_replace('\\', '/', $declaration['file']), '/vendor/')) {
                    foreach (self::written($declaration['node'], $index, $depth + 1) as $name => $keepable) {
                        $names[$name] = ($names[$name] ?? true) && $keepable;
                    }
                }
            }
        }

        return $names;
    }

    /** Public properties that get $this->name[] = $x where $x is used as an object. @return array<string, int> name => line */
    private static function collectsObjects(Stmt\Class_ $class): array
    {
        $public = [];
        foreach ($class->getProperties() as $property) {
            foreach ($property->isPublic() ? $property->props : [] as $item) {
                $public[$item->name->toString()] = true;
            }
        }
        $found = [];
        foreach ($class->getMethods() as $method) {
            $objects = $added = [];
            foreach (self::ownCode($method->stmts ?? []) as $node) {
                if (($node instanceof Expr\MethodCall || $node instanceof Expr\PropertyFetch) && $node->var instanceof Expr\Variable && is_string($node->var->name) && $node->var->name !== 'this') {
                    // One with an id is a model, almost always: Livewire 3 keeps those.
                    $objects[$node->var->name] = ($objects[$node->var->name] ?? true) && !($node->name instanceof Node\Identifier && $node->name->toString() === 'id');
                } elseif ($node instanceof Expr\Assign && $node->var instanceof Expr\ArrayDimFetch && $node->var->var instanceof Expr\PropertyFetch && $node->var->var->var instanceof Expr\Variable
                    && $node->var->var->var->name === 'this' && $node->var->var->name instanceof Node\Identifier && $node->expr instanceof Expr\Variable && is_string($node->expr->name)) {
                    $added[$node->var->var->name->toString()] = [$node->expr->name, $node->getStartLine()];
                }
            }
            foreach ($added as $name => [$variable, $line]) {
                if (isset($public[$name]) && ($objects[$variable] ?? false)) {
                    $found[$name] ??= $line;
                }
            }
        }

        return $found;
    }

    /** An array is kept by Livewire 2 whatever is in it (as JSON); Livewire 3 stops at objects it does not know. */
    private static function keepable(?Expr $value): bool
    {
        if (!$value instanceof Expr\Array_) {
            return true;
        }
        foreach (SourceEdits::walk([$value]) as $node) {
            if ($node instanceof Expr\New_ || $node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction
                || (($node instanceof Expr\MethodCall || $node instanceof Expr\StaticCall) && $node->name instanceof Node\Identifier && preg_match('/paginate$/i', $node->name->toString()))) {
                return false;
            }
        }

        return true;
    }

    /** Names render() hands to the view with a value that is not the property itself: array keys, compact(), with(). @return array<string, true> */
    private static function givenToTheView(Stmt\Class_ $class): array
    {
        $names = [];
        $add = static function (string $name, ?Expr $value) use (&$names): void {
            $itself = $value instanceof Expr\PropertyFetch && $value->var instanceof Expr\Variable && $value->var->name === 'this'
                && $value->name instanceof Node\Identifier && $value->name->toString() === $name;
            if (!$itself) {
                $names[$name] = true;
            }
        };
        foreach (SourceEdits::walk($class->getMethod('render')?->stmts ?? []) as $node) {
            if ($node instanceof Node\ArrayItem && $node->key instanceof Node\Scalar\String_) {
                $add($node->key->value, $node->value);
            } elseif ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name && strtolower($node->name->toString()) === 'compact') {
                foreach (SourceEdits::walk($node->args) as $string) {
                    if ($string instanceof Node\Scalar\String_) {
                        $add($string->value, null);
                    }
                }
            } elseif ($node instanceof Expr\MethodCall && $node->name instanceof Node\Identifier && !$node->isFirstClassCallable() && preg_match('/^with(\w*)$/', $node->name->toString(), $m)) {
                $args = $node->getArgs();
                if ($m[1] === '' && ($args[0]->value ?? null) instanceof Node\Scalar\String_) {
                    $add($args[0]->value->value, $args[1]->value ?? null);
                } elseif ($m[1] !== '') {
                    $add(lcfirst($m[1]), $args[0]->value ?? null);
                    $add(strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $m[1])), $args[0]->value ?? null);
                }
            }
        }

        return $names;
    }

    /** The nodes whose $this is the class's: not those of a class written inside it. */
    private static function ownCode(array $nodes): iterable
    {
        foreach ($nodes as $node) {
            if (!$node instanceof Node || $node instanceof Stmt\ClassLike) {
                continue;
            }
            yield $node;
            foreach ($node->getSubNodeNames() as $name) {
                yield from self::ownCode(is_array($node->{$name}) ? $node->{$name} : [$node->{$name}]);
            }
        }
    }

    /** True when the property exists for the class, or when a class or trait above it cannot be read. */
    private static function has(Stmt\ClassLike $class, string $name, ClassIndex $index, int $depth = 0): bool
    {
        if ($depth > 15 || isset(self::ownProperties($class)[$name])) {
            return true;
        }
        foreach (self::above($class) as $above) {
            $declaration = $index->declaration($above);
            if ($declaration === null || self::has($declaration['node'], $name, $index, $depth + 1)) {
                return true;
            }
        }

        return false;
    }

    /** Properties of the class and of its traits. @return array<string, true> */
    private static function declared(Stmt\ClassLike $class, ClassIndex $index, int $depth = 0): array
    {
        $names = self::ownProperties($class);
        foreach ($depth < 8 ? $class->getTraitUses() : [] as $use) {
            foreach ($use->traits as $trait) {
                $node = $index->declaration(ClassIndex::resolved($trait))['node'] ?? null;
                $names += $node !== null ? self::declared($node, $index, $depth + 1) : [];
            }
        }

        return $names;
    }

    /** @return array<string, true> */
    private static function ownProperties(Stmt\ClassLike $class): array
    {
        $names = [];
        foreach ($class->getProperties() as $property) {
            foreach ($property->props as $item) {
                $names[$item->name->toString()] = true;
            }
        }
        foreach ($class->getMethod('__construct')?->params ?? [] as $param) {
            if ($param->flags !== 0 && $param->var instanceof Expr\Variable && is_string($param->var->name)) {
                $names[$param->var->name] = true;
            }
        }

        return $names;
    }

    /** @return list<string> */
    private static function above(Stmt\ClassLike $class): array
    {
        $names = $class instanceof Stmt\Class_ && $class->extends !== null ? [ClassIndex::resolved($class->extends)] : [];
        foreach ($class->getTraitUses() as $use) {
            foreach ($use->traits as $trait) {
                $names[] = ClassIndex::resolved($trait);
            }
        }

        return $names;
    }
}
