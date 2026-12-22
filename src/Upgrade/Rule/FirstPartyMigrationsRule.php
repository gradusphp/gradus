<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;

/**
 * Sanctum 4, Cashier 15, Cashier Paddle 2 and Telescope 5 stopped loading their migrations from vendor/ and removed ignoreMigrations() ("Call to
 * undefined method"), as Passport 12 did (PassportMigrationsRule):
 * - an app that called ignoreMigrations() already has its own copies: the call goes;
 * - an app that did not, and has no copy, gets them under the same file names, which its migrations table lists.
 */
final class FirstPartyMigrationsRule implements CodeRule
{
    /** package => [class, major, a migration of its own the app may already have] */
    private const PACKAGES = [
        'laravel/sanctum' => ['Sanctum', 4, '*personal_access_tokens*'],
        'laravel/cashier' => ['Cashier', 15, '*customer_columns*'],
        'laravel/telescope' => ['Telescope', 5, '*telescope_entries*'],
        'laravel/cashier-paddle' => ['Cashier', 2, '*create_customers_table*'],
    ];

    public function id(): string
    {
        return 'first-party-migrations';
    }

    public function title(): string
    {
        return 'Sanctum 4, Cashier 15, Cashier Paddle 2, Telescope 5: migrations belong to the app (ignoreMigrations() removed)';
    }

    public function appliesTo(StepContext $step): bool
    {
        foreach (self::PACKAGES as $package => [, $major]) {
            if ($step->packageReachesMajor($package, $major)) {
                return true;
            }
        }

        return false;
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = [];
        $notes = [];
        foreach (self::PACKAGES as $package => [$class, $major, $own]) {
            if (!$step->packageReachesMajor($package, $major)) {
                continue;
            }
            $ignored = false;
            foreach (PhpFiles::in($projectPath, ['app', 'bootstrap', 'config', 'tests']) as $relative => $absolute) {
                $code = (string) file_get_contents($absolute);
                $new = (string) preg_replace('/^[ \t]*\\\\?(?:Laravel\\\\' . $class . '\\\\)?' . $class . '::ignoreMigrations\(\);[ \t]*(?>\r\n|\n|\r)/m', '', $code);
                if ($new !== $code) {
                    $ignored = true;
                    file_put_contents($absolute, $new);
                    $changed[] = $relative;
                }
            }
            $source = "{$projectPath}/vendor/{$package}/database/migrations";
            $target = "{$projectPath}/database/migrations";
            if ($ignored || !is_dir($source) || !is_dir($target) || (glob("{$target}/{$own}") ?: []) !== []) {
                continue;
            }
            $copied = [];
            foreach (glob("{$source}/*.php") ?: [] as $file) {
                if (!is_file("{$target}/" . basename($file)) && copy($file, "{$target}/" . basename($file))) {
                    $copied[] = 'database/migrations/' . basename($file);
                }
            }
            if ($copied !== []) {
                $changed = [...$changed, ...$copied];
                $notes[] = "{$class}'s migrations were copied to database/migrations with their original names: databases that ran them from vendor/ already list them, new databases get them as before.";
            }
        }

        return new RuleOutcome(array_values(array_unique($changed)), $notes);
    }
}
