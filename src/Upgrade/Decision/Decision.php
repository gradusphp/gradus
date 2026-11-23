<?php

declare(strict_types=1);

namespace LaravelUpgrader\Upgrade\Decision;

/**
 * A choice the app's owner must make: the facts the tool found, the ways out, and the one it recommends with the
 * criterion that decided it. The tool never picks for the owner; --decide=<id>=<option> (or the interactive prompt)
 * records the answer, and the choice ends up in the commits and the final report.
 *
 * Recommendations follow one order, stated in the report: security first (no unmaintained code that handles user
 * input), then packages maintained by their authors over forks, then fewer changes users can see, then less code.
 */
final class Decision
{
    /** @param list<DecisionOption> $options */
    public function __construct(
        public readonly string $id,
        public readonly string $title,
        public readonly string $problem,
        public readonly array $options,
        public readonly string $recommended,
        public readonly string $why,
    ) {
    }

    public function option(string $id): ?DecisionOption
    {
        foreach ($this->options as $option) {
            if ($option->id === $id) {
                return $option;
            }
        }

        return null;
    }

    /** The decision as text: what a person reads in the terminal or in the report. */
    public function describe(): string
    {
        $lines = ["Decision needed: {$this->title}", '', $this->problem, '', 'Options:'];
        foreach ($this->options as $option) {
            $lines[] = sprintf('  %s %s: %s', $option->id === $this->recommended ? '*' : '-', $option->id, $option->label);
            foreach ($option->consequences as $consequence) {
                $lines[] = "      · {$consequence}";
            }
        }
        $lines[] = '';
        $lines[] = "Recommended: {$this->recommended} — {$this->why}";
        $lines[] = "Choose with: laravel-upgrader upgrade --resume --decide={$this->id}={$this->recommended} (or another option).";

        return implode("\n", $lines);
    }

    /** @param array<string, mixed> $data from toArray() */
    public static function fromArray(array $data): self
    {
        return new self((string) $data['id'], (string) $data['title'], (string) $data['problem'],
            array_map(static fn (array $o) => new DecisionOption((string) $o['id'], (string) $o['label'], $o['consequences'], $o['actions']), $data['options']),
            (string) $data['recommended'], (string) $data['why']);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'problem' => $this->problem,
            'options' => array_map(static fn (DecisionOption $o) => $o->toArray(), $this->options),
            'recommended' => $this->recommended,
            'why' => $this->why,
        ];
    }
}
