<?php

declare(strict_types=1);

namespace Gradus\Console;

use Gradus\Agent\AgentRegistry;
use Gradus\Audit\PackageCompatibility;
use Gradus\Audit\SecureReleaseChecker;
use Gradus\Baseline\Baseline;
use Gradus\Baseline\TestUser;
use Gradus\Data\VersionCatalog;
use Gradus\Upgrade\CopyLock;
use Gradus\Upgrade\Decision\NeedsDecision;
use Gradus\Upgrade\PhpMissing;
use Gradus\Upgrade\UpgradeFailed;
use Gradus\Upgrade\UpgradeState;
use Gradus\Upgrade\UpgradeOptions;
use Gradus\Upgrade\UpgradeRunner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'upgrade', description: 'Apply the upgrade plan on a new git branch, one commit per change, verifying tests and baseline after every step')]
final class UpgradeCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addArgument('path', InputArgument::OPTIONAL, 'Path to the Laravel project: a git working copy, never production', '.')
            ->addOption('php', null, InputOption::VALUE_REQUIRED, 'The PHP version production runs today (e.g. 8.1), not the one to reach. Optional but recommended: without it, the lowest composer.json allows')
            ->addOption('target', null, InputOption::VALUE_REQUIRED, 'Target Laravel major. Default: latest')
            ->addOption('target-php', null, InputOption::VALUE_REQUIRED, 'Final PHP version, if not the newest one out for six months. Must still receive security fixes')
            ->addOption('decide', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Answer a decision the upgrade stops on: --decide=<id>=<option> (the stop message lists both; multiple values allowed)')
            ->addOption('baseline', null, InputOption::VALUE_REQUIRED, 'What the baseline compares: full (status, redirects and what pages show; the default) or status (status codes, redirects and errors only: less noise, but silent changes go unseen)', 'full')
            ->addOption('recorded-baseline', null, InputOption::VALUE_NONE, 'Compare with the baseline as it was recorded, instead of recording it again on the current version before the first step')
            ->addOption('fork-unmaintained', null, InputOption::VALUE_NONE, 'Keep a package that has no release for the new Laravel major as a local fork in packages/, with its Laravel constraint widened (tests and baseline then verify it still works)')
            ->addOption('allow-insecure-intermediate', null, InputOption::VALUE_NONE, 'Stop on every Laravel major, even those Composer blocks for known vulnerabilities (installs them with --no-security-blocking; sandbox only)')
            ->addOption('php-binary', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'PHP binary for a version, when it cannot be found: --php-binary=8.5=/usr/bin/php8.5')
            ->addOption('composer', null, InputOption::VALUE_REQUIRED, 'Another Composer instead of Gradus\'s own (the version it was tested with, downloaded on first use): for a network without access to getcomposer.org')
            ->addOption('branch', null, InputOption::VALUE_REQUIRED, 'Branch to create. Default: gradus/laravel-<target>')
            ->addOption('baseline-dir', null, InputOption::VALUE_REQUIRED, 'Baseline to verify against. Default: <path>/.gradus/baseline')
            ->addOption('skip-tests', null, InputOption::VALUE_NONE, 'Do not run the app\'s test suite (the baseline still verifies each step)')
            ->addOption('test-db-is-disposable', null, InputOption::VALUE_NONE, 'Allow tests that wipe the database (RefreshDatabase) to run against the database in .env')
            ->addOption('keep-test-user', null, InputOption::VALUE_NONE, 'Keep Gradus\'s test user after a successful upgrade (default: removed)')
            ->addOption('agent', null, InputOption::VALUE_REQUIRED, 'Recommended: your coding agent (claude, codex, gemini, opencode) fixes what rules cannot: known migrations and what breaks after a step. Runs on your own plan or API key; every fix is verified')
            ->addOption('agent-attempts', null, InputOption::VALUE_REQUIRED, 'Agent attempts per step at most', '10')
            ->addOption('agent-patience', null, InputOption::VALUE_REQUIRED, 'Agent attempts in a row without progress (fewer problems, none new) before stopping', '2')
            ->addOption('agent-timeout', null, InputOption::VALUE_REQUIRED, 'Seconds per agent attempt', '1800')
            ->addOption('resume', null, InputOption::VALUE_NONE, 'Continue a stopped upgrade on its branch, after fixing what it reported (uncommitted fixes are verified, then committed)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show the plan without changing anything');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        \Gradus\Setup\WorkingCopies::redirect($input, $output);
        $io = new SymfonyStyle($input, $output);

        $binaries = [];
        foreach ((array) $input->getOption('php-binary') as $pair) {
            if (!preg_match('/^(\d+\.\d+)=(.+)$/', (string) $pair, $m)) {
                $io->error("--php-binary expects version=path, e.g. 8.5=/usr/bin/php8.5; got '{$pair}'.");

                return self::INVALID;
            }
            $binaries[$m[1]] = $m[2];
        }
        foreach (['php', 'target-php'] as $option) {
            $value = $input->getOption($option);
            if ($value !== null && !preg_match('/^\d+\.\d+$/', (string) $value)) {
                $io->error("--{$option} expects a minor version such as 8.4, got '{$value}'.");

                return self::INVALID;
            }
        }

        $agent = null;
        if ($input->getOption('agent') !== null) {
            try {
                $agent = AgentRegistry::default()->get((string) $input->getOption('agent'));
            } catch (\InvalidArgumentException $e) {
                $io->error($e->getMessage());

                return self::INVALID;
            }
            if (!$agent->isInstalled()) {
                $io->error("{$agent->label()} is not installed. {$agent->authHint()}");

                return self::INVALID;
            }
        }
        $attempts = (int) $input->getOption('agent-attempts');
        if ($attempts < 1) {
            $io->error('--agent-attempts must be at least 1.');

            return self::INVALID;
        }

        $path = (string) $input->getArgument('path');
        if (is_dir($path) && !\Gradus\Setup\WorkingCopies::isCopy($path) && !$input->getOption('dry-run')) {
            $real = rtrim((string) realpath($path), '/');
            $io->error("{$real} is not a working copy made by gradus init. Gradus never upgrades a project in place: make a copy first, with gradus init {$real}. (A copy you prepared yourself counts once its baseline is recorded: gradus baseline:record.)");

            return self::INVALID;
        }
        $baselineDir = $input->getOption('baseline-dir') ?? rtrim((string) (realpath($path) ?: $path), '/') . '/.gradus/baseline';

        $scope = (string) $input->getOption('baseline');
        if (!in_array($scope, ['full', 'status'], true)) {
            $io->error('--baseline expects full or status.');

            return self::INVALID;
        }
        $decisions = [];
        foreach ((array) $input->getOption('decide') as $pair) {
            $at = strrpos((string) $pair, '=');
            if ($at === false || $at === 0 || $at === strlen((string) $pair) - 1) {
                $io->error("--decide expects <id>=<option>, e.g. --decide=intervention-image=upgrade; got '{$pair}'.");

                return self::INVALID;
            }
            $decisions[substr((string) $pair, 0, $at)] = substr((string) $pair, $at + 1);
        }

        $lock = new CopyLock($path);
        @unlink(rtrim((string) (realpath($path) ?: $path), '/') . '/.gradus/decision.json');
        try {
            if (is_dir($path)) {
                $lock->acquire();
            }
            $password = $this->loginPassword($baselineDir, $input, $io);
            $http = \Gradus\Audit\PackagistClient::create();
            $compatibility = new PackageCompatibility($http);
            $compatibility->fitFrontendOf($path);
            $runner = static fn () => new UpgradeRunner(VersionCatalog::default(), $compatibility, new SecureReleaseChecker($http), $io);

            $options = fn (bool $resume, ?\Gradus\Agent\AgentAdapter $agent) => new UpgradeOptions(
                path: $path,
                currentPhp: $input->getOption('php'),
                targetLaravel: $input->getOption('target') !== null ? (int) $input->getOption('target') : null,
                targetPhp: $input->getOption('target-php'),
                allowInsecureIntermediate: (bool) $input->getOption('allow-insecure-intermediate'),
                phpBinaries: $binaries,
                composer: $input->getOption('composer'),
                branch: $input->getOption('branch'),
                dryRun: (bool) $input->getOption('dry-run'),
                skipTests: (bool) $input->getOption('skip-tests'),
                testDbIsDisposable: (bool) $input->getOption('test-db-is-disposable'),
                baselineDir: $baselineDir,
                loginPassword: $password,
                removeTestUser: !$input->getOption('keep-test-user'),
                agent: $agent,
                agentAttempts: $attempts,
                agentTimeout: max(60, (int) $input->getOption('agent-timeout')),
                agentPatience: max(1, (int) $input->getOption('agent-patience')),
                baselineScope: $scope,
                recordedBaseline: (bool) $input->getOption('recorded-baseline'),
                resume: $resume,
                forkUnmaintained: (bool) $input->getOption('fork-unmaintained'),
                decisions: $decisions,
                interactive: $input->isInteractive(),
            );
            $resume = (bool) $input->getOption('resume');
            $told = $installed = false;
            while (true) {
                try {
                    return $runner()->run($options($resume, $agent)) === 0 ? self::SUCCESS : self::FAILURE;
                } catch (PhpMissing $e) {
                    // The machine, not the app: offer to install what is missing, then go on from where it stopped.
                    $io->error(['Upgrade stopped.', $e->getMessage()]);
                    if ($installed || !$this->installMissing($e, $input, $io)) {
                        throw $e;
                    }
                    $installed = true;
                    $resume = $resume || UpgradeState::load($path) !== null;
                    $io->writeln($resume ? 'Installed: going on from where the upgrade stopped.' : 'Installed: starting again.');
                } catch (UpgradeFailed $e) {
                    // What code can fix: a yes is enough to hand it to the agent and go on, instead of a command to copy.
                    if (!$e->fixable || $e instanceof NeedsDecision || !AgentQuestion::canAsk($input)) {
                        throw $e;
                    }
                    $io->error(['Upgrade stopped.', $e->getMessage()]);
                    $told = true;
                    $io->writeln('Nothing is lost: every commit made so far stays on the branch, and the upgrade goes on from here.');
                    if (($next = AgentQuestion::afterStop($io, $agent)) === null) {
                        throw $e;
                    }
                    [$agent, $resume, $told] = [$next, true, false];
                }
            }
        } catch (NeedsDecision $e) {
            // Not an error: the owner's choice. Shown as text, not squeezed into an error block.
            $io->warning('Upgrade paused: a decision is needed (the branch keeps every commit made so far).');
            $io->writeln($e->getMessage());
            $dir = rtrim((string) (realpath($path) ?: $path), '/') . '/.gradus';
            @mkdir($dir, 0700, true);
            @file_put_contents("{$dir}/decision.json", json_encode(array_map(static fn ($d) => $d->toArray(), $e->decisions), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
            $io->newLine();
            $io->writeln('The same decision, for scripts and agents: .gradus/decision.json');

            return self::FAILURE;
        } catch (UpgradeFailed $e) {
            if (!$e instanceof PhpMissing && !($told ?? false)) {
                $io->error(['Upgrade stopped.', $e->getMessage()]);
            }
            if ($e->details !== '' && $output->isVerbose()) {
                $io->writeln($e->details);
            }
            if ($e->fixable) {
                $io->writeln(self::howToGoOn($path, $agent, self::sameOptions($input)));
            } else {
                $io->writeln('Every commit made so far stays on the branch: review it, fix what is reported and run upgrade --resume, or delete the branch to start over.');
            }
            $io->writeln('<fg=gray>To give up on this copy instead: gradus cleanup --discard-upgrade (it asks you to type the folder name; the project is not touched).</>');

            return self::FAILURE;
        } catch (\InvalidArgumentException | \RuntimeException $e) {
            $io->error($e->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * The options this run was given that the resumed one needs too, as they are typed.
     */
    private static function sameOptions(InputInterface $input): string
    {
        $same = '';
        foreach (['php-binary', 'composer', 'baseline-dir', 'skip-tests', 'test-db-is-disposable'] as $name) {
            foreach (is_array($value = $input->getOption($name)) ? $value : [$value] as $one) {
                $same .= $one === null || $one === false ? '' : " --{$name}" . ($one === true ? '' : '=' . (preg_match('#^[\w./~=-]+$#', (string) $one) ? $one : escapeshellarg((string) $one)));
            }
        }

        return $same;
    }

    /**
     * The stop is only a pause: the command that hands the reported files to the agent and goes on from here.
     *
     * @param string $options what else the run was started with
     * @return list<string>
     */
    public static function howToGoOn(string $path, ?\Gradus\Agent\AgentAdapter $used, string $options = ''): array
    {
        $registry = AgentRegistry::default();
        $agent = ($used ?? $registry->firstInstalled())?->id() ?? 'claude';
        $others = implode(', ', array_diff(array_keys($registry->all()), [$agent]));
        $resume = 'gradus upgrade ' . ($path === '.' ? '' : (preg_match('#^[\w./~-]+$#', $path) ? $path : escapeshellarg($path)) . ' ') . '--resume' . $options;

        return [
            '<options=bold>To go on from here</> (every commit made so far stays on the branch; keep this copy, and do not start a new upgrade):',
            $used === null
                ? "  <info>{$resume} --agent={$agent}</info>   <fg=gray># your AI agent gets the files above, fixes them, Gradus verifies and goes on (or: {$others})</>"
                : "  <info>{$resume} --agent={$agent}</info>   <fg=gray># more attempts for your agent, from the progress it made (or: {$others})</>",
            "  <info>{$resume}</info>   <fg=gray># after fixing them yourself in this copy, committed or not</>",
        ];
    }

    /** Shows php:install's commands for what is missing and, in a terminal, asks to run them. */
    private function installMissing(PhpMissing $missing, InputInterface $input, SymfonyStyle $io): bool
    {
        $installed = [];
        foreach (array_keys($missing->extensions) as $v) {
            try {
                $installed[$v] = (new \Gradus\Upgrade\PhpBinaries(new \Gradus\Upgrade\Shell()))->for((string) $v);
            } catch (\Throwable) {
            }
        }
        $installer = new \Gradus\Setup\PhpInstaller();

        return PhpInstallCommand::offer($io, $input, $installer, $installer->plan($missing->versions, $missing->extensions, $installed), false);
    }

    /** The baseline's test user password, needed to verify pages behind login: env var or hidden prompt, never stored. */
    private function loginPassword(string $baselineDir, InputInterface $input, SymfonyStyle $io): ?string
    {
        if (!is_file("{$baselineDir}/baseline.json") || $input->getOption('dry-run')) {
            return null;
        }
        $login = Baseline::load($baselineDir)->login;
        if ($login === null) {
            return null;
        }
        $password = getenv(BaselineCommand::PASSWORD_ENV);
        if (is_string($password) && $password !== '') {
            return $password;
        }
        $testUser = TestUser::load(dirname($baselineDir, 2));
        if ($testUser !== null && $testUser->email === $login->username) {
            return $testUser->password;
        }
        if (TestUser::isOurs($login->username)) {
            return null; // removed after the last upgrade: the runner creates it again
        }
        if (!$input->isInteractive()) {
            throw new UpgradeFailed('The baseline signs in as ' . $login->username . ': set $' . BaselineCommand::PASSWORD_ENV . ' when running non-interactively.');
        }

        return (string) $io->askHidden("Password for test user '{$login->username}' (not saved)");
    }
}
