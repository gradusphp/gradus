<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;

/**
 * Livewire 3 changed the defaults of its configuration: components in App\Livewire (they were in App\Http\Livewire) and
 * the layout components.layouts.app (it was layouts.app). An app that never published config/livewire.php relied on the
 * old ones, and its components are no longer found: it gets the file with those values. Fields bound to a model
 * (wire:model="post.title") need legacy_model_binding, which Livewire 3 keeps for this and turns off by default.
 */
final class LivewireConfigRule implements CodeRule
{
    private const FILE = 'config/livewire.php';

    public function id(): string
    {
        return 'livewire3-config';
    }

    public function title(): string
    {
        return 'Livewire 3: the defaults of Livewire 2 the app relies on, written in config/livewire.php';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->packageReachesMajor('livewire/livewire', 3);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $bindsModels = false;
        foreach (BladeFiles::in($projectPath) as $absolute) {
            if (preg_match('/wire:model(?:\.[\w-]+)*\s*=\s*["\'][a-z]\w*\.\w/i', (string) file_get_contents($absolute))) {
                $bindsModels = true;
                break;
            }
        }
        $file = "{$projectPath}/" . self::FILE;
        $binding = "    // Fields bound to a model's attribute (wire:model=\"post.title\"), as in Livewire 2.\n    'legacy_model_binding' => true,\n";
        if (is_file($file)) {
            $code = (string) file_get_contents($file);
            $new = $bindsModels && !str_contains($code, 'legacy_model_binding') ? (string) preg_replace('/^return\s*\[[ \t]*(?>\r\n|\n|\r)/m', "$0{$binding}\n", $code, 1) : $code;

            return $new !== $code && file_put_contents($file, $new) !== false ? new RuleOutcome([self::FILE]) : new RuleOutcome();
        }
        if (!is_dir("{$projectPath}/app/Http/Livewire") && !$bindsModels) {
            return new RuleOutcome();
        }
        $layout = $step->packageReachesMajor('livewire/livewire', 4) ? 'component_layout' : 'layout';
        file_put_contents($file, "<?php\n\nreturn [\n    // Where Livewire 2 looked for components and for the layout of full-page ones. Everything else is the package's default.\n"
            . "    'class_namespace' => 'App\\\\Http\\\\Livewire',\n    '{$layout}' => 'layouts.app',\n" . ($bindsModels ? "\n{$binding}" : '') . "];\n");

        return new RuleOutcome([self::FILE]);
    }
}
