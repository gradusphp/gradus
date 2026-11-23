<?php

declare(strict_types=1);

namespace LaravelUpgrader\Agent;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Base for agents driven through their own CLI in non-interactive mode.
 * Arguments are passed as an array, never through a shell, so prompt text
 * cannot be interpreted as shell syntax.
 */
abstract class CliAgentAdapter implements AgentAdapter
{
    private ?string $resolvedBinary = null;

    abstract protected function binary(): string;

    /** @return list<string> Arguments after the binary. */
    abstract protected function arguments(string $prompt, bool $allowEdits): array;

    /** @var list<string>|null the one command the agent may run, when its CLI can be limited to it */
    protected ?array $testCommand = null;

    /** Agents whose CLI can allow one command and deny every other shell use override this. */
    protected function canLimitShell(): bool
    {
        return false;
    }

    public function allowTestCommand(array $command): bool
    {
        if (!$this->canLimitShell()) {
            return false;
        }
        $this->testCommand = $command;

        return true;
    }

    public function isInstalled(): bool
    {
        return $this->binaryPath() !== null;
    }

    public function version(): ?string
    {
        $binary = $this->binaryPath();
        if ($binary === null) {
            return null;
        }

        $process = new Process([$binary, '--version'], timeout: 20);
        $process->run();

        return $process->isSuccessful() ? trim(strtok($process->getOutput(), "\n") ?: '') : null;
    }

    public function run(string $prompt, string $workingDirectory, bool $allowEdits = false, int $timeoutSeconds = 900): AgentResult
    {
        $binary = $this->binaryPath() ?? throw new \RuntimeException("{$this->label()} is not installed. {$this->authHint()}");

        $process = new Process([$binary, ...$this->arguments($prompt, $allowEdits)], $workingDirectory, timeout: $timeoutSeconds);
        $start = microtime(true);
        $process->run();

        return new AgentResult(
            agent: $this->id(),
            successful: $process->isSuccessful(),
            output: $process->getOutput(),
            errorOutput: $process->getErrorOutput(),
            durationSeconds: microtime(true) - $start,
        );
    }

    private function binaryPath(): ?string
    {
        return $this->resolvedBinary ??= (new ExecutableFinder())->find($this->binary());
    }
}
