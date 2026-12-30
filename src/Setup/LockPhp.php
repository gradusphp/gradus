<?php

declare(strict_types=1);

namespace Gradus\Setup;

use Composer\Semver\Semver;

/** The PHP versions a composer.lock installs on: what to pass as --php when the one given is not among them. */
final class LockPhp
{
    private const MINORS = ['7.2', '7.3', '7.4', '8.0', '8.1', '8.2', '8.3', '8.4', '8.5', '8.6'];

    /** @return list<string>|null null without a readable lock */
    public static function accepted(string $projectPath): ?array
    {
        $lock = json_decode((string) @file_get_contents("{$projectPath}/composer.lock"), true);
        if (!is_array($lock) || !isset($lock['packages'])) {
            return null;
        }
        $constraints = [];
        foreach ([...$lock['packages'], ...($lock['packages-dev'] ?? []), ['require' => $lock['platform'] ?? []]] as $package) {
            if (isset($package['require']['php'])) {
                $constraints[(string) $package['require']['php']] = true;
            }
        }

        return array_values(array_filter(self::MINORS, static function (string $minor) use ($constraints): bool {
            foreach (array_keys($constraints) as $constraint) {
                try {
                    // The newest patch: "^8.0.2" means 8.0 works, on an up to date server.
                    if (!Semver::satisfies("{$minor}.99", (string) $constraint)) {
                        return false;
                    }
                } catch (\UnexpectedValueException) {
                    // Not a constraint Composer would read either: says nothing.
                }
            }

            return true;
        }));
    }

    /** What to say when composer install failed on $php because of PHP or its extensions; null when neither is why. */
    public static function hint(string $projectPath, string $php, string $output = ''): ?string
    {
        if (preg_match_all('/requires (?:PHP extension )?ext-([\w-]+)/', $output, $m)) {
            $missing = array_values(array_unique($m[1]));

            return "PHP {$php} lacks " . (count($missing) === 1 ? 'an extension' : 'extensions') . ' the app needs: ' . implode(', ', $missing) . '. Install ' . (count($missing) === 1 ? 'it' : 'them') . ' (gradus php:install), then run init again.';
        }
        $accepted = self::accepted($projectPath);
        if ($accepted === null || in_array($php, $accepted, true)) {
            return null;
        }

        return $accepted === []
            ? "No single PHP version satisfies every package of this composer.lock: install it on the server's PHP first."
            : "This composer.lock does not install on PHP {$php}, only on PHP " . implode(', ', $accepted) . ': pass the one production runs, e.g. --php=' . end($accepted) . '.';
    }
}
