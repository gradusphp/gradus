<?php

declare(strict_types=1);

namespace LaravelUpgrader\Agent;

final class OpenCodeAdapter extends CliAgentAdapter
{
    public function id(): string
    {
        return 'opencode';
    }

    public function label(): string
    {
        return 'OpenCode';
    }

    public function authHint(): string
    {
        return 'Install OpenCode and configure a provider with `opencode auth login`: https://opencode.ai';
    }

    protected function binary(): string
    {
        return 'opencode';
    }

    protected function arguments(string $prompt, bool $allowEdits): array
    {
        // OpenCode's built-in "plan" agent cannot edit files; "build" can.
        return ['run', '--agent', $allowEdits ? 'build' : 'plan', $prompt];
    }
}
