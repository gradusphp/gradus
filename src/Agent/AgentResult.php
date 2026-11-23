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
        /** @var array{output: int, context: int, turns: int}|null tokens the agent reports for the run (null: it reports none) */
        public readonly ?array $usage = null,
    ) {
    }
}
