<?php

declare(strict_types=1);

namespace LaravelUpgrader\Estimate;

final class EstimatePhase
{
    public readonly float $minHours;
    public readonly float $maxHours;

    /** @param array<string, string|int> $params Values for the phase's translated label. */
    public function __construct(
        public readonly string $key,
        public readonly array $params,
        float|int $minHours,
        float|int $maxHours,
    ) {
        // Half-hour granularity: finer precision would be false precision.
        $this->minHours = round($minHours * 2) / 2;
        $this->maxHours = round($maxHours * 2) / 2;
    }
}
