<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Laravel 13 refuses a model created while its own class boots ("The [bootIfNotBooted] method may not be called on
 * model [App\Ticket] while it is being booted"), and observe() creates one: every page that touches a model
 * whose boot() registers its observer answers 500. The registration moves right after the boot, with Laravel's own
 * whenBooted(): the same observers, before any event of the model can happen.
 */
final class ModelBootObserversRule implements CodeRule
{
    public function id(): string
    {
        return 'laravel13-observe-in-boot';
    }

    public function title(): string
    {
        return 'Laravel 13: observers a model registers in its boot() are registered as soon as it has booted';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->reachesLaravel(13);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = [];
        $notes = [];
        foreach (PhpFiles::in($projectPath, ['app', 'src', 'modules', 'Modules', 'tests']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (!preg_match('/function\s+boot/i', $code) || !preg_match('/::observe\s*\(|new\s+(?:static|self)\b/i', $code) || ($stmts = SourceEdits::parse($code)) === null) {
                continue;
            }
            $edits = new SourceEdits();
            foreach (SourceEdits::walk($stmts) as $node) {
                $method = self::bootMethod($node);
                if ($method === null) {
                    continue;
                }
                if ($node instanceof Stmt\Expression && $node->expr instanceof Expr\StaticCall && self::isObserve($node->expr, $method)) {
                    $edits->replace($node->getStartFilePos(), $node->getEndFilePos() + 1, 'static::whenBooted(static fn () => ' . SourceEdits::text($code, $node->expr) . ');');
                } elseif ($node instanceof Expr\New_ && $node->class instanceof Node\Name && in_array(strtolower($node->class->toString()), ['static', 'self'], true)) {
                    $notes[] = "{$relative}:{$node->getStartLine()}: a model created in its own {$method->name}(): Laravel 13 refuses it while the class boots. Move it into booted(), or into static::whenBooted().";
                }
            }
            if (!$edits->isEmpty()) {
                file_put_contents($absolute, $edits->applyTo($code));
                $changed[] = $relative;
            }
        }

        return new RuleOutcome($changed, $notes);
    }

    /** The static boot(), booting() or bootTrait() the node runs in: not one inside a closure, which runs later. */
    private static function bootMethod(Node $node): ?Stmt\ClassMethod
    {
        for ($at = $node->getAttribute('parent'); $at instanceof Node; $at = $at->getAttribute('parent')) {
            if ($at instanceof Stmt\ClassMethod) {
                $name = strtolower($at->name->toString());

                return $at->isStatic() && str_starts_with($name, 'boot') && $name !== 'booted' ? $at : null;
            }
            if ($at instanceof Node\FunctionLike) {
                return null;
            }
        }

        return null;
    }

    /** static::observe(), self::observe(), or the class's own name. */
    private static function isObserve(Expr\StaticCall $call, Stmt\ClassMethod $method): bool
    {
        if (!$call->class instanceof Node\Name || !$call->name instanceof Node\Identifier || strtolower($call->name->toString()) !== 'observe') {
            return false;
        }
        $class = $method->getAttribute('parent');
        $own = $class instanceof Stmt\ClassLike && $class->namespacedName !== null ? strtolower($class->namespacedName->toString()) : null;

        return in_array(strtolower($call->class->toString()), ['static', 'self'], true) || strtolower(ClassIndex::resolved($call->class)) === $own;
    }
}
