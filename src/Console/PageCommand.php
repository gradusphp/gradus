<?php

declare(strict_types=1);

namespace Gradus\Console;

use Gradus\Baseline\Baseline;
use Gradus\Baseline\TestUser;
use Gradus\Upgrade\BaselineVerifier;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * One page of the working copy, signed in as the baseline's test user: its status now and before the upgrade, the
 * page's text, and the errors the app logged while answering. Read-only: what the coding agent runs to see a page
 * it is fixing (it never gets the password, nor a browser).
 */
#[AsCommand(name: 'page', description: 'Show one page of the copy as the baseline\'s test user: status now and before the upgrade, its text, the errors it logged (read-only)')]
final class PageCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addArgument('page', InputArgument::REQUIRED, 'The page, as in the baseline: /sales/invoices/31')
            ->addOption('path', null, InputOption::VALUE_REQUIRED, 'The working copy', '.')
            ->addOption('php', null, InputOption::VALUE_REQUIRED, 'PHP binary to serve it with (default: the PHP that runs Gradus)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        \Gradus\Setup\WorkingCopies::redirect($input, $output, 'path', option: true);
        $path = rtrim((string) (realpath((string) $input->getOption('path')) ?: $input->getOption('path')), '/');
        $dir = "{$path}/.gradus/baseline";
        if (!is_file("{$dir}/baseline.json")) {
            $output->writeln('No baseline in this copy: nothing to compare the page with.');

            return self::FAILURE;
        }
        $login = Baseline::load($dir)->login;
        $password = null;
        if ($login !== null) {
            $env = getenv(BaselineCommand::PASSWORD_ENV);
            $user = TestUser::load($path);
            $password = is_string($env) && $env !== '' ? $env : ($user !== null && $user->email === $login->username ? $user->password : null);
        }
        try {
            $page = (new BaselineVerifier($path, $dir, $password))->page((string) ($input->getOption('php') ?? PHP_BINARY), (string) $input->getArgument('page'));
        } catch (\Throwable $e) {
            $output->writeln('The page could not be loaded: ' . $e->getMessage());

            return self::FAILURE;
        }
        $output->writeln("HTTP {$page['status']}" . ($page['location'] !== null ? " → {$page['location']}" : '')
            . ($page['recordedStatus'] !== null ? " (before the upgrade: HTTP {$page['recordedStatus']})" : ' (not in the baseline)'));
        if ($login !== null && $password === null) {
            $output->writeln('Not signed in: the test user is gone.');
        }
        if ($page['logged'] !== []) {
            $output->writeln("\nErrors the app logged for this request:");
            foreach ($page['logged'] as $line) {
                $output->writeln("- {$line}");
            }
        }
        $output->writeln("\nPage text:\n{$page['text']}");

        return $page['status'] >= 500 ? self::FAILURE : self::SUCCESS;
    }
}
