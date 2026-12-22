<?php

declare(strict_types=1);

namespace Gradus\Upgrade;

final class ShellResult
{
    /** @param list<string> $command */
    public function __construct(
        public readonly array $command,
        public readonly int $exitCode,
        public readonly string $output,
        public readonly string $errorOutput,
    ) {
    }

    public function ok(): bool
    {
        return $this->exitCode === 0;
    }

    public function commandLine(): string
    {
        return implode(' ', array_map(static fn (string $a) => preg_match('/^[\w.\/:=^@-]+$/', $a) ? $a : escapeshellarg($a), $this->command));
    }

    /** Last lines of both streams, without ANSI colors: enough to explain a failure. */
    public function tail(int $lines = 25): string
    {
        $text = preg_replace('/\e\[[0-9;]*m/', '', trim($this->output . "\n" . $this->errorOutput)) ?? '';
        $all = preg_split('/(?>\r\n|\n|\r)/', $text) ?: [];

        return implode("\n", array_slice($all, -$lines));
    }
}
