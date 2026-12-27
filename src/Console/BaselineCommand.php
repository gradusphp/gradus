<?php

declare(strict_types=1);

namespace Gradus\Console;

use Gradus\Baseline\BaselineRecorder;
use Gradus\Baseline\FormLogin;
use Gradus\Baseline\LoginConfig;
use Gradus\Baseline\ResponseNormalizer;
use Gradus\Baseline\TestUser;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Options shared by baseline:record and baseline:compare. */
abstract class BaselineCommand extends Command
{
    public const PASSWORD_ENV = 'GRADUS_LOGIN_PASSWORD';

    /** The password used to sign in during this run (kept in memory only, for re-checks). */
    protected ?string $sessionPassword = null;

    /** Run on the real project, the baseline commands work on its copy (see WorkingCopies). */
    protected function initialize(InputInterface $input, OutputInterface $output): void
    {
        \Gradus\Setup\WorkingCopies::redirect($input, $output);
    }

    protected function configure(): void
    {
        $this
            ->addArgument('path', InputArgument::OPTIONAL, 'Path to the Laravel project (the working copy being upgraded)', '.')
            ->addOption('url', null, InputOption::VALUE_REQUIRED, 'Base URL of a running local or staging instance (never production)')
            ->addOption('dir', null, InputOption::VALUE_REQUIRED, 'Where the baseline is stored. Default: <path>/.gradus/baseline')
            ->addOption('php-binary', null, InputOption::VALUE_REQUIRED, 'PHP binary used to run artisan (default: the PHP the working copy runs on now)')
            ->addOption('param', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Value for a required route parameter: --param=id=1')
            ->addOption('header', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Extra request header: --header="Name: value"')
            ->addOption('exclude', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Extra regex of route URIs to skip')
            ->addOption('no-default-excludes', null, InputOption::VALUE_NONE, 'Do not skip logout/delete/debug routes by default')
            ->addOption('login-url', null, InputOption::VALUE_REQUIRED, 'Page with the login form, e.g. /login or /admin. Enables signing in before recording')
            ->addOption('login-user', null, InputOption::VALUE_REQUIRED, 'Username or email of a TEST user. The password is asked (hidden) or read from $' . self::PASSWORD_ENV)
            ->addOption('login-user-field', null, InputOption::VALUE_REQUIRED, 'Name of the username field, if it cannot be guessed')
            ->addOption('login-password-field', null, InputOption::VALUE_REQUIRED, 'Name of the password field, if it cannot be guessed');
    }

    protected function baselineDir(InputInterface $input): string
    {
        $path = rtrim(realpath((string) $input->getArgument('path')) ?: (string) $input->getArgument('path'), '/');

        return (string) ($input->getOption('dir') ?? "{$path}/.gradus/baseline");
    }

    /** @var list<\Gradus\Baseline\Route> the app's routes: which pages answer on a domain of their own */
    protected array $routes = [];

    protected function http(): HttpClientInterface
    {
        return \Gradus\Baseline\AppDomains::over(HttpClient::create(['timeout' => 30, 'headers' => ['User-Agent' => 'gradus/' . Application::VERSION]]), $this->routes);
    }

    /** Login settings from the command line, else the ones saved with the baseline. */
    protected function loginConfig(InputInterface $input, ?LoginConfig $saved = null): ?LoginConfig
    {
        $url = $input->getOption('login-url');
        $user = $input->getOption('login-user');
        if ($url === null && $user === null) {
            return $saved;
        }
        if ($url === null || $user === null) {
            throw new \InvalidArgumentException('Signing in needs both --login-url and --login-user.');
        }

        return new LoginConfig((string) $url, (string) $user, $input->getOption('login-user-field'), $input->getOption('login-password-field'));
    }

    protected function directLogin(InputInterface $input): \Gradus\Baseline\DirectLogin
    {
        $path = rtrim(realpath((string) $input->getArgument('path')) ?: (string) $input->getArgument('path'), '/');

        return new \Gradus\Baseline\DirectLogin($path, \Gradus\Setup\WorkingCopies::phpBinary($path, $input->getOption('php-binary')));
    }

    /** @return array<string, string> Headers carrying the authenticated session (empty without login). */
    protected function authenticate(?LoginConfig $login, string $baseUrl, InputInterface $input, SymfonyStyle $io): array
    {
        if ($login === null) {
            return [];
        }

        $password = getenv(self::PASSWORD_ENV);
        // Gradus's own test user: its password is stored with the baseline, nobody has to type it.
        $testUser = TestUser::load(rtrim(realpath((string) $input->getArgument('path')) ?: (string) $input->getArgument('path'), '/'));
        if ($testUser !== null && $login->username === $testUser->email) {
            $password = $testUser->password;
        }
        if ($password === false || $password === '') {
            if (!$input->isInteractive()) {
                throw new \InvalidArgumentException('Password for ' . $login->username . ' not provided: set $' . self::PASSWORD_ENV . ' when running non-interactively.');
            }
            $password = (string) $io->askHidden("Password for test user '{$login->username}' (not saved)");
        }

        $session = (new FormLogin($this->http(), $this->directLogin($input)))->session($baseUrl, $login, $password);
        $this->sessionPassword = $password;
        // stderr: keeps stdout clean for --json consumers.
        $io->getErrorStyle()->writeln("<fg=green>✓</> Signed in as <options=bold>{$login->username}</> via {$login->loginPath}");

        return $session;
    }

    /** @param array<string, string> $sessionHeaders */
    protected function recorder(InputInterface $input, array $sessionHeaders = []): BaselineRecorder
    {
        $parameters = [];
        foreach ((array) $input->getOption('param') as $pair) {
            [$name, $value] = array_pad(explode('=', (string) $pair, 2), 2, null);
            if ($value === null || $name === '') {
                throw new \InvalidArgumentException("--param expects name=value, got '{$pair}'");
            }
            $parameters[$name] = $value;
        }

        $headers = [];
        foreach ((array) $input->getOption('header') as $header) {
            [$name, $value] = array_pad(explode(':', (string) $header, 2), 2, null);
            if ($value === null) {
                throw new \InvalidArgumentException("--header expects 'Name: value', got '{$header}'");
            }
            $headers[trim($name)] = trim($value);
        }

        $excludes = $input->getOption('no-default-excludes') ? [] : BaselineRecorder::DEFAULT_EXCLUDES;
        foreach ((array) $input->getOption('exclude') as $regex) {
            $pattern = '#' . str_replace('#', '\#', (string) $regex) . '#';
            if (@preg_match($pattern, '') === false) {
                throw new \InvalidArgumentException("Invalid --exclude regex: {$regex}");
            }
            $excludes[] = $pattern;
        }

        return new BaselineRecorder($this->http(), new ResponseNormalizer(), $excludes, $parameters, $sessionHeaders + $headers);
    }
}
