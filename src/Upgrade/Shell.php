<?php

declare(strict_types=1);

namespace Lockstep\Upgrade;

use Symfony\Component\Process\Process;

/** Runs external programs with array arguments only (no shell strings). */
final class Shell
{
    /**
     * @param list<string> $command
     * @param array<string, string> $env
     * @param string|null $label what the spinner says while it runs (derived from the command when null)
     */
    public function run(array $command, string $cwd, int $timeout = 900, array $env = [], ?string $label = null): ShellResult
    {
        $process = new Process($command, $cwd, $env === [] ? null : $env, null, $timeout);
        \Lockstep\Console\Activity::run($process, $label);

        return new ShellResult($command, $process->getExitCode() ?? 1, $process->getOutput(), $process->getErrorOutput());
    }

    /**
     * @param list<string> $command
     */
    public function mustRun(array $command, string $cwd, int $timeout = 900): ShellResult
    {
        $result = $this->run($command, $cwd, $timeout);
        if (!$result->ok()) {
            throw new UpgradeFailed("Command failed: {$result->commandLine()}\n" . $result->tail());
        }

        return $result;
    }
}
