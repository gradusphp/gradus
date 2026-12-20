<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;

/**
 * Carbon 3 (Laravel 12) removed formatLocalized(), which wrote dates with PHP's strftime() in the language set with
 * setlocale(): "Method formatLocalized does not exist", on the pages that print a date in words. The same format,
 * written the way Carbon reads it: translatedFormat('l d F Y') where the app calls setlocale() (it follows the app's
 * own language), format('l d F Y') where it never does, because strftime() then always wrote in English.
 */
final class CarbonFormatLocalizedRule implements CodeRule
{
    /** strftime() => date(). %c, %x and %X are whatever the server's language says: left alone, and listed. */
    private const FORMATS = [
        'a' => 'D', 'A' => 'l', 'd' => 'd', 'e' => 'j', 'u' => 'N', 'w' => 'w', 'V' => 'W', 'b' => 'M', 'h' => 'M', 'B' => 'F', 'm' => 'm', 'G' => 'o',
        'y' => 'y', 'Y' => 'Y', 'H' => 'H', 'k' => 'G', 'I' => 'h', 'l' => 'g', 'M' => 'i', 'p' => 'A', 'P' => 'a', 'r' => 'h:i:s A', 'R' => 'H:i', 'S' => 's',
        'T' => 'H:i:s', 'D' => 'm/d/y', 'F' => 'Y-m-d', 's' => 'U', 'z' => 'O', 'Z' => 'T', '%' => '%',
    ];

    public function id(): string
    {
        return 'carbon3-format-localized';
    }

    public function title(): string
    {
        return 'Carbon 3: formatLocalized(\'%d %B\') → translatedFormat(\'d F\') (format() where no language was set)';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->reachesLaravel(12) || $step->packageReachesMajor('nesbot/carbon', 3);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $found = [];
        $localized = false;
        foreach (PhpFiles::in($projectPath, ['app', 'bootstrap', 'config', 'database', 'public', 'resources', 'routes', 'src', 'tests']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            $localized = $localized || preg_match('/(?<![\w>:$])\\\\?setlocale\s*\(\s*\\\\?(?:LC_TIME|LC_ALL)/', $code);
            if (str_contains($code, 'formatLocalized')) {
                $found[$relative] = $absolute;
            }
        }
        $method = $localized ? 'translatedFormat' : 'format';
        $changed = [];
        $notes = [];
        foreach ($found as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            $new = (string) preg_replace_callback('/((?:\?->|->))formatLocalized(\s*\(\s*)(?:\'([^\'\\\\]*)\'|"([^"\\\\$]*)")(\s*\))/', static function (array $m) use ($method): string {
                $format = self::convert($m[3] !== '' ? $m[3] : $m[4]);

                return $format === null ? $m[0] : "{$m[1]}{$method}{$m[2]}'{$format}'{$m[5]}";
            }, $code);
            if (str_contains($new, 'formatLocalized(')) {
                $notes[] = "{$relative}: formatLocalized() is gone in Carbon 3, and a format here cannot be read: write it with translatedFormat() or isoFormat().";
            }
            if ($new !== $code) {
                file_put_contents($absolute, $new);
                $changed[] = $relative;
            }
        }
        if ($changed !== [] && $localized) {
            $notes[] = 'Dates in words now follow the app\'s language (app()->getLocale()), not the one given to setlocale(): check that they are the same in ' . implode(', ', array_slice($changed, 0, 5)) . '.';
        }

        return new RuleOutcome($changed, $notes);
    }

    /** "%A %d de %B" → "l d \d\e F"; null for a format that has no equivalent. */
    private static function convert(string $format): ?string
    {
        $written = '';
        for ($i = 0, $length = strlen($format); $i < $length; $i++) {
            if ($format[$i] !== '%') {
                $written .= ctype_alpha($format[$i]) ? '\\' . $format[$i] : $format[$i];
                continue;
            }
            $letter = $format[++$i] ?? '';
            if (!isset(self::FORMATS[$letter])) {
                return null;
            }
            $written .= self::FORMATS[$letter];
        }

        return $written;
    }
}
