<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;

/**
 * Laravel 9 added the @checked, @disabled and @selected Blade directives. A Vue event written with the same shorthand in
 * a Blade template (@selected="onSelect") is now compiled by Blade instead of reaching Vue, and the page breaks. The
 * upgrade guide's fix: escape it as @@selected, which Blade prints as @selected for Vue. Only the event form (followed
 * by =) is touched; @selected($condition) is the directive and stays.
 */
final class BladeVueEventsRule implements CodeRule
{
    public function id(): string
    {
        return 'laravel9-blade-vue-events';
    }

    public function title(): string
    {
        return 'Laravel 9: Vue events named like the new Blade directives (@checked, @disabled, @selected) escaped as @@…';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->reachesLaravel(9);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = [];
        foreach (BladeFiles::in($projectPath) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            $new = (string) preg_replace('/(?<![@\w])@(checked|disabled|selected)(?=\s*=\s*["\'])/', '@@$1', $code);
            if ($new !== $code) {
                file_put_contents($absolute, $new);
                $changed[] = $relative;
            }
        }

        return new RuleOutcome($changed);
    }
}
