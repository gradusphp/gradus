<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt;

/**
 * Newer Laravel keeps a fingerprint of the password in the session from the moment of signing in; before, the first page
 * after it did. Auth::logoutOtherDevices() saves the password with a new hash, so an app that calls it while signing in
 * (authenticated(), a very common snippet) leaves the old fingerprint behind, and the next page signs the user out:
 * nobody can get in any more. Forgetting it there lets the next page write it, as before:
 *
 *     Auth::logoutOtherDevices($request->password);
 *     session()->forget('password_hash_' . Auth::getDefaultDriver());
 */
final class LogoutOtherDevicesRule implements CodeRule
{
    public function id(): string
    {
        return 'logout-other-devices';
    }

    public function title(): string
    {
        return 'Auth::logoutOtherDevices() while signing in: the session forgets the old password\'s fingerprint, or the next page signs the user out';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->reachesLaravel(11) || $step->reachesLaravel(12) || $step->reachesLaravel(13);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        // The release installed says whether signing in writes it.
        if (!str_contains((string) @file_get_contents("{$projectPath}/vendor/laravel/framework/src/Illuminate/Auth/SessionGuard.php"), "'password_hash_'")) {
            return new RuleOutcome();
        }
        $changed = [];
        foreach (PhpFiles::in($projectPath, ['app', 'src']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (!str_contains($code, 'logoutOtherDevices(') || str_contains($code, 'password_hash_')) {
                continue;
            }
            $edits = new SourceEdits();
            foreach (SourceEdits::walk(SourceEdits::parse($code) ?? []) as $node) {
                if (!$node instanceof Stmt\Expression) {
                    continue;
                }
                $call = $node->expr instanceof Expr\Assign ? $node->expr->expr : $node->expr;
                if ((!$call instanceof Expr\StaticCall && !$call instanceof Expr\MethodCall) || !$call->name instanceof Identifier || $call->name->toString() !== 'logoutOtherDevices'
                    || ($call instanceof Expr\MethodCall && $call->var instanceof Expr\Variable && $call->var->name === 'this')
                    || ($call instanceof Expr\StaticCall && !preg_match('/(^|\\\\)Auth$/', SourceEdits::text($code, $call->class)))) {
                    continue; // a method of the app's own with that name
                }
                $start = (int) strrpos(substr($code, 0, $node->getStartFilePos()), "\n") + 1;
                $indent = preg_match('/^[ \t]*/', substr($code, $start, $node->getStartFilePos() - $start), $m) ? $m[0] : '';
                $edits->insert($node->getEndFilePos() + 1, "\n{$indent}session()->forget('password_hash_' . " . self::guard($code, $call) . '); // the password has a new hash: the next page writes its fingerprint');
            }
            if (!$edits->isEmpty()) {
                file_put_contents($absolute, $edits->applyTo($code));
                $changed[] = $relative;
            }
        }

        return new RuleOutcome($changed);
    }

    /** The guard's name, as written in Auth::guard('admin')->logoutOtherDevices(), or the default one. */
    private static function guard(string $code, Expr\StaticCall|Expr\MethodCall $call): string
    {
        $guard = $call instanceof Expr\MethodCall ? $call->var : null;
        if (($guard instanceof Expr\StaticCall || $guard instanceof Expr\MethodCall) && $guard->name instanceof Identifier && $guard->name->toString() === 'guard' && ($guard->args[0] ?? null) instanceof Arg) {
            return SourceEdits::text($code, $guard->args[0]->value);
        }
        if ($guard instanceof Expr\FuncCall && ($guard->args[0] ?? null) instanceof Arg) {
            return SourceEdits::text($code, $guard->args[0]->value); // auth('admin')
        }

        return '\\Illuminate\\Support\\Facades\\Auth::getDefaultDriver()';
    }
}
