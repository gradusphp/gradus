<?php

declare(strict_types=1);

namespace LaravelUpgrader\Agent;

final class AgentResult
{
    public function __construct(
        public readonly string $agent,
        public readonly bool $successful,
        public readonly string $output,
        public readonly string $errorOutput,
        public readonly float $durationSeconds,
    ) {
    }
}
