<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;

/**
 * route('orders.view', '') gave the address up to the parameter, for a script to add the id: `{{ route('orders.view',
 * '') }}/${id}`. Laravel 12 takes '' for a parameter that is missing and the page fails. The same address comes from a
 * value that is then taken out of it.
 */
final class EmptyRouteParameterRule implements CodeRule
{
    private const CALL = '/(?<![\w>:$\\\\.])route\(\s*(\'[^\'\\\\]+\'|"[^"$\\\\]+")\s*,\s*(\[\s*)?((?:\'\w+\'|"\w+")\s*=>\s*)?(?:\'\'|"")\s*(?(2)\])\s*\)/';

    public function id(): string
    {
        return 'laravel12-empty-route-parameter';
    }

    public function title(): string
    {
        return 'Laravel 12: route() with an empty parameter gives the same address as before';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->reachesLaravel(12);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = [];
        foreach ([...iterator_to_array(PhpFiles::in($projectPath, ['app', 'routes'])), ...iterator_to_array(BladeFiles::in($projectPath))] as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            $new = self::convert($code, str_ends_with($relative, '.blade.php'));
            if ($new !== $code) {
                file_put_contents($absolute, $new);
                $changed[] = $relative;
            }
        }

        return new RuleOutcome($changed);
    }

    public static function convert(string $code, bool $blade): string
    {
        $php = static fn (string $part): string => (string) preg_replace_callback(self::CALL, static function (array $m): string {
            $key = $m[3] ?? '';

            return "rtrim(str_replace('_none_', '', route({$m[1]}, " . ($key !== '' ? "[{$key}'_none_']" : "'_none_'") . ")), '/')";
        }, $part);

        // In a template, what is PHP: route() in a script is Ziggy's.
        return $blade
            ? (string) preg_replace_callback('/\{\{(?!--).*?\}\}|\{!!.*?!!\}|@php\b(?!\s*\().*?@endphp/s', static fn (array $m): string => $php($m[0]), $code)
            : $php($code);
    }
}
