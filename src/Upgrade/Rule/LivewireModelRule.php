<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;

/**
 * Livewire 3 turned the default of wire:model around: in 2 a plain wire:model told the server at every change, in 3 it
 * waits for the next action, and nothing fails: a search field just stops searching. The official equivalents:
 * wire:model → wire:model.live, wire:model.debounce.500ms → wire:model.live.debounce.500ms, wire:model.defer → wire:model,
 * @entangle('x') → @entangle('x').live, @entangle('x').defer → @entangle('x'). wire:model.lazy still means the same.
 * In the same views, {!! Livewire::styles() !!} and {!! Livewire::scripts() !!}, gone in 3, become their directives.
 */
final class LivewireModelRule implements CodeRule
{
    public function id(): string
    {
        return 'livewire3-model-live';
    }

    public function title(): string
    {
        return 'Livewire 3: wire:model and @entangle keep updating as before (.live added, .defer dropped); Livewire::styles() and scripts() → their directives';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->packageReachesMajor('livewire/livewire', 3);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = [];
        foreach (BladeFiles::in($projectPath) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (!str_contains($code, 'wire:model') && !str_contains($code, 'entangle(') && !preg_match('/Livewire::(?:styles|scripts)\(/', $code)) {
                continue;
            }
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
        $code = (string) preg_replace_callback('/\{(?:!!|\{)\s*\\\\?(?:Livewire\\\\)?Livewire::(styles|scripts)(\((?:[^()]|\([^()]*\))*\))\s*;?\s*(?:!!|\})\}/',
            static fn (array $m): string => '@livewire' . ucfirst($m[1]) . (trim($m[2], "() \n") === '' ? '' : $m[2]), $code);
        $code = (string) preg_replace_callback('/(?<![\w:.-])wire:model((?:\.[\w-]+)*)(?=\s*=)/', static function (array $m): string {
            $modifiers = array_values(array_filter(explode('.', $m[1]), static fn (string $x) => $x !== ''));
            if (array_intersect($modifiers, ['live', 'lazy', 'blur', 'change']) !== []) {
                return $m[0];
            }
            $kept = array_values(array_diff($modifiers, ['defer']));
            if ($kept === $modifiers) {
                array_unshift($kept, 'live');
            }

            return 'wire:model' . ($kept === [] ? '' : '.' . implode('.', $kept));
        }, $code);

        // With a component's own attribute ($attributes->wire('model')) the modifier comes from where it is used.
        return (string) preg_replace_callback('/(@entangle|\$wire\.entangle|@this\.entangle)(\((?:[^()]|\([^()]*\))*\))(\.defer|\.live)?/', static fn (array $m): string => match (true) {
            ($m[3] ?? '') === '.defer' => $m[1] . $m[2],
            ($m[3] ?? '') === '.live' || str_contains($m[2], '->wire(') => $m[0],
            default => $m[0] . '.live',
        }, $code);
    }
}
