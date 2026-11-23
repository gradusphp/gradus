<?php

declare(strict_types=1);

namespace LaravelUpgrader\Upgrade\Rule;

use LaravelUpgrader\Upgrade\StepContext;

/**
 * Laravel 9 removed dispatchNow(), deprecated since 8 for dispatchSync(): "Call to undefined function dispatch_now()".
 * - The dispatch_now() helper (also when named in a string, for a dynamic call) becomes dispatch_sync(), unless the
 *   app defines a dispatch_now() function of its own.
 * - Bus::dispatchNow() becomes Bus::dispatchSync().
 * Other ->dispatchNow() / ::dispatchNow() calls are listed, not changed: an app may define a method of that name
 * itself (Akaunting's Jobs trait does), and then the call is the app's, not Laravel's.
 */
final class DispatchNowRule implements CodeRule
{
    public function id(): string
    {
        return 'laravel9-dispatch-now';
    }

    public function title(): string
    {
        return 'Laravel 9: dispatch_now() and Bus::dispatchNow() → dispatch_sync() and Bus::dispatchSync()';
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
            if (!$definesHelper) {
                // The call, and the name as a string ('dispatch_now' handed to call_user_func and the like).
                $new = (string) preg_replace('/(?<![\w$>:\\\\])dispatch_now(?=\s*\()|(?<=[\'"])dispatch_now(?=[\'"])/', 'dispatch_sync', $new);
            }
            $new = (string) preg_replace('/\b(\\\\?(?:Illuminate\\\\Support\\\\Facades\\\\)?Bus)::dispatchNow\s*\(/', '$1::dispatchSync(', $new);
            if ($new !== $code) {
                file_put_contents($absolute, $new);
                $changed[] = $relative;
            }
            if (!$definesMethod && preg_match_all('/(->|::)dispatchNow\s*\(/', $new, $m) && $m[0] !== []) {
                $notes[] = "{$relative}: " . count($m[0]) . ' dispatchNow() call(s): Laravel 9 removed it, use dispatchSync() (left as is: check the method is Laravel\'s).';
            }
        }

        return new RuleOutcome($changed, $notes);
    }
}
