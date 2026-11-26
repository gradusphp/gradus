<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Laravel 10's translation FileLoader takes several paths: loadPath($path, $locale, $group) became
 * loadPaths(array $paths, …) and the $path property became $paths. An app loader extending it (BookStack's, found by
 * your agent) fails with "Call to undefined method …\FileLoader::loadPath()".
 *
 * $this->loadPath($x, …) becomes $this->loadPaths([$x], …), and $this->loadPath($this->path, …) becomes
 * $this->loadPaths($this->paths, …): for one path, loadPaths() reads the same {path}/{locale}/{group}.php and
 * returns the same array. Other reads of $this->path become $this->paths[0], the path the loader was built with.
 * A loader that declares loadPath() or $path itself, or assigns $this->path, is listed instead.
 */
final class TranslationLoadPathsRule implements CodeRule
{
    public function id(): string
    {
        return 'laravel10-translation-load-paths';
    }

    public function title(): string
    {
        return 'Laravel 10: translation loaders extending FileLoader call loadPaths() and read $paths (same files, same result)';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->reachesLaravel(10);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $index = new ClassIndex($projectPath);
        $changed = [];
        $notes = [];
        foreach (PhpFiles::in($projectPath, ['app', 'src', 'modules', 'Modules']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (!str_contains($code, 'extends') || !preg_match('/loadPath\b|->path\b/', $code) || ($stmts = SourceEdits::parse($code)) === null) {
                continue;
            }
            $edits = new SourceEdits();
            foreach (SourceEdits::walk($stmts) as $class) {
                if (!$class instanceof Stmt\Class_ || $class->extends === null || !self::extendsFileLoader($index, ClassIndex::resolved($class->extends))) {
                    continue;
                }
                $name = $class->namespacedName?->toString() ?? 'class';
                if ($class->getMethod('loadPath') !== null || $class->getProperty('path') !== null || self::assignsPath($class)) {
                    $notes[] = "{$relative}: {$name} extends Laravel's translation FileLoader and keeps its own loadPath()/\$path: Laravel 10 reads \$this->paths through loadPaths(), so check it still loads its files.";
                    continue;
                }
                $asArgument = [];
                foreach (SourceEdits::walk($class->stmts) as $node) {
                    $call = ($node instanceof Expr\MethodCall && $node->var instanceof Expr\Variable && $node->var->name === 'this')
                        || ($node instanceof Expr\StaticCall && $node->class instanceof Node\Name && strtolower($node->class->toString()) === 'parent');
                    if (!$call || !$node->name instanceof Node\Identifier || $node->name->toString() !== 'loadPath' || $node->isFirstClassCallable() || $node->args === []) {
                        continue;
                    }
                    $first = $node->args[0];
                    $edits->replace($node->name->getStartFilePos(), $node->name->getEndFilePos() + 1, 'loadPaths');
                    if (self::isThisPath($first->value)) {
                        $edits->replace($first->value->name->getStartFilePos(), $first->value->name->getEndFilePos() + 1, 'paths');
                        $asArgument[spl_object_id($first->value)] = true;
                    } else {
                        $edits->insert($first->getStartFilePos(), '[');
                        $edits->insert($first->getEndFilePos() + 1, ']');
                    }
                }
                foreach (SourceEdits::walk($class->stmts) as $node) {
                    if (self::isThisPath($node) && !isset($asArgument[spl_object_id($node)])) {
                        // "$this->path/…" in a string takes one level only: "{$this->paths[0]}/…".
                        $bare = $node->getAttribute('parent') instanceof Node\Scalar\InterpolatedString && ($code[$node->getStartFilePos() - 1] ?? '') !== '{';
                        $bare
                            ? $edits->replace($node->getStartFilePos(), $node->getEndFilePos() + 1, '{$this->paths[0]}')
                            : $edits->replace($node->name->getStartFilePos(), $node->name->getEndFilePos() + 1, 'paths[0]');
                    }
                }
            }
            if (!$edits->isEmpty()) {
                file_put_contents($absolute, $edits->applyTo($code));
                $changed[] = $relative;
            }
        }

        return new RuleOutcome($changed, $notes);
    }

    private static function extendsFileLoader(ClassIndex $index, string $class, int $depth = 0): bool
    {
        if (strcasecmp($class, 'Illuminate\Translation\FileLoader') === 0) {
            return true;
        }
        $declaration = $depth > 10 ? null : $index->declaration($class);
        $node = $declaration['node'] ?? null;

        return $node instanceof Stmt\Class_ && $node->extends !== null && self::extendsFileLoader($index, ClassIndex::resolved($node->extends), $depth + 1);
    }

    /** @phpstan-assert-if-true Expr\PropertyFetch $node */
    private static function isThisPath(Node $node): bool
    {
        return $node instanceof Expr\PropertyFetch && $node->var instanceof Expr\Variable && $node->var->name === 'this'
            && $node->name instanceof Node\Identifier && $node->name->toString() === 'path';
    }

    private static function assignsPath(Stmt\Class_ $class): bool
    {
        foreach (SourceEdits::walk($class->stmts) as $node) {
            if (($node instanceof Expr\Assign || $node instanceof Expr\AssignOp || $node instanceof Expr\AssignRef) && self::isThisPath($node->var)) {
                return true;
            }
        }

        return false;
    }
}
