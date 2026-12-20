<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;

/**
 * Jetstream 3 no longer brings its Blade components (<x-jet-button>): new apps get them as files of their own. An app
 * that uses them keeps the ones it had, its own published version first, in resources/views/components/jet-….blade.php,
 * where Blade finds them under the same name: no template changes, and pages look as before. The same goes for the
 * e-mail that invites to a team. The package's files are gone after the update, so they are set aside before it.
 */
final class JetstreamComponentsRule implements CodeRule
{
    private const ASIDE = '.gradus/jetstream-views';
    private const TO = 'resources/views/components';

    public function id(): string
    {
        return 'jetstream3-components';
    }

    public function title(): string
    {
        return 'Jetstream 3: the <x-jet-…> components the app uses, now files of the app';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->packageReachesMajor('laravel/jetstream', 3);
    }

    /** Before the update, while Jetstream 2 (or 1) is installed. */
    public static function setAside(string $projectPath): void
    {
        $package = "{$projectPath}/vendor/laravel/jetstream";
        if (!is_dir("{$package}/resources/views/components") || !str_contains((string) @file_get_contents("{$package}/src/JetstreamServiceProvider.php"), "'jet-'.")) {
            return;
        }
        foreach (['components', 'mail'] as $folder) {
            $files = [];
            foreach (["{$package}/resources/views/{$folder}", "{$projectPath}/resources/views/vendor/jetstream/{$folder}"] as $from) {
                foreach (glob("{$from}/*.blade.php") ?: [] as $file) {
                    $files[basename($file)] = $file;
                }
            }
            @mkdir("{$projectPath}/" . self::ASIDE . "/{$folder}", 0700, true);
            foreach ($files as $name => $file) {
                copy($file, "{$projectPath}/" . self::ASIDE . "/{$folder}/{$name}");
            }
        }
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $aside = "{$projectPath}/" . self::ASIDE;
        $changed = [];
        $pending = [];
        foreach (BladeFiles::in($projectPath) as $relative => $absolute) {
            if (!str_starts_with($relative, 'resources/views/vendor/jetstream/')) {
                $pending[] = (string) file_get_contents($absolute);
            }
        }
        foreach (PhpFiles::in($projectPath, ['app']) as $absolute) {
            $pending[] = (string) file_get_contents($absolute);
        }
        $seen = [];
        while ($pending !== []) {
            preg_match_all('/<x-jet-([a-z0-9-]+)|\bjetstream::components\.([a-z0-9-]+)/', (string) array_pop($pending), $m);
            foreach (array_unique(array_filter([...$m[1], ...$m[2]])) as $name) {
                $to = self::TO . "/jet-{$name}.blade.php";
                if (isset($seen[$name]) || !is_file("{$aside}/components/{$name}.blade.php") || is_file("{$projectPath}/{$to}")) {
                    continue;
                }
                $seen[$name] = true;
                // A component may be made of others (a dialog of a modal): those are needed too.
                $pending[] = $code = (string) file_get_contents("{$aside}/components/{$name}.blade.php");
                @mkdir(dirname("{$projectPath}/{$to}"), 0777, true);
                file_put_contents("{$projectPath}/{$to}", $code);
                $changed[] = $to;
            }
        }
        foreach (BladeFiles::in($projectPath) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            $new = (string) preg_replace('/\bjetstream::components\.(?=[a-z])/', 'components.jet-', $code);
            if ($new !== $code) {
                file_put_contents($absolute, $new);
                $changed[] = $relative;
            }
        }
        $mail = 'resources/views/emails/team-invitation.blade.php';
        if (is_file("{$projectPath}/app/Models/TeamInvitation.php") && is_file("{$aside}/mail/team-invitation.blade.php") && !is_file("{$projectPath}/{$mail}")) {
            @mkdir(dirname("{$projectPath}/{$mail}"), 0777, true);
            copy("{$aside}/mail/team-invitation.blade.php", "{$projectPath}/{$mail}");
            $changed[] = $mail;
        }
        sort($changed);

        return new RuleOutcome(array_values(array_unique($changed)));
    }
}
