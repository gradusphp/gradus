<?php

declare(strict_types=1);

namespace Gradus\Console;

use Gradus\Agent\AgentAdapter;
use Gradus\Agent\AgentRegistry;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** In a terminal, a yes instead of a command to copy: whether the user's AI agent does what rules cannot. */
final class AgentQuestion
{
    private const NOBODY = 'no';

    /**
     * Whether somebody is there to answer. Symfony calls a run without a terminal (a CI job, cron, nohup) interactive too,
     * and answers with the default: nobody would have said yes to the agent. Nor is a question seen in a file.
     */
    public static function canAsk(InputInterface $input): bool
    {
        return $input->isInteractive() && @stream_isatty(STDIN) && @stream_isatty(STDOUT);
    }

    /** @param AgentAdapter|null $used the agent that ran already */
    public static function afterStop(SymfonyStyle $io, ?AgentAdapter $used, ?AgentRegistry $registry = null): ?AgentAdapter
    {
        // It has just stopped without progress: more attempts use more of the plan, so Enter alone does not start them.
        if ($used !== null) {
            return $io->confirm("Give {$used->label()} more attempts, from the progress it made? It uses your own plan or API key", false) ? $used : null;
        }

        return self::ask($io, 'fix this and go on? It works in this copy only, on your own plan or API key, and Gradus verifies every fix', $registry);
    }

    public static function beforeUpgrade(SymfonyStyle $io, ?AgentRegistry $registry = null): ?AgentAdapter
    {
        return self::ask($io, 'fix what rules cannot, when something breaks? It works in this copy only, on your own plan or API key, and Gradus verifies every fix', $registry);
    }

    private static function ask(SymfonyStyle $io, string $what, ?AgentRegistry $registry): ?AgentAdapter
    {
        $installed = array_filter(($registry ?? AgentRegistry::default())->all(), static fn (AgentAdapter $a) => $a->isInstalled());
        if ($installed === []) {
            return null;
        }
        if (count($installed) === 1) {
            $agent = reset($installed);

            return $io->confirm("Let {$agent->label()} {$what}", true) ? $agent : null;
        }
        $answer = $io->choice("Which agent should {$what}", array_map(static fn (AgentAdapter $a) => $a->label(), $installed) + [self::NOBODY => 'None'], (string) array_key_first($installed));

        return $installed[$answer] ?? null;
    }
}
