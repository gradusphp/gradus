<?php

declare(strict_types=1);

namespace LaravelUpgrader\Baseline;

final class Difference
{
    /** Behavior broke: the upgrade step must not be accepted as is. */
    public const ERROR = 'error';
    /** Behavior changed: a person (or the agent) must confirm it is expected. */
    public const WARNING = 'warning';
    /** Worth knowing, not a regression. */
    public const INFO = 'info';

    /** @param list<string> $diff @param string|null $newBodyHash the (normalized) body that differs, to tell two differences apart when the diff is too large to show */
    public function __construct(
        public readonly string $severity,
        public readonly string $kind,
        public readonly string $subject,
        public readonly string $message,
        public readonly array $diff = [],
        public readonly ?string $newBodyHash = null,
    ) {
    }
}
