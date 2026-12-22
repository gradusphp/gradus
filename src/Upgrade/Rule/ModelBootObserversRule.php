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
 *
 * The user model has the same problem when its boot(), or that of a trait it uses, asks who is signed in
 * (auth()->user()): answering creates a user while the class boots. What such a method does moves there too.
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
        $users = $this->userModels($projectPath);
        foreach (PhpFiles::in($projectPath, ['app', 'src', 'modules', 'Modules', 'tests']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (!preg_match('/function\s+boot/i', $code) || !preg_match('/::observe\s*\(|new\s+(?:static|self)\b|\bauth\s*\(|\bAuth::/i', $code) || ($stmts = SourceEdits::parse($code)) === null) {
                continue;
            }
            $edits = new SourceEdits();
            $moved = [];
            foreach (preg_match('/\bauth\s*\(|\bAuth::/i', $code) ? SourceEdits::walk($stmts) : [] as $node) {
                $method = self::isAuth($node) ? self::bootMethod($node) : null;
                if ($method === null || isset($moved[spl_object_id($method)]) || !self::bootsWithUsers($method, $users)) {
                    continue;
                }
                $moved[spl_object_id($method)] = true;
                $body = array_values($method->stmts ?? []);
                if (self::isParentBoot($body[0])) {
                    array_shift($body); // parent::boot() stays: it is the boot
                }
                if (array_filter($body, self::isParentBoot(...)) !== []) {
                    $notes[] = "{$relative}:{$node->getStartLine()}: {$method->name}() asks who is signed in while the user model boots: Laravel 13 refuses it. Move that part into static::whenBooted().";
                    continue;
                }
                $from = ($body[0]->getComments()[0] ?? null)?->getStartFilePos() ?? $body[0]->getStartFilePos();
                $to = $body[count($body) - 1]->getEndFilePos() + 1;
                $line = (int) strrpos(substr($code, 0, $from), "\n") + 1;
                $indent = preg_match('/^[ \t]*/', substr($code, $line, $from - $line), $m) ? $m[0] : '';
                $edits->insert($from, "// Laravel 13: who is signed in can only be asked once the user model has booted.\n{$indent}static::whenBooted(static function () {\n{$indent}");
                $edits->insert($to, "\n{$indent}});");
            }
            foreach (SourceEdits::walk($stmts) as $node) {
                $method = self::bootMethod($node);
                if ($method !== null && isset($moved[spl_object_id($method)])) {
                    continue;
                }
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

    /** @return array<string, true> short names, in lower case, of the user models and of the traits they use */
    private function userModels(string $projectPath): array
    {
        $names = [];
        foreach (PhpFiles::in($projectPath, ['app', 'src', 'modules', 'Modules']) as $absolute) {
            $code = (string) file_get_contents($absolute);
            if (!preg_match('/\bAuthenticatable\b|Foundation\\\\Auth\\\\User\b/', $code)) {
                continue;
            }
            foreach (SourceEdits::walk(SourceEdits::parse($code) ?? []) as $node) {
                if (!$node instanceof Stmt\Class_ || $node->name === null || ($node->extends === null && $node->implements === [])
                    || !preg_match('/\\\\Authenticatable$|Foundation\\\\Auth\\\\User$/', implode(' ', array_map(ClassIndex::resolved(...), array_filter([$node->extends]))) ?: '')) {
                    continue;
                }
                $names[strtolower($node->name->toString())] = true;
                foreach ($node->getTraitUses() as $use) {
                    foreach ($use->traits as $trait) {
                        $names[strtolower(substr((string) strrchr('\\' . ClassIndex::resolved($trait), '\\'), 1))] = true;
                    }
                }
            }
        }

        return $names;
    }

    /** @param array<string, true> $users */
    private static function bootsWithUsers(Stmt\ClassMethod $method, array $users): bool
    {
        $class = $method->getAttribute('parent');

        return $class instanceof Stmt\ClassLike && $class->name !== null && isset($users[strtolower($class->name->toString())]);
    }

    /** auth() or Auth::… */
    private static function isAuth(Node $node): bool
    {
        return ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name && strtolower($node->name->toString()) === 'auth')
            || ($node instanceof Expr\StaticCall && $node->class instanceof Node\Name && in_array(strtolower(ClassIndex::resolved($node->class)), ['auth', 'illuminate\support\facades\auth'], true));
    }

    private static function isParentBoot(Node $statement): bool
    {
        return $statement instanceof Stmt\Expression && $statement->expr instanceof Expr\StaticCall && $statement->expr->class instanceof Node\Name && strtolower($statement->expr->class->toString()) === 'parent';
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
