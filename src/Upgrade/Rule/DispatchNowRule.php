<?php

declare(strict_types=1);

namespace LaravelUpgrader\Upgrade\Rule;

use LaravelUpgrader\Upgrade\StepContext;

/**
 * Laravel 9 removed the dispatch_now() helper and Bus::dispatchNow(): "Call to undefined function dispatch_now()".
 * dispatch_sync() is not the same: for a ShouldQueue job it goes through the sync queue, which serializes the job
 * ("Failed to serialize job …" when it holds a closure or an upload). dispatch_now() ran the job in the process,
 * without any queue, through Illuminate\Bus\Dispatcher::dispatchNow(), which still exists. So:
 * - dispatch_now(…) → app(\Illuminate\Bus\Dispatcher::class)->dispatchNow(…), unless the app defines its own;
 * - 'dispatch_now' returned or passed for a dynamic call → the same method as a callable;
 * - Bus::dispatchNow(…) → app(\Illuminate\Bus\Dispatcher::class)->dispatchNow(…).
 * Other ->dispatchNow() calls are left: an app may define a method of that name itself (Akaunting's Jobs trait does).
 */
final class DispatchNowRule implements CodeRule
{
    public function id(): string
    {
        return 'laravel9-dispatch-now';
    }

    public function title(): string
    {
        return 'Laravel 9: dispatch_now() and Bus::dispatchNow() removed → the dispatcher\'s dispatchNow() (same behavior, no queue)';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->reachesLaravel(9);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $dirs = ['app', 'modules', 'Modules', 'database', 'routes', 'tests', 'config', 'src'];
        $definesHelper = false;
        $definesMethod = false;
        foreach (PhpFiles::in($projectPath, $dirs) as $absolute) {
            $code = (string) file_get_contents($absolute);
            $definesHelper = $definesHelper || (bool) preg_match('/function\s+dispatch_now\s*\(/', $code);
            $definesMethod = $definesMethod || (bool) preg_match('/function\s+dispatchNow\s*\(/', $code);
        }

        $changed = [];
        $notes = [];
        foreach (PhpFiles::in($projectPath, $dirs) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (!str_contains($code, 'dispatch_now') && !str_contains($code, 'dispatchNow')) {
                continue;
            }
            $new = $code;
            $direct = 'app(\\Illuminate\\Bus\\Dispatcher::class)->dispatchNow(';
            if (!$definesHelper) {
                $new = (string) preg_replace('/(?<![\w$>:\\\\])dispatch_now\s*\(/', $direct, $new);
                // The name as a string, where it is returned or handed over to be called.
                $new = (string) preg_replace('/((?:return\b[^;\n]*?|call_user_func(?:_array)?\s*\(\s*))([\'"])dispatch_now\2/', '$1[app(\\Illuminate\\Bus\\Dispatcher::class), \'dispatchNow\']', $new);
                if (preg_match('/[\'"]dispatch_now[\'"]/', $new)) {
                    $notes[] = "{$relative}: 'dispatch_now' is named in a string: the helper is gone in Laravel 9; call app(\\Illuminate\\Bus\\Dispatcher::class)->dispatchNow() instead.";
                }
            }
            $new = (string) preg_replace('/(?:\\\\?Illuminate\\\\Support\\\\Facades\\\\|\\\\)?\bBus::dispatchNow\s*\(/', $direct, $new);
            if ($new !== $code) {
                file_put_contents($absolute, $new);
                $changed[] = $relative;
            }
            if (!$definesMethod && preg_match_all('/(?<!Dispatcher::class\))(->|::)dispatchNow\s*\(/', $new, $m) && $m[0] !== []) {
                $notes[] = "{$relative}: " . count($m[0]) . ' dispatchNow() call(s): Laravel 9 removed it from the Bus facade and the Dispatchable trait (left as is: check the method is Laravel\'s; app(\\Illuminate\\Bus\\Dispatcher::class)->dispatchNow() keeps its behavior).';
            }
        }

        return new RuleOutcome($changed, $notes);
    }
}
