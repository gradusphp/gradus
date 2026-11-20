<?php

declare(strict_types=1);

namespace LaravelUpgrader\Agent;

final class GeminiCliAdapter extends CliAgentAdapter
{
    public function id(): string
    {
        return 'gemini';
    }

    public function label(): string
    {
        return 'Gemini CLI (Google)';
    }

    public function authHint(): string
    {
        return 'Install the Gemini CLI and sign in with a Google account, a Gemini API key or Vertex AI: https://github.com/google-gemini/gemini-cli';
    }

    protected function binary(): string
    {
        return 'gemini';
    }

    protected function arguments(string $prompt, bool $allowEdits): array
    {
        // auto_edit approves file edits only; shell commands still need approval, which non-interactive mode refuses.
        return ['-p', $prompt, '--approval-mode', $allowEdits ? 'auto_edit' : 'default'];
    }
}
