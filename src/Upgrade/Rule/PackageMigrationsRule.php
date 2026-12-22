<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Project\LocalModules;
use Gradus\Upgrade\StepContext;

/**
 * Some packages do not run their migrations themselves: the app publishes them once, as files of its own. When a new
 * release adds a column it ships one more to publish, and nothing says so: laravel-authentication-log 6 looks for
 * device_id at every sign-in, and without its migration nobody can sign in. Where the new release cannot work without
 * it, the migration is published as the package's guide asks; for the others a note names it.
 */
final class PackageMigrationsRule implements CodeRule
{
    private const ASIDE = '.gradus/package-migrations.json';
    /** Migrations their package cannot do without. Each one checks what is already there. */
    private const NEEDED = ['rappasoft/laravel-authentication-log' => ['add_new_features_to_authentication_log_table']];
    /** For a feature the app would have to turn on. */
    private const OPTIONAL = ['spatie/laravel-permission' => ['add_teams_fields']];

    public function id(): string
    {
        return 'package-migrations';
    }

    public function title(): string
    {
        return 'Migrations a package\'s new release asks to publish (laravel-authentication-log 6: its new columns)';
    }

    public function appliesTo(StepContext $step): bool
    {
        return true; // what each release ships is read from vendor/, in apply()
    }

    /** Before the update: the migrations each package the app requires offers to publish. */
    public static function setAside(string $projectPath): void
    {
        $offered = [];
        foreach (array_keys(LocalModules::requirements($projectPath)) as $package) {
            if (($names = array_keys(self::offered($projectPath, (string) $package))) !== []) {
                $offered[$package] = $names;
            }
        }
        @mkdir("{$projectPath}/.gradus", 0700, true);
        file_put_contents("{$projectPath}/" . self::ASIDE, json_encode($offered, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $before = json_decode((string) @file_get_contents("{$projectPath}/" . self::ASIDE), true) ?: [];
        $folder = "{$projectPath}/database/migrations";
        $changed = [];
        $notes = [];
        foreach ($before as $package => $names) {
            $published = array_filter($names, static fn (string $n) => self::isIn($folder, $n)) !== [];
            foreach ($published ? array_diff_key(self::offered($projectPath, (string) $package), array_flip($names)) : [] as $name => $stub) {
                if (self::isIn($folder, $name) || in_array($name, self::OPTIONAL[$package] ?? [], true)) {
                    continue;
                }
                if (!in_array($name, self::NEEDED[$package] ?? [], true)) {
                    $notes[] = "{$package} now offers one more migration to publish, {$name}: its new release may use what it adds. See its upgrade guide, then publish it with php artisan vendor:publish.";
                    continue;
                }
                // After every migration the app has, at a time that does not depend on when the upgrade runs.
                $files = array_map('basename', glob("{$folder}/[0-9]*.php") ?: []);
                sort($files);
                $last = \DateTimeImmutable::createFromFormat('!Y_m_d_His', substr(end($files) ?: '', 0, 17));
                $file = ($last === false ? new \DateTimeImmutable('2026-01-01') : $last->modify('+1 second'))->format('Y_m_d_His') . "_{$name}.php";
                copy($stub, "{$folder}/{$file}");
                $changed[] = "database/migrations/{$file}";
                $notes[] = "database/migrations/{$file} is the migration {$package} asks to publish for its new release: run php artisan migrate when you deploy.";
            }
        }

        return new RuleOutcome($changed, $notes);
    }

    /** @return array<string, string> name without date and extension => file */
    private static function offered(string $projectPath, string $package): array
    {
        $found = [];
        foreach (glob("{$projectPath}/vendor/{$package}/database/{migrations/,}*.stub", GLOB_BRACE) ?: [] as $file) {
            $found[(string) preg_replace('/^[\d_]+|(?:\.php)?\.stub$/', '', basename($file))] = $file;
        }

        return $found;
    }

    private static function isIn(string $folder, string $name): bool
    {
        return (glob("{$folder}/*_{$name}.php") ?: []) !== [];
    }
}
