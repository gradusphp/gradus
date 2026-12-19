<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;

/**
 * Passport 13 checks the permissions of its encryption keys and fails on a file others can read; Passport up to 11 wrote
 * them readable by all (644). Every API call answers 500 until they change. The keys are not in git: those of the copy
 * are fixed here, those on the servers are the owner's to fix with the deploy, so it is said.
 */
final class PassportKeyPermissionsRule implements CodeRule
{
    private const KEYS = ['storage/oauth-private.key', 'storage/oauth-public.key'];

    public function id(): string
    {
        return 'passport13-key-permissions';
    }

    public function title(): string
    {
        return 'Passport 13: encryption keys readable only by the app (600)';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->packageReachesMajor('laravel/passport', 13);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $keys = array_filter(self::KEYS, static fn (string $key) => is_file("{$projectPath}/{$key}"));
        if ($keys === []) {
            return new RuleOutcome(); // read from .env: no file to check
        }
        self::protect($projectPath);

        return new RuleOutcome([], ['Passport 13 refuses encryption keys other users can read, and every API call answers 500. With this deploy, on every server: chmod 600 storage/oauth-*.key (owned by the user PHP runs as).']);
    }

    public static function protect(string $projectPath): void
    {
        foreach (self::KEYS as $key) {
            if (is_file("{$projectPath}/{$key}")) {
                @chmod("{$projectPath}/{$key}", 0600);
            }
        }
    }
}
