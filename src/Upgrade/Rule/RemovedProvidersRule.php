<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;

/**
 * A package that leaves in this step, but whose service provider the app still lists in config/app.php (or
 * bootstrap/providers.php): Laravel loads that list first, so no page and no command starts, and what the code really
 * misses cannot be seen. Only providers whose class no installed package and no folder of the app has. Runs after the
 * rules that rename classes.
 */
final class RemovedProvidersRule implements CodeRule
{
    public function id(): string
    {
        return 'removed-providers';
    }

    public function title(): string
    {
        return 'Service providers of packages that left are no longer registered';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->lockedAfter !== [] && array_diff_key($step->lockedBefore, $step->lockedAfter) !== [];
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $autoload = self::autoload($projectPath);
        if ($autoload === null) {
            return new RuleOutcome([], []);
        }
        $changed = [];
        $notes = [];
        foreach (['config/app.php', 'bootstrap/providers.php'] as $file) {
            $code = @file_get_contents("{$projectPath}/{$file}");
            if ($code === false) {
                continue;
            }
            $gone = [];
            $new = preg_replace_callback('/^[ \t]*\\\\?((?:\w+\\\\)+\w*Provider)::class[ \t]*,?[ \t]*(?:\/\/[^\n]*)?(?>\r\n|\n|\r)/m', static function (array $m) use ($autoload, &$gone): string {
                if (str_starts_with($m[1], 'Illuminate\\') || self::exists($m[1], $autoload)) {
                    return $m[0];
                }
                $gone[] = $m[1];

                return '';
            }, $code) ?? $code;
            if ($gone === []) {
                continue;
            }
            file_put_contents("{$projectPath}/{$file}", $new);
            $changed[] = $file;
            $notes[] = "{$file}: " . implode(', ', $gone) . ' removed from the providers, as the package is no longer installed. The code that used it still has to change.';
        }

        return new RuleOutcome($changed, $notes);
    }

    /** @return array{prefixes: array<string, list<string>>, classes: array<string, string>}|null what Composer's class loader knows */
    private static function autoload(string $path): ?array
    {
        $read = static function (string $file) use ($path): ?array {
            $file = "{$path}/vendor/composer/{$file}";

            return is_file($file) ? (static fn () => require $file)() : null;
        };
        $psr4 = $read('autoload_psr4.php');
        if ($psr4 === null) {
            return null;
        }

        return ['prefixes' => $psr4 + ['' => []], 'classes' => ($read('autoload_classmap.php') ?? []) + ['psr0' => array_merge(...array_values($read('autoload_namespaces.php') ?? []) ?: [[]])]];
    }

    /** @param array{prefixes: array<string, list<string>>, classes: array<string, mixed>} $autoload */
    private static function exists(string $class, array $autoload): bool
    {
        if (isset($autoload['classes'][$class])) {
            return true;
        }
        $file = str_replace('\\', '/', $class) . '.php';
        foreach ($autoload['prefixes'] as $prefix => $dirs) {
            if ($prefix !== '' && !str_starts_with($class, $prefix)) {
                continue;
            }
            foreach ($dirs as $dir) {
                if (is_file($dir . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php')) {
                    return true;
                }
            }
        }
        foreach ($autoload['classes']['psr0'] as $dir) {
            if (is_file("{$dir}/{$file}")) {
                return true;
            }
        }

        return false;
    }
}
