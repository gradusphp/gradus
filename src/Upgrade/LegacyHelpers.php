<?php

declare(strict_types=1);

namespace Gradus\Upgrade;

use Gradus\Upgrade\Rule\BladeFiles;
use Gradus\Upgrade\Rule\PhpFiles;

/**
 * The array_*() and str_*() helpers Laravel 6 moved to laravel/helpers. An app can call them without requiring the package,
 * because another one brings it (Statamic 4 does, Statamic 5 does not): after the upgrade they are gone.
 */
final class LegacyHelpers
{
    /**
     * @param array<string, mixed> $composerJson
     * @param array<string, string> $locked package => version
     * @return list<string> the helpers the app calls, when laravel/helpers is installed and the app does not require it
     */
    public static function neededBy(string $path, array $composerJson, array $locked): array
    {
        if (!isset($locked['laravel/helpers']) || isset($composerJson['require']['laravel/helpers'])
            || !preg_match_all('/^\s*function (\w+)\s*\(/m', (string) @file_get_contents("{$path}/vendor/laravel/helpers/src/helpers.php"), $m)) {
            return [];
        }
        $pattern = '/(?<![\w\\\\>:$])(?<!function )\\\\?(' . implode('|', $m[1]) . ')\s*\(/';
        $calls = $declared = [];
        foreach (PhpFiles::in($path, ['app', 'routes', 'config', 'database', 'src', 'bootstrap']) as $file) {
            $code = (string) file_get_contents($file);
            if (!preg_match($pattern, $code) && !preg_match('/\bfunction (' . implode('|', $m[1]) . ')\s*\(/', $code)) {
                continue;
            }
            // Comments and strings are not calls.
            $code = implode('', array_map(static fn (array|string $t) => is_array($t) ? (in_array($t[0], [T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true) ? ' ' : $t[1]) : $t, token_get_all($code)));
            preg_match_all($pattern, $code, $c);
            preg_match_all('/^function (\w+)\s*\(|^\s+function (\w+)\s*\(/m', $code, $d);
            $calls = [...$calls, ...$c[1]];
            $declared = [...$declared, ...$d[1], ...$d[2]];
        }
        foreach (BladeFiles::in($path) as $file) {
            preg_match_all($pattern, (string) file_get_contents($file), $c);
            $calls = [...$calls, ...$c[1]];
        }

        return array_values(array_unique(array_diff($calls, $declared)));
    }
}
