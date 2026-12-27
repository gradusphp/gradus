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
use Symfony\Component\HttpClient\HttpClient;

#[AsCommand(name: 'test-user:create', description: 'Create Gradus\'s test user (' . TestUser::EMAIL . ') again, e.g. to compare a finished upgrade with its baseline')]
final class TestUserCreateCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addArgument('path', InputArgument::OPTIONAL, 'Path to the Laravel project (a working copy, never production)', '.')
            ->addOption('url', null, InputOption::VALUE_REQUIRED, 'Base URL of the running copy')
            ->addOption('login-url', null, InputOption::VALUE_REQUIRED, 'Page with the login form, e.g. /login')
            ->addOption('test-user-like', null, InputOption::VALUE_REQUIRED, 'Id of the user to copy (default: the most privileged active users, tried in order)')
            ->addOption('php-binary', null, InputOption::VALUE_REQUIRED, 'PHP binary that runs the app (default: the PHP the working copy runs on now)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        \Gradus\Setup\WorkingCopies::redirect($input, $output);
        $io = new SymfonyStyle($input, $output);
        $path = rtrim((string) (realpath((string) $input->getArgument('path')) ?: $input->getArgument('path')), '/');
        if ($input->getOption('url') === null || $input->getOption('login-url') === null) {
            $io->error('Pass --url (the running copy) and --login-url (the login page), so the new user can be checked by signing in.');

            return self::INVALID;
        }
        if (TestUser::load($path) !== null) {
            $io->error('A test user already exists for this copy (.gradus/test-user.json): remove it first with test-user:remove.');

            return self::FAILURE;
        }
        try {
            // The one the baseline signs in with.
            $login = is_file("{$path}/.gradus/baseline/baseline.json") ? \Gradus\Baseline\Baseline::load("{$path}/.gradus/baseline")->login : null;
            if ($login !== null && TestUser::isOurs($login->username)) {
                TestUser::rememberEmail($path, $login->username);
            }
            $php = \Gradus\Setup\WorkingCopies::phpBinary($path, $input->getOption('php-binary'));
            $http = \Gradus\Baseline\AppDomains::over(HttpClient::create(['headers' => ['User-Agent' => 'gradus/' . Application::VERSION], 'timeout' => 30]), (new \Gradus\Baseline\RouteDiscovery($php))->discover($path));
            $user = (new TestUserManager($path, $php))->create(
                $input->getOption('test-user-like'),
                TestUserManager::signInCheck($http, rtrim((string) $input->getOption('url'), '/'), (string) $input->getOption('login-url')),
                static fn (string $m) => $io->writeln("<comment>›</comment> {$m}"),
            );
        } catch (\RuntimeException $e) {
            $io->error($e->getMessage());

            return self::FAILURE;
        }
        $io->success("Test user {$user->email} ready (copy of user #{$user->templateId}); password in .gradus/test-user.json. Remove it with test-user:remove.");

        return self::SUCCESS;
    }
}
