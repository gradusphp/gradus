<?php

declare(strict_types=1);

namespace LaravelUpgrader\Agent;

final class AgentRegistry
{
    /** @var array<string, AgentAdapter> */
    private array $agents = [];

    /** @param iterable<AgentAdapter> $agents */
    public function __construct(iterable $agents)
    {
        foreach ($agents as $agent) {
            $this->agents[$agent->id()] = $agent;
        }
    }

    public static function default(): self
    {
        return new self([new ClaudeCodeAdapter(), new CodexAdapter(), new GeminiCliAdapter(), new OpenCodeAdapter()]);
    }

    /** @return array<string, AgentAdapter> */
    public function all(): array
    {
        return $this->agents;
    }

    public function get(string $id): AgentAdapter
    {
        return $this->agents[$id]
            ?? throw new \InvalidArgumentException("Unknown agent '{$id}'. Available: " . implode(', ', array_keys($this->agents)));
    }

    /** The agent to use when the user does not choose: the first installed one, in registry order. */
    public function firstInstalled(): ?AgentAdapter
    {
        foreach ($this->agents as $agent) {
            if ($agent->isInstalled()) {
                return $agent;
            }
        }

        return null;
    }
}
