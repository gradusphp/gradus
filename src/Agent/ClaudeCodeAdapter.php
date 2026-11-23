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
        if ($allowEdits && $this->allowedCommands !== []) {
            // The app's tests may run. Beyond them, print mode refuses any command not allowed, except what Claude
            // Code allows on its own (read-only commands like ls or git status, and file writes in the copy under
            // acceptEdits — what the Edit tool can do anyway). The Read denials above also hold for shell reads
            // (checked: `cat .env` is refused). A deny rule on Bash would override this allow, so it is left out.
            foreach ($this->allowedCommands as $command) {
                $allowed[] = 'Bash(' . implode(' ', $command) . ':*)';
            }
        } else {
            $denied[] = 'Bash';
        }

        return [
            '-p', $prompt,
            // JSON, for the tokens used next to the answer.
            '--output-format', 'json',
            // A lean session: the user's MCP servers, plugins, hooks and slash commands (Figma, browsers, memory
            // tools…) are loaded into every turn otherwise and have nothing to do with an upgrade; measured, they
            // more than double the context of each turn. The app's own project settings and CLAUDE.md still apply.
            '--strict-mcp-config',
            '--setting-sources', 'project,local',
            '--disable-slash-commands',
            // Without the user's settings the model they chose would be lost: it is kept (the tool never picks one).
            ...(($model = self::userModel()) !== null ? ['--model', $model] : []),
            // Read-only runs may inspect but not modify; edit runs may change files in the working directory only.
            '--permission-mode', $allowEdits ? 'acceptEdits' : 'plan',
            ...($allowed !== [] ? ['--allowedTools', ...$allowed] : []),
            '--disallowedTools', ...$denied,
        ];
    }

    /** The model the user set for Claude Code (ANTHROPIC_MODEL wins on its own), read from that one setting only. */
    private static function userModel(): ?string
    {
        if (getenv('ANTHROPIC_MODEL') !== false) {
            return null;
        }
        $home = getenv('HOME') ?: '';
        $settings = json_decode((string) @file_get_contents("{$home}/.claude/settings.json"), true);
        $model = is_array($settings) ? ($settings['model'] ?? null) : null;

        return is_string($model) && preg_match('/^[\w.\[\]:-]{1,80}$/', $model) ? $model : null;
    }

    protected function parseOutput(string $stdout): array
    {
        $json = json_decode(trim($stdout), true);
        if (!is_array($json) || !array_key_exists('result', $json)) {
            return [$stdout, null];
        }
        $u = is_array($json['usage'] ?? null) ? $json['usage'] : [];
        $usage = $u === [] ? null : [
            'output' => (int) ($u['output_tokens'] ?? 0),
            'context' => (int) ($u['input_tokens'] ?? 0) + (int) ($u['cache_read_input_tokens'] ?? 0) + (int) ($u['cache_creation_input_tokens'] ?? 0),
            'turns' => (int) ($json['num_turns'] ?? 0),
        ];

        return [(string) $json['result'], $usage];
    }

    /** @internal for tests @return array{string, array{output: int, context: int, turns: int}|null} */
    public function parseOutputFor(string $stdout): array
    {
        return $this->parseOutput($stdout);
    }

    /** @internal for tests */
    public function argumentsFor(string $prompt, bool $allowEdits): array
    {
        return $this->arguments($prompt, $allowEdits);
    }
}
