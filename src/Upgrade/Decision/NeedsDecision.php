<?php

declare(strict_types=1);

namespace LaravelUpgrader\Upgrade\Decision;

use LaravelUpgrader\Upgrade\UpgradeFailed;

/** The run stops for the owner's choices (no answer given, and no terminal to ask in): all the ones known so far. */
final class NeedsDecision extends UpgradeFailed
{
    /** @var list<Decision> */
    public readonly array $decisions;

    public function __construct(Decision ...$decisions)
    {
        $this->decisions = array_values($decisions);
        parent::__construct(self::describeAll($this->decisions));
    }

    /** @param list<Decision> $decisions */
    public static function describeAll(array $decisions): string
    {
        $text = implode("\n\n" . str_repeat('-', 60) . "\n\n", array_map(static fn (Decision $d) => $d->describe(), $decisions));
        if (count($decisions) > 1) {
            $text .= "\n\nAll at once, with the recommended options: laravel-upgrader upgrade --resume "
                . implode(' ', array_map(static fn (Decision $d) => "--decide={$d->id}={$d->recommended}", $decisions));
        }

        return $text;
    }
}
