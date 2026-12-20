<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;

/**
 * What a newer Jetstream asks of the views an older one installed into the app:
 * - Jetstream 2 renamed the navigation-dropdown Livewire component to navigation-menu ("Unable to find component:
 *   [navigation-dropdown]"): the view file and the @livewire() that renders it follow, as its upgrade guide says.
 * - Its service provider names Fortify's pages (view('auth.confirm-password')) that an app installed with an older one
 *   does not have ("View [auth.confirm-password] not found"): copied from the same version's stubs, for the app's stack.
 */
final class JetstreamViewsRule implements CodeRule
{
    public function id(): string
    {
        return 'jetstream-views';
    }

    public function title(): string
    {
        return 'Jetstream: navigation-dropdown → navigation-menu (Jetstream 2), and the auth pages it now names, from its stubs';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->packageReachesMajor('laravel/jetstream', 2) || $step->packageReachesMajor('laravel/jetstream', 3)
            || $step->packageReachesMajor('laravel/jetstream', 4) || $step->packageReachesMajor('laravel/jetstream', 5);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = [];
        $views = "{$projectPath}/resources/views";
        if (is_file("{$views}/navigation-dropdown.blade.php") && !is_file("{$views}/navigation-menu.blade.php")) {
            rename("{$views}/navigation-dropdown.blade.php", "{$views}/navigation-menu.blade.php");
            $changed[] = 'resources/views/navigation-menu.blade.php';
            foreach (BladeFiles::in($projectPath) as $relative => $absolute) {
                $code = (string) file_get_contents($absolute);
                $new = (string) preg_replace('/(@livewire\(\s*[\'"]|<livewire:)navigation-dropdown\b/', '$1navigation-menu', $code);
                if ($new !== $code) {
                    file_put_contents($absolute, $new);
                    $changed[] = $relative;
                }
            }
        }
        $package = "{$projectPath}/vendor/laravel/jetstream";
        $config = (string) @file_get_contents("{$projectPath}/config/jetstream.php");
        $stack = preg_match("/'stack'\s*=>\s*'(livewire|inertia)'/", $config, $m) ? $m[1] : 'livewire';
        preg_match_all("/view\('(auth\.[\w.-]+)'/", (string) @file_get_contents("{$package}/src/JetstreamServiceProvider.php"), $named);
        foreach (array_unique($named[1]) as $view) {
            $relative = 'resources/views/' . str_replace('.', '/', $view) . '.blade.php';
            $stub = "{$package}/stubs/{$stack}/{$relative}";
            if (!is_file("{$projectPath}/{$relative}") && is_file($stub)) {
                @mkdir(dirname("{$projectPath}/{$relative}"), 0755, true);
                copy($stub, "{$projectPath}/{$relative}");
                $changed[] = $relative;
            }
        }

        return new RuleOutcome(array_values(array_unique($changed)), $changed === [] ? [] : ['Jetstream\'s views that were missing or renamed came from its own stubs: check that they match the look of the app\'s others.']);
    }
}
