<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;

/**
 * PHP 8.5 has native array_first() and array_last(), and Laravel 13 brings them to older PHP through
 * symfony/polyfill-php85. They take only the array, while the old helpers of the same name (laravel/helpers, or an
 * app's own) took a callback and a default: array_first($users, fn ($u) => $u->active) silently returns the first
 * user, active or not, or fails with too many arguments. The upgrade guide's fix is Arr::first() and Arr::last(), which
 * the old helpers called anyway, so every call keeps its result:
 *
 *     array_first($items, $callback, $default)   →   \Illuminate\Support\Arr::first($items, $callback, $default)
 *
 * In PHP files (parsed) and Blade templates. An app that declares its own array_first() is listed instead.
 */
final class ArrayFirstLastRule implements CodeRule
{
    public function id(): string
    {
        return 'array-first-last';
    }

    public function title(): string
    {
        return 'Laravel 13 / PHP 8.5: array_first() and array_last() helpers → Arr::first() and Arr::last() (same results)';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->reachesLaravel(13) || $step->reachesPhp('8.5');
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $files = [];
        foreach (PhpFiles::in($projectPath, ['app', 'routes', 'config', 'database', 'src', 'tests', 'bootstrap']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (preg_match('/\barray_(first|last)\s*\(/i', $code)) {
                $files[$relative] = [$absolute, $code, SourceEdits::parse($code)];
            }
        }
        // An app that declares the function itself defines what it does: left to the owner.
        foreach ($files as $relative => [, , $stmts]) {
            foreach (SourceEdits::walk($stmts ?? []) as $node) {
                if ($node instanceof Stmt\Function_ && in_array(strtolower($node->name->toString()), ['array_first', 'array_last'], true)) {
                    return new RuleOutcome([], ["{$relative} declares its own {$node->name->toString()}(): with PHP 8.5, or Laravel 13's polyfill loaded first, it may no longer be the one called. Rename it, or call Arr::first()/Arr::last()."]);
                }
            }
        }
        $changed = [];
        foreach ($files as $relative => [$absolute, $code, $stmts]) {
            $edits = new SourceEdits();
            foreach (SourceEdits::walk($stmts ?? []) as $node) {
                if ($node instanceof Expr\FuncCall && $node->name instanceof Name && !$node->name->isQualified() && in_array($fn = strtolower($node->name->toString()), ['array_first', 'array_last'], true)) {
                    $edits->replace($node->name->getStartFilePos(), $node->name->getEndFilePos() + 1, '\\Illuminate\\Support\\Arr::' . substr($fn, 6));
                }
            }
            if (!$edits->isEmpty()) {
                file_put_contents($absolute, $edits->applyTo($code));
                $changed[] = $relative;
            }
        }
        foreach (BladeFiles::in($projectPath) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            $new = (string) preg_replace('/(?<![\w\\\\>:$])array_(first|last)\s*\(/i', '\\Illuminate\\Support\\Arr::$1(', $code);
            if ($new !== $code) {
                file_put_contents($absolute, $new);
                $changed[] = $relative;
            }
        }

        return new RuleOutcome($changed);
    }
}
