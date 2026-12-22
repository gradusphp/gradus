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
 */
final class LivewireIdRule implements CodeRule
{
    private const IN_VIEW = '/\$this->id\b(?!\s*(?:\(|=(?![=>])))/';

    public function id(): string
    {
        return 'livewire3-component-id';
    }

    public function title(): string
    {
        return 'Livewire 3: a component\'s $this->id → $this->getId(), in its class and its views';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->packageReachesMajor('livewire/livewire', 3);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $index = new ClassIndex($projectPath);
        $changed = [];
        $views = $own = [];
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
                if (self::hasItsOwn($class, $index)) {
                    $own += $names;
                    continue;
                }
                $views += $names;
                self::convertClass($edits, $code, $class);
            }
            $new = $edits->applyTo($code);
            if ($new !== $code) {
                file_put_contents($absolute, $new);
                $changed[] = $relative;
            }
        }
        foreach (array_keys(array_diff_key($views, $own)) as $view) {
            $relative = 'resources/views/' . str_replace('.', '/', (string) $view) . '.blade.php';
            if (!is_file("{$projectPath}/{$relative}")) {
                continue;
            }
            $code = (string) file_get_contents("{$projectPath}/{$relative}");
            $new = (string) preg_replace(self::IN_VIEW, '$this->getId()', $code);
            if ($new !== $code) {
                file_put_contents("{$projectPath}/{$relative}", $new);
                $changed[] = $relative;
            }
        }

        return new RuleOutcome($changed);
    }

    private static function convertClass(SourceEdits $edits, string $code, Stmt\Class_ $class): void
    {
        foreach (SourceEdits::walk($class->stmts) as $node) {
            if (self::isId($node)) {
                // "row-$this->id" in a string: a call needs the braces.
                $bare = $node->getAttribute('inString') === true && ($code[$node->getStartFilePos() - 1] ?? '') !== '{';
                $edits->replace($node->getStartFilePos(), $node->getEndFilePos() + 1, $bare ? '{$this->getId()}' : '$this->getId()');
            }
            if ($node instanceof Node\Scalar\InterpolatedString) {
                foreach ($node->parts as $part) {
                    $part->setAttribute('inString', true);
                }
            }
        }
    }

    private static function isId(mixed $node): bool
    {
        return $node instanceof Expr\PropertyFetch && $node->var instanceof Expr\Variable && $node->var->name === 'this'
            && $node->name instanceof Node\Identifier && $node->name->toString() === 'id';
    }

    /** An $id declared or written in the component, in the app's classes above it or in their traits. */
    private static function hasItsOwn(Stmt\ClassLike $class, ClassIndex $index, int $depth = 0): bool
    {
        foreach (SourceEdits::walk($class->stmts) as $node) {
            if (($node instanceof Node\PropertyItem && $node->name->toString() === 'id')
                || ($node instanceof Node\Param && $node->flags !== 0 && $node->var instanceof Expr\Variable && $node->var->name === 'id')
                || (($node instanceof Expr\Assign || $node instanceof Expr\AssignOp || $node instanceof Expr\AssignRef) && self::isId($node->var))) {
                return true;
            }
        }
        $above = $class instanceof Stmt\Class_ && $class->extends !== null ? [$class->extends] : [];
        foreach ($class->getTraitUses() as $use) {
            $above = [...$above, ...$use->traits];
        }
        foreach ($depth < 15 ? $above : [] as $name) {
            $declaration = $index->declaration(ClassIndex::resolved($name));
            if ($declaration !== null && self::hasItsOwn($declaration['node'], $index, $depth + 1)) {
                return true;
            }
        }

        return false;
    }
}
