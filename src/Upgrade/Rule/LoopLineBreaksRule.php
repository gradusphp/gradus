<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;

/**
 * Laravel 10 wants a space on both sides of "as" in @foreach and @forelse: with a line break there, as formatters
 * leave in long loops, the page fails with "Malformed @foreach statement".
 */
final class LoopLineBreaksRule implements CodeRule
{
    public function id(): string
    {
        return 'laravel10-loop-line-breaks';
    }

    public function title(): string
    {
        return 'Laravel 10: no line break around "as" in @foreach and @forelse';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->reachesLaravel(10);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = [];
        foreach (BladeFiles::in($projectPath) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            $new = self::convert($code);
            if ($new !== $code) {
                file_put_contents($absolute, $new);
                $changed[] = $relative;
            }
        }

        return new RuleOutcome($changed);
    }

    public static function convert(string $code): string
    {
        return (string) preg_replace_callback('/@(?:foreach|forelse)\s*(\((?:[^()]++|(?1))*\))/', static fn (array $m): string => (string) preg_replace(
            ['/(?<=\S)\s*[\r\n]\s*as(?=\s+(?:\$|\[))/', '/(?<=\sas)\s*[\r\n]\s*(?=\$|\[)/'],
            [' as', ' '],
            $m[0],
        ), $code);
    }
}
