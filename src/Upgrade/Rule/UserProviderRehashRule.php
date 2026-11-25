<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node\Stmt;

/**
 * Laravel 11 added rehashPasswordIfRequired() to the Illuminate\Contracts\Auth\UserProvider contract (passwords are
 * rehashed on login). An app's own provider (LDAP, SSO, an external user store) that implements the contract itself
 * no longer loads: "Class … contains 1 abstract method and must therefore be declared abstract or implement the
 * remaining methods (Illuminate\Contracts\Auth\UserProvider::rehashPasswordIfRequired)". The whole app stops.
 *
 * The method is added, empty: up to Laravel 10 no provider rehashed anything, so the app's logins behave as before.
 * Providers that extend EloquentUserProvider or DatabaseUserProvider inherit Laravel's method and are left alone.
 * Seen on BookStack (ExternalBaseUserProvider), where the agent wrote the same fix.
 */
final class UserProviderRehashRule implements CodeRule
{
    private const CONTRACT = 'illuminate\contracts\auth\userprovider';

    public function id(): string
    {
        return 'laravel11-user-provider-rehash';
    }

    public function title(): string
    {
        return 'Laravel 11: the app\'s own user providers get rehashPasswordIfRequired(), empty (no rehash, as before)';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->reachesLaravel(11);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = [];
        foreach (PhpFiles::in($projectPath, ['app', 'src']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (stripos($code, 'UserProvider') === false || ($stmts = SourceEdits::parse($code)) === null) {
                continue;
            }
            $edits = new SourceEdits();
            foreach (SourceEdits::walk($stmts) as $class) {
                if (!$class instanceof Stmt\Class_ || !self::implementsContract($class) || $class->getMethod('rehashPasswordIfRequired') !== null) {
                    continue;
                }
                $indent = self::indentOf($code, $class);
                $edits->insert($class->getEndFilePos(), self::method($indent));
            }
            if (!$edits->isEmpty()) {
                file_put_contents($absolute, $edits->applyTo($code));
                $changed[] = $relative;
            }
        }

        return new RuleOutcome($changed, $changed === [] ? [] : [
            'Laravel 11 rehashes passwords on login through the user provider (config hashing.rehash_on_login). Your own provider(s) got an empty '
            . 'rehashPasswordIfRequired(), so they keep never rehashing, as before: ' . implode(', ', $changed) . '. If one stores passwords itself, it can rehash them there.',
        ]);
    }

    private static function implementsContract(Stmt\Class_ $class): bool
    {
        foreach ($class->implements as $name) {
            if (strtolower(ltrim((string) ($name->getAttribute('resolvedName') ?? $name)->toString(), '\\')) === self::CONTRACT) {
                return true;
            }
        }

        return false;
    }

    /** The indentation of the class's members: that of its first statement, else four spaces more than the class. */
    private static function indentOf(string $code, Stmt\Class_ $class): string
    {
        $at = $class->stmts !== [] ? $class->stmts[0]->getStartFilePos() : $class->getStartFilePos();
        $lineStart = strrpos(substr($code, 0, $at), "\n");
        $prefix = substr($code, $lineStart === false ? 0 : $lineStart + 1, $at - ($lineStart === false ? 0 : $lineStart + 1));
        $indent = preg_match('/^[ \t]*/', $prefix, $m) ? $m[0] : '';

        return $class->stmts !== [] ? $indent : $indent . '    ';
    }

    private static function method(string $i): string
    {
        return "\n{$i}/**\n{$i} * Laravel 11 asks user providers to rehash passwords on login. This one never did (Laravel 10 never asked), and still does not.\n{$i} */\n"
            . "{$i}public function rehashPasswordIfRequired(\\Illuminate\\Contracts\\Auth\\Authenticatable \$user, #[\\SensitiveParameter] array \$credentials, bool \$force = false)\n"
            . "{$i}{\n{$i}}\n";
    }
}
