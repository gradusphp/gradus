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

    protected function canLimitShell(): bool
    {
        return true;
    }

    protected function arguments(string $prompt, bool $allowEdits): array
    {
        // Secrets stay local: the app's .env and the tool's own folder (test user password, recorded pages).
        $denied = ['Read(./.env*)', 'Read(./.laravel-upgrader/**)', 'Edit(./.laravel-upgrader/**)'];
        $allowed = [];
        if ($allowEdits && $this->testCommand !== null) {
            // The app's tests may run. Beyond them, print mode refuses any command not allowed, except what Claude
            // Code allows on its own (read-only commands like ls or git status, and file writes in the copy under
            // acceptEdits — what the Edit tool can do anyway). The Read denials above also hold for shell reads
            // (checked: `cat .env` is refused). A deny rule on Bash would override this allow, so it is left out.
            $allowed[] = 'Bash(' . implode(' ', $this->testCommand) . ':*)';
        } else {
            $denied[] = 'Bash';
        }

        return [
            '-p', $prompt,
            '--output-format', 'text',
            // Read-only runs may inspect but not modify; edit runs may change files in the working directory only.
            '--permission-mode', $allowEdits ? 'acceptEdits' : 'plan',
            ...($allowed !== [] ? ['--allowedTools', ...$allowed] : []),
            '--disallowedTools', ...$denied,
        ];
    }

    /** @internal for tests */
    public function argumentsFor(string $prompt, bool $allowEdits): array
    {
        return $this->arguments($prompt, $allowEdits);
    }
}
