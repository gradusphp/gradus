<?php

declare(strict_types=1);

namespace LaravelUpgrader\Upgrade\Rule;

use LaravelUpgrader\Upgrade\StepContext;

/**
 * Passport 12 no longer loads its migrations from vendor/ (its upgrade guide: publish them), and
 * Passport::ignoreMigrations() is gone ("Call to undefined method Laravel\Passport\Passport::ignoreMigrations()").
 * - An app that called ignoreMigrations() already has its own copies: the call goes.
 * - An app that did not ran Passport's migrations from vendor/: they are copied to database/migrations under the
 *   same file names, which the migrations table already lists, so nothing runs again.
 */
final class PassportMigrationsRule implements CodeRule
{
    public function id(): string
    {
        return 'passport12-migrations';
    }

    public function title(): string
    {
        return 'Passport 12: migrations belong to the app (Passport::ignoreMigrations() removed)';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->packageReachesMajor('laravel/passport', 12);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = [];
        $notes = [];
        $calledIgnore = false;
        foreach (PhpFiles::in($projectPath, ['app', 'bootstrap', 'config', 'tests']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (!str_contains($code, 'ignoreMigrations')) {
                continue;
            }
            $new = (string) preg_replace('/^[ \t]*\\\\?(?:Laravel\\\\Passport\\\\)?Passport::ignoreMigrations\(\);[ \t]*\R/m', '', $code);
            if ($new !== $code) {
                $calledIgnore = true;
                file_put_contents($absolute, $new);
                $changed[] = $relative;
            }
        }

        if (!$calledIgnore) {
            $source = "{$projectPath}/vendor/laravel/passport/database/migrations";
            $target = "{$projectPath}/database/migrations";
            $own = array_map('basename', glob("{$target}/*oauth*") ?: []);
            if ($own === [] && is_dir($source) && is_dir($target)) {
                foreach (glob("{$source}/*.php") ?: [] as $file) {
                    if (!is_file("{$target}/" . basename($file))) {
                        copy($file, "{$target}/" . basename($file));
                        $changed[] = 'database/migrations/' . basename($file);
                    }
                }
                if ($changed !== []) {
                    $notes[] = 'Passport\'s migrations were copied to database/migrations with their original names: databases that ran them from vendor/ already list them, new databases get them as before. Check that the names match your migrations table.';
                }
            }
        }

        return new RuleOutcome($changed, $notes);
    }
}
