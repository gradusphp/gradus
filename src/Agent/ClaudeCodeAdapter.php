<?php

declare(strict_types=1);

namespace LaravelUpgrader\Agent;

final class ClaudeCodeAdapter extends CliAgentAdapter
{
    public function id(): string
    {
        return 'claude';
    }

    public function label(): string
    {
        return 'Claude Code';
    }

    public function authHint(): string
    {
        return 'Install Claude Code and sign in with a Claude Pro/Max plan or an Anthropic API key: https://claude.com/claude-code';
    }

    protected function binary(): string
    {
        return 'claude';
    }

    protected function arguments(string $prompt, bool $allowEdits): array
    {
        return [
            '-p', $prompt,
            '--output-format', 'text',
            // Read-only runs may inspect but not modify; edit runs may change files in the working directory only.
            '--permission-mode', $allowEdits ? 'acceptEdits' : 'plan',
            // Secrets stay local: the app's .env and the tool's own folder (test user password, recorded pages).
            '--disallowedTools', 'Read(./.env*)', 'Read(./.laravel-upgrader/**)', 'Edit(./.laravel-upgrader/**)', 'Bash',
        ];
    }
}
