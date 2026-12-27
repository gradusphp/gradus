<?php

declare(strict_types=1);

namespace Gradus\Console;

use Gradus\Baseline\FormLogin;
use Gradus\Baseline\LoginConfig;
use Gradus\Baseline\TestUser;
use Gradus\Baseline\TestUserManager;
use Symfony\Component\Console\Input\InputOption;
use Gradus\Baseline\RouteDiscovery;
use Gradus\Baseline\Snapshot;
use Gradus\Project\ProjectInspector;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'baseline:record', description: 'Record how the app behaves today (routes and GET responses), to compare after each upgrade step.')]
final class BaselineRecordCommand extends BaselineCommand
{
    /** @var (\Closure(): void)|null set by init, which runs the app's server itself */
    public ?\Closure $restartServer = null;

    /**
     * The GET route that ended the session while recording: for each page recorded before a redirect to the login
     * page, sign in again, visit it, and check whether the session survived. Run on the same copy, so a page with
     * side effects is visited one more time.
     */
    private function sessionKiller(\Gradus\Baseline\Baseline $baseline, \Gradus\Baseline\LoginConfig $login, string $url, InputInterface $input): ?string
    {
        $password = $this->sessionPassword;
        if ($password === null || $password === '') {
            return null;
        }
        $http = $this->http();
        $loginPath = '/' . ltrim($login->loginPath, '/');
        $isLoginRedirect = static fn (\Gradus\Baseline\Snapshot $s) => $s->status >= 300 && $s->status < 400
            && in_array(rtrim((string) parse_url((string) $s->location, PHP_URL_PATH), '/'), ['/login', rtrim($loginPath, '/')], true);
        $signedIn = static function (string $cookie) use ($http, $url, $loginPath): bool {
            // A signed-in user asking for the login form is sent away (guest middleware); a guest gets the form.
            $response = $http->request('GET', rtrim($url, '/') . $loginPath, ['headers' => ['Cookie' => $cookie], 'max_redirects' => 0]);

            return $response->getStatusCode() >= 300 && $response->getStatusCode() < 400;
        };

        $snapshots = array_values($baseline->snapshots);
        foreach ($snapshots as $i => $snapshot) {
            $next = $snapshots[$i + 1] ?? null;
            if ($next === null || $isLoginRedirect($snapshot) || !$isLoginRedirect($next)) {
                continue;
            }
            try {
                $cookie = (new FormLogin($http, $this->directLogin($input)))->login($url, $login, $password);
                if (!$signedIn($cookie)) {
                    return null;
                }
                $http->request('GET', rtrim($url, '/') . $snapshot->path, ['headers' => ['Cookie' => $cookie], 'max_redirects' => 0])->getStatusCode();
                if (!$signedIn($cookie)) {
                    return $snapshot->path;
                }
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }

    /** @param list<string> $pairs @return array<string, string> */
    private static function sessionValues(array $pairs): array
    {
        $values = [];
        foreach ($pairs as $pair) {
            [$key, $value] = explode('=', $pair, 2) + [1 => null];
            if ($value === null || $key === '') {
                throw new \InvalidArgumentException("--session expects key=value, got '{$pair}'");
            }
            $values[$key] = $value;
        }

        return $values;
    }

    /**
     * The page most of the app sends a signed-in user to, other than the login: a choice to make, a setup to finish.
     *
     * @return array{string, int}|null the page, and how many send there
     */
    public static function sentToOnePage(\Gradus\Baseline\Baseline $baseline, LoginConfig $login): ?array
    {
        $to = [];
        foreach ($baseline->snapshots as $snapshot) {
            $page = rtrim((string) parse_url((string) $snapshot->location, PHP_URL_PATH), '/');
            if ($snapshot->status >= 300 && $snapshot->status < 400 && !in_array($page, ['', '/' . trim($login->loginPath, '/')], true)
                // Another kind of user's login (/customer/login): nothing to choose there.
                && !preg_match('#/(?:log-?in|sign-?in)$#i', $page)) {
                $to[$page] = ($to[$page] ?? 0) + 1;
            }
        }
        arsort($to);
        $page = array_key_first($to);

        return $page !== null && $to[$page] >= 5 && $to[$page] > count($baseline->snapshots) / 4 ? [(string) $page, $to[$page]] : null;
    }

    /** The session's keys the app's middleware look at. @return list<string> */
    private static function sessionKeys(string $path): array
    {
        $keys = [];
        foreach (glob("{$path}/app/Http/Middleware/*.php") ?: [] as $file) {
            preg_match_all('/\b(?:session\(\)|Session)(?:->|::)(?:has|get|exists|missing)\(\s*[\'"]([\w.]+)[\'"]|\bsession\(\s*[\'"]([\w.]+)[\'"]/', (string) file_get_contents($file), $m);
            $keys = [...$keys, ...$m[1], ...$m[2]];
        }

        return array_slice(array_values(array_unique(array_filter($keys, static fn (string $k) => $k !== '' && !preg_match('/locale|lang|theme/i', $k)))), 0, 3);
    }

    private static function mostlyRedirects(\Gradus\Baseline\Baseline $baseline): bool
    {
        return count(array_filter($baseline->snapshots, static fn (Snapshot $s) => $s->status >= 300 && $s->status < 400)) > count($baseline->snapshots) / 2;
    }

    protected function configure(): void
    {
        parent::configure();
        $this
            ->addOption('create-test-user', null, InputOption::VALUE_NONE, 'Create Gradus\'s test user (' . TestUser::EMAIL . ', random password) as a copy of a privileged user, and sign in with it. Needs --login-url. Removed when the upgrade completes')
            ->addOption('sign-in-as', null, InputOption::VALUE_REQUIRED, 'Sign in as a user who exists on the copy (id, email or username) instead of a new test user: for apps where each person sees only their own data. Its email and password change on the copy only, and are given back at the end')
            ->addOption('session', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'What the app keeps in the session once the user has chosen it, when it shows nothing before (the company to work in): --session=company_id=1. Needs a user to sign in as')
            ->addOption('test-user-like', null, InputOption::VALUE_REQUIRED, 'Id of the user the test user copies (default: the most privileged active users, tried in order)');
    }

    private function createTestUser(InputInterface $input, string $path, string $url, SymfonyStyle $io): LoginConfig
    {
        $loginPath = $input->getOption('login-url');
        if ($loginPath === null) {
            throw new \InvalidArgumentException('--create-test-user needs --login-url, the page with the login form.');
        }
        $manager = new TestUserManager($path, \Gradus\Setup\WorkingCopies::phpBinary($path, $input->getOption('php-binary')), (string) $loginPath);
        $directly = TestUserManager::signInCheck($this->http(), $url, (string) $loginPath, $this->directLogin($input));
        $progress = static fn (string $message) => $io->getErrorStyle()->writeln("<comment>›</comment> {$message}");
        if ($input->getOption('sign-in-as') !== null) {
            $user = $manager->borrow((string) $input->getOption('sign-in-as'), TestUserManager::signInCheck($this->http(), $url, (string) $loginPath), $progress, $directly);
            $user->rememberIdForBaseline($path);

            return TestUserManager::loginConfig((string) $loginPath, $user->username, $manager->direct, $user->email);
        }
        TestUser::signInAs($path, null);
        $user = $manager->create(
            $input->getOption('test-user-like'),
            TestUserManager::signInCheck($this->http(), $url, (string) $loginPath),
            $progress,
            $directly,
        );
        $user->rememberIdForBaseline($path);
        $io->getErrorStyle()->writeln("<fg=green>✓</> Test user <options=bold>{$user->email}</> ready (copy of user #{$user->templateId}); password stored in .gradus/test-user.json, removed when the upgrade completes.");

        return TestUserManager::loginConfig((string) $loginPath, direct: $manager->direct, email: $user->email);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $url = $input->getOption('url');
        if ($url === null) {
            $io->error('Pass --url with the address of a running local or staging instance, e.g. --url=http://myapp.test');

            return self::INVALID;
        }

        try {
            $path = (string) $input->getArgument('path');
            $project = (new ProjectInspector())->inspect($path);
            $routes = $this->routes = (new RouteDiscovery(\Gradus\Setup\WorkingCopies::phpBinary($path, $input->getOption('php-binary'))))->discover($project->path);
            try {
                $login = $input->getOption('create-test-user') || $input->getOption('sign-in-as') !== null
                    ? $this->createTestUser($input, $project->path, (string) $url, $io)
                    : $this->loginConfig($input);
                $session = self::sessionValues((array) $input->getOption('session'));
                if ($session !== [] && $login === null) {
                    throw new \InvalidArgumentException('--session needs a user to sign in as: --login-url with --create-test-user, --sign-in-as or --login-user.');
                }
                $login = $login?->withSession($session);
            } catch (\Gradus\Baseline\NoUsersTable $e) {
                $io->writeln($e->getMessage());
                $login = null;
            }
            $resets = \Gradus\Baseline\DatabaseResets::in($project->path, $routes);
            $signIn = function () use ($login, $url, $input, $io, $resets): \Gradus\Baseline\BaselineRecorder {
                $recorder = $this->recorder($input, $this->authenticate($login, (string) $url, $input, $io));
                $recorder->restartServer = $this->restartServer;
                $recorder->databaseResets = $resets;

                return $recorder;
            };
            $recorder = $signIn();
        } catch (\InvalidArgumentException | \RuntimeException $e) {
            $io->error($e->getMessage());

            return self::FAILURE;
        }

        $io->writeln(sprintf('Found <options=bold>%d</> routes. Recording GET responses from %s …', count($routes), $url));
        $problems = RouteDiscovery::problems($routes);
        if ($problems !== []) {
            $io->note(count($problems) . " route(s) already point to code that does not exist; they are not blamed on the upgrade:\n- " . implode("\n- ", array_slice($problems, 0, 10)) . (count($problems) > 10 ? "\n- …" : ''));
        }
        $onDomains = \Gradus\Baseline\AppDomains::reachableOn((string) $url) ? array_values(array_unique(array_filter(array_map(\Gradus\Baseline\AppDomains::fixed(...), $routes)))) : [];
        if ($onDomains !== []) {
            $io->writeln('Some pages answer only on ' . implode(', ', $onDomains) . ': they are asked for by that name, from the copy (nothing leaves this machine).');
        }
        $progress = $io->createProgressBar();
        $baseline = $recorder->record($routes, (string) $url, $project->laravelInstalled, static fn (Snapshot $s) => $progress->advance(), $login);
        $progress->finish();
        $io->newLine(2);
        // A page that signs the user out turns every page after it into the login redirect: recorded again without it.
        $leftOut = [];
        while ($login !== null && count($leftOut) < 5 && self::mostlyRedirects($baseline) && ($killer = $this->sessionKiller($baseline, $login, (string) $url, $input)) !== null && !isset($leftOut[$killer])) {
            $leftOut[$killer] = 'signs the test user out';
            $io->writeln("Visiting {$killer} signs the test user out: recording again without it.");
            try {
                $recorder = $signIn();
            } catch (\InvalidArgumentException | \RuntimeException) {
                break; // what was recorded stays
            }
            $recorder->leftOut = $leftOut;
            $baseline = $recorder->record($routes, (string) $url, $project->laravelInstalled, null, $login);
        }

        $dir = $this->baselineDir($input);
        $baseline->save($dir);
        TestUser::keepOutOfGit($project->path);

        $byStatus = [];
        $failed = 0;
        foreach ($baseline->snapshots as $snapshot) {
            if ($snapshot->failed()) {
                $failed++;
                continue;
            }
            $class = intdiv($snapshot->status, 100) . 'xx';
            $byStatus[$class] = ($byStatus[$class] ?? 0) + 1;
        }
        ksort($byStatus);

        $io->definitionList(
            ['Recorded' => count($baseline->snapshots) . ' responses (' . implode(', ', array_map(static fn ($k, $v) => "{$v}× {$k}", array_keys($byStatus), $byStatus)) . ')'],
            ['Skipped' => count($baseline->skipped) . ' routes (run with -v to list them)'],
            ['Stored in' => $dir],
        );

        if ($output->isVerbose()) {
            $io->listing($baseline->skipped);
        }
        $uris = array_map(static fn ($r) => '/' . ltrim($r->uri, '/'), $routes);
        $unseen = count(array_filter($baseline->snapshots, static fn (Snapshot $s) => $s->status === 404 && !in_array($s->path, $uris, true)));
        if ($unseen >= 10 && $input->getOption('create-test-user') && $input->getOption('sign-in-as') === null) {
            $io->note("{$unseen} pages about one record answer 404 to the test user: in this app people may see only their own data. Sign in as a user who has some with --sign-in-as=<id, email or username> (on init or baseline:record), so that those pages are compared too.");
        }
        if (($elsewhere = $baseline->onOtherDomains()) !== []) {
            $io->note(count($elsewhere) . " page(s) are not in the baseline because of the domain they answer on: check them by hand after the upgrade.\n- " . implode("\n- ", array_slice($elsewhere, 0, 8)) . (count($elsewhere) > 8 ? "\n- …" : ''));
        }
        if ($failed > 0) {
            $io->warning("{$failed} request(s) failed without an HTTP response. Is the app running at {$url}?");
        }
        $sentTo = $login !== null ? self::sentToOnePage($baseline, $login) : null;
        if ($sentTo !== null) {
            $keys = self::sessionKeys($project->path);
            $io->note("{$sentTo[1]} pages send the signed-in user to {$sentTo[0]}: the app wants something chosen or completed there first, and until then those pages are not compared. If it keeps the choice in the session, give it one and record again: "
                . ($keys !== [] ? implode(' or ', array_map(static fn (string $k) => "--session={$k}=<value>", $keys)) : '--session=<key>=<value>') . ' (on init or baseline:record).');
        } elseif (($byStatus['3xx'] ?? 0) > count($baseline->snapshots) / 2) {
            $io->note($login === null
                ? 'Most routes redirect (probably to login). To cover pages behind authentication, sign in with a test user: --login-url=/login --login-user=test@example.com'
                : 'Most routes still redirect after signing in: the test user may lack permissions, or a route logged the session out.');
        }
        $serverErrors = $byStatus['5xx'] ?? 0;
        if ($serverErrors > count($baseline->snapshots) / 3) {
            $io->warning("{$serverErrors} routes already fail before the upgrade. This usually means the database does not match the app "
                . '(tables created outside migrations, MySQL-only SQL on SQLite, missing seed data). Use a copy of the development database '
                . 'and record again: routes that fail now cannot reveal regressions later.');
        } elseif ($serverErrors > 0) {
            $io->note('Some routes already fail before the upgrade. They are recorded as such and will not be blamed on the upgrade.');
        }

        return $failed === count($baseline->snapshots) && $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
