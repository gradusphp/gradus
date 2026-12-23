<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Livewire 3 keeps a component's id out of its properties: $this->id fails ("Property [$id] not found on component"),
 * getId() returns it. A component with an $id of its own, or that writes to it, means something else by it.
 * The same for the page of a component with WithPagination: $this->page is gone, getPage() returns it, and a 'page' in
 * $queryString answers ?page=2 with "Property $page does not exist" (WithPagination keeps the page in the address itself).
 */
final class LivewireIdRule implements CodeRule
{
    private const METHODS = ['id' => 'getId', 'page' => 'getPage'];

    public function id(): string
    {
        return 'livewire3-component-id';
    }

    public function title(): string
    {
        return 'Livewire 3: a component\'s $this->id → $this->getId() and $this->page → $this->getPage(), in its class and its views';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->packageReachesMajor('livewire/livewire', 3);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $index = new ClassIndex($projectPath);
        $changed = $notes = [];
        $views = $own = ['id' => [], 'page' => []];
        foreach (PhpFiles::in($projectPath, ['app']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (str_ends_with($relative, '.blade.php') || !preg_match('/\bextends\b/', $code)) {
                continue;
            }
            $edits = new SourceEdits();
            foreach (SourceEdits::walk(SourceEdits::parse($code) ?? []) as $class) {
                if (!$class instanceof Stmt\Class_ || !LivewireEventsRule::isComponent($class, $index)) {
                    continue;
                }
                $names = array_fill_keys(LivewireRootRule::viewsOf($class, $relative), true);
                if (!self::declares($class, $index, 'page')) {
                    self::dropFromQueryString($edits, $code, $class);
                }
                foreach (self::METHODS as $property => $method) {
                    if ($property === 'page' && !self::paginates($class, $index)) {
                        continue;
                    }
                    if (self::hasItsOwn($class, $index, $property)) {
                        $own[$property] += $names;
                        if ($property === 'page' && !self::declares($class, $index, $property)) {
                            $notes[] = "{$relative}: it writes to \$this->page, which no longer moves the pagination in Livewire 3, without any error: use \$this->setPage(…), and \$this->getPage() to read it.";
                        }
                        continue;
                    }
                    $views[$property] += $names;
                    self::convertClass($edits, $code, $class, $property, $method);
                }
            }
            $new = $edits->applyTo($code);
            if ($new !== $code) {
                file_put_contents($absolute, $new);
                $changed[] = $relative;
            }
        }
        foreach (array_keys($views['id'] + $views['page']) as $view) {
            $relative = 'resources/views/' . str_replace('.', '/', (string) $view) . '.blade.php';
            if (!is_file("{$projectPath}/{$relative}")) {
                continue;
            }
            $code = (string) file_get_contents("{$projectPath}/{$relative}");
            $new = $code;
            foreach (self::METHODS as $property => $method) {
                if (isset($views[$property][$view]) && !isset($own[$property][$view])) {
                    $new = (string) preg_replace('/\$this->' . $property . '\b(?!\s*(?:\(|=(?![=>])))/', "\$this->{$method}()", $new);
                }
            }
            if ($new !== $code) {
                file_put_contents("{$projectPath}/{$relative}", $new);
                $changed[] = $relative;
            }
        }

        return new RuleOutcome(array_values(array_unique($changed)), $notes);
    }

    private static function dropFromQueryString(SourceEdits $edits, string $code, Stmt\Class_ $class): void
    {
        $places = [$class->getMethod('queryString')];
        foreach ($class->getProperties() as $property) {
            $places[] = $property->props[0]->name->toString() === 'queryString' ? $property : null;
        }
        foreach (SourceEdits::walk(array_filter($places)) as $array) {
            foreach ($array instanceof Expr\Array_ ? $array->items : [] as $item) {
                $name = $item->key ?? $item->value;
                if (!$name instanceof Node\Scalar\String_ || $name->value !== 'page' || $array->getAttribute('parent') instanceof Node\ArrayItem) {
                    continue;
                }
                $start = $item->getStartFilePos();
                $end = $item->getEndFilePos() + 1;
                preg_match('/\G\s*,/', $code, $comma, 0, $end);
                $end += strlen($comma[0] ?? '');
                $line = strrpos("\n" . substr($code, 0, $start), "\n");
                if (trim(substr($code, $line, $start - $line)) === '' && preg_match('/\G[ \t]*\r?\n/', $code, $rest, 0, $end)) {
                    [$start, $end] = [$line, $end + strlen($rest[0])]; // the whole line was its own
                } elseif (preg_match('/\G[ \t]+/', $code, $rest, 0, $end)) {
                    $end += strlen($rest[0]);
                }
                $edits->replace($start, $end, '');
            }
        }
    }

    private static function convertClass(SourceEdits $edits, string $code, Stmt\Class_ $class, string $property, string $method): void
    {
        foreach (SourceEdits::walk($class->stmts) as $node) {
            if (self::isIt($node, $property)) {
                // "row-$this->id" in a string: a call needs the braces.
                $bare = $node->getAttribute('inString') === true && ($code[$node->getStartFilePos() - 1] ?? '') !== '{';
                $edits->replace($node->getStartFilePos(), $node->getEndFilePos() + 1, $bare ? "{\$this->{$method}()}" : "\$this->{$method}()");
            }
            if ($node instanceof Node\Scalar\InterpolatedString) {
                foreach ($node->parts as $part) {
                    $part->setAttribute('inString', true);
                }
            }
        }
    }

    private static function isIt(mixed $node, string $property): bool
    {
        return $node instanceof Expr\PropertyFetch && $node->var instanceof Expr\Variable && $node->var->name === 'this'
            && $node->name instanceof Node\Identifier && $node->name->toString() === $property;
    }

    /** The property declared or written in the component, in the app's classes above it or in their traits. */
    private static function hasItsOwn(Stmt\ClassLike $class, ClassIndex $index, string $property): bool
    {
        return self::any($class, $index, static fn (Node $node) => self::isDeclaration($node, $property)
            || (($node instanceof Expr\Assign || $node instanceof Expr\AssignOp || $node instanceof Expr\AssignRef) && self::isIt($node->var, $property))
            || (($node instanceof Expr\PostInc || $node instanceof Expr\PostDec || $node instanceof Expr\PreInc || $node instanceof Expr\PreDec) && self::isIt($node->var, $property)));
    }

    private static function declares(Stmt\ClassLike $class, ClassIndex $index, string $property): bool
    {
        return self::any($class, $index, static fn (Node $node) => self::isDeclaration($node, $property));
    }

    private static function isDeclaration(Node $node, string $property): bool
    {
        return ($node instanceof Node\PropertyItem && $node->name->toString() === $property)
            || ($node instanceof Node\Param && $node->flags !== 0 && $node->var instanceof Expr\Variable && $node->var->name === $property);
    }

    private static function paginates(Stmt\ClassLike $class, ClassIndex $index): bool
    {
        return self::any($class, $index, static fn (Node $node) => $node instanceof Stmt\TraitUse
            && array_filter($node->traits, static fn (Node\Name $t) => strcasecmp(ClassIndex::resolved($t), 'Livewire\\WithPagination') === 0) !== []);
    }

    /** True when a node of the class, or of a class or trait above it, passes the test. */
    private static function any(Stmt\ClassLike $class, ClassIndex $index, \Closure $test, int $depth = 0): bool
    {
        foreach (SourceEdits::walk($class->stmts) as $node) {
            if ($test($node)) {
                return true;
            }
        }
        $above = $class instanceof Stmt\Class_ && $class->extends !== null ? [$class->extends] : [];
        foreach ($class->getTraitUses() as $use) {
            $above = [...$above, ...$use->traits];
        }
        foreach ($depth < 15 ? $above : [] as $name) {
            $declaration = $index->declaration(ClassIndex::resolved($name));
            if ($declaration !== null && self::any($declaration['node'], $index, $test, $depth + 1)) {
                return true;
            }
        }

        return false;
    }
}
