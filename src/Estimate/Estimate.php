<?php

declare(strict_types=1);

namespace LaravelUpgrader\Estimate;

final class Estimate
{
    /** @param list<EstimatePhase> $phases */
    public function __construct(public readonly array $phases)
    {
    }

    public function minHours(): float
    {
        return array_sum(array_map(static fn (EstimatePhase $p) => $p->minHours, $this->phases));
    }

    public function maxHours(): float
    {
        return array_sum(array_map(static fn (EstimatePhase $p) => $p->maxHours, $this->phases));
    }
}
