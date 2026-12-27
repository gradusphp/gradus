<?php

declare(strict_types=1);

namespace Gradus\Console;

use Gradus\Baseline\LoginFailed;
use Gradus\Baseline\TestUser;
use Gradus\Baseline\TestUserManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'test-user:remove', description: 'Remove Gradus\'s test user (' . TestUser::EMAIL . ') and the rows that point to it')]
final class TestUserRemoveCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addArgument('path', InputArgument::OPTIONAL, 'Path to the Laravel project', '.')
            ->addOption('php-binary', null, InputOption::VALUE_REQUIRED, 'PHP binary that runs the app (default: the PHP the working copy runs on now)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        \Gradus\Setup\WorkingCopies::redirect($input, $output);
        $io = new SymfonyStyle($input, $output);
        $path = rtrim((string) (realpath((string) $input->getArgument('path')) ?: $input->getArgument('path')), '/');

        $email = TestUser::emailFor($path);
        try {
            $deleted = (new TestUserManager($path, \Gradus\Setup\WorkingCopies::phpBinary($path, $input->getOption('php-binary'))))->remove();
        } catch (LoginFailed $e) {
            $io->error($e->getMessage());

            return self::FAILURE;
        }
        if ($deleted === []) {
            $io->success("No test user {$email}" . ' in this app\'s database.');

            return self::SUCCESS;
        }
        $io->success("Removed {$email}: " . implode(', ', array_map(static fn ($t, $n) => "{$t} {$n}", array_keys($deleted), $deleted)) . '.');

        return self::SUCCESS;
    }
}
