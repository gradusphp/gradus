<?php

declare(strict_types=1);

namespace LaravelUpgrader\Console;

use LaravelUpgrader\Agent\AgentRegistry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'agents', description: 'List the AI coding agents found on this machine, optionally sending one a test prompt.')]
final class AgentsCommand extends Command
{
    protected function configure(): void
    {
        $this->addOption('test', null, InputOption::VALUE_REQUIRED, 'Send a one-line test prompt to this agent (uses your own plan or API key)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $registry = AgentRegistry::default();

        $rows = [];
        foreach ($registry->all() as $agent) {
            $installed = $agent->isInstalled();
            $rows[] = [
                $agent->id(),
                $agent->label(),
                $installed ? '<fg=green>' . ($agent->version() ?? 'installed') . '</>' : '<fg=gray>not installed</>',
                $installed ? '' : $agent->authHint(),
            ];
        }
        $io->table(['Id', 'Agent', 'Status', 'How to set up'], $rows);
        $io->writeln('AI usage runs on your own account: the tool never sees or stores your credentials.');

        if ($id = $input->getOption('test')) {
            try {
                $agent = $registry->get((string) $id);
                $io->writeln("\nSending a test prompt to {$agent->label()}…");
                $result = $agent->run('Reply with exactly: OK', sys_get_temp_dir(), allowEdits: false, timeoutSeconds: 120);
            } catch (\InvalidArgumentException | \RuntimeException $e) {
                $io->error($e->getMessage());

                return self::FAILURE;
            }

            if (!$result->successful) {
                $io->error("{$agent->label()} failed:\n" . trim($result->errorOutput ?: $result->output));

                return self::FAILURE;
            }
            $io->success(sprintf('%s answered in %.1fs: %s', $agent->label(), $result->durationSeconds, trim($result->output)));
        }

        return self::SUCCESS;
    }
}
