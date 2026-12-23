<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;

/**
 * The two wire:sortable scripts have a release per Livewire major (Livewire's own livewire-sortable: 0.x and 1.0; the one
 * by Nextapps: 0.2 and 0.4). The old ones throw on Livewire 3 as soon as the page opens, and nothing can be dragged. Script tags
 * that name an old release get the one for Livewire 3; for packages installed with npm, the command to run is reported.
 */
final class LivewireSortableRule implements CodeRule
{
    private const NEXTAPPS = '0.4.1';
    private const LIVEWIRE = '1.0.0';

    public function id(): string
    {
        return 'livewire3-sortable';
    }

    public function title(): string
    {
        return 'Livewire 3: the wire:sortable script in its release for Livewire 3';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->packageReachesMajor('livewire/livewire', 3);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = $notes = [];
        foreach (BladeFiles::in($projectPath) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            $new = (string) preg_replace_callback('/<script\b[^>]*>/i', static function (array $tag) use (&$notes, $relative): string {
                $new = (string) preg_replace(
                    ['~(@nextapps-be/livewire-sortablejs@)[v^\~]?0\.[0-2](?:\.\w+)?(?=/)~', '~(gh/livewire/sortable@v?|npm/livewire-sortable@|unpkg\.com/livewire-sortable@)[\^\~]?0(?:\.\w+){0,2}(?=/)~'],
                    ['${1}' . self::NEXTAPPS, '${1}' . self::LIVEWIRE],
                    $tag[0],
                );
                if ($new !== $tag[0] && stripos($tag[0], 'integrity') !== false) {
                    $notes[] = "{$relative}: the wire:sortable script is the one for Livewire 2, and its integrity attribute allows no other: take its release for Livewire 3 (livewire-sortable 1.0, or @nextapps-be/livewire-sortablejs 0.4) with a new integrity value.";

                    return $tag[0];
                }

                return $new;
            }, $code);
            if ($new !== $code) {
                file_put_contents($absolute, $new);
                $changed[] = $relative;
            }
        }
        $package = json_decode((string) @file_get_contents("{$projectPath}/package.json"), true) ?: [];
        $npm = ($package['dependencies'] ?? []) + ($package['devDependencies'] ?? []);
        foreach (['livewire-sortable' => ['/^[v^~]?0\./', '^1.0'], '@nextapps-be/livewire-sortablejs' => ['/^[v^~]?0\.[0-2](?:\.|$)/', '^0.4']] as $name => [$old, $wanted]) {
            if (is_string($npm[$name] ?? null) && preg_match($old, $npm[$name])) {
                $notes[] = "package.json: {$name} {$npm[$name]} is for Livewire 2, and what is dragged with wire:sortable stops working. Run npm install {$name}@{$wanted}, then npm run build.";
            }
        }
        sort($changed);

        return new RuleOutcome($changed, $notes);
    }
}
