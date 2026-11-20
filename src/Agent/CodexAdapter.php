<?php

declare(strict_types=1);

namespace LaravelUpgrader\Agent;

final class CodexAdapter extends CliAgentAdapter
{
    public function id(): string
    {
        return 'codex';
    }

    public function label(): string
    {
        return 'Codex (OpenAI)';
    }

    public function authHint(): string
    {
        return 'Install the Codex CLI and sign in with a ChatGPT plan or an OpenAI API key: https://github.com/openai/codex';
    }

    protected function binary(): string
    {
        return 'codex';
    }

    protected function arguments(string $prompt, bool $allowEdits): array
    {
        return ['exec', '--sandbox', $allowEdits ? 'workspace-write' : 'read-only', $prompt];
    }
}
