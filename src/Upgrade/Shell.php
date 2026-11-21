<?php

declare(strict_types=1);

namespace LaravelUpgrader\Upgrade;

use Symfony\Component\Process\Process;

/** Runs external programs with array arguments only (no shell strings). */
final class Shell
{
    /**
     * @param list<string> $command
     * @param array<string, string> $env
     */
    public function run(array $command, string $cwd, int $timeout = 900, array $env = []): ShellResult
    {
        $process = new Process($command, $cwd, $env === [] ? null : $env, null, $timeout);
        $process->run();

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
