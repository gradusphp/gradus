<?php

declare(strict_types=1);

namespace Gradus\Console;

use Gradus\Audit\UpgradePlanner;
use Gradus\Baseline\RouteDiscovery;
use Gradus\Data\VersionCatalog;
use Gradus\Project\ProjectInspector;
use Gradus\Setup\CopyEnvironment;
use Gradus\Setup\DatabaseCopy;
use Gradus\Setup\Migrations;
use Gradus\Setup\PassportKeys;
use Gradus\Setup\RouteParameters;
use Gradus\Setup\WorkingCopy;
use Gradus\Upgrade\AppServer;
use Gradus\Upgrade\Composer;
use Gradus\Upgrade\PhpBinaries;
use Gradus\Upgrade\Shell;
use Gradus\Upgrade\UpgradeFailed;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Prepares a working copy of a project for an upgrade, the project itself only read: a git clone, a .env with mail,
 * queues and external services off, a copy of the database, vendor/ installed, a baseline of the pages signed in as
 * a test user, and doctor's checks. What it prints last is the upgrade command to run.
 */
#[AsCommand(name: 'init', description: 'Prepare a working copy of a project for an upgrade (the project is only read): clone, safe .env, database copy, vendor, baseline, checks')]
final class InitCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addArgument('project', InputArgument::OPTIONAL, 'The project to upgrade (only read, never changed). Default: the current folder', '.')
            ->addOption('into', null, InputOption::VALUE_REQUIRED, 'Folder for the working copy. Default: <project>-upgrade next to the project')
            ->addOption('php', null, InputOption::VALUE_REQUIRED, 'The PHP version production runs today (e.g. 8.1), not the one to reach. Optional but recommended: without it, the lowest composer.json allows')
            ->addOption('php-binary', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'PHP binary for a version: --php-binary=8.1=/usr/bin/php8.1')
            ->addOption('copy-database', null, InputOption::VALUE_NONE, 'Copy the project\'s database for the working copy (MySQL/MariaDB with mysqldump, SQLite file)')
            ->addOption('db-database', null, InputOption::VALUE_REQUIRED, 'Name of the copy\'s database (with --copy-database: the new one; without: an existing copy). Default: <project database>_upgrade')
            ->addOption('login-url', null, InputOption::VALUE_REQUIRED, 'Page with the login form, if not /login')
            ->addOption('sign-in-as', null, InputOption::VALUE_REQUIRED, 'Record the baseline as a user who exists (id, email or username) instead of a new test user: for apps where each person sees only their own data. Its email and password change on the copy only, and are given back at the end')
            ->addOption('param', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Value for a parameter in the addresses of the baseline\'s pages, instead of the one from the first row of its table: --param=company_id=3')
            ->addOption('session', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'What the app keeps in the session once the user has chosen it, when it shows nothing before (the company to work in): --session=company_id=1')
            ->addOption('no-login', null, InputOption::VALUE_NONE, 'Record the baseline without signing in (only public pages)')
            ->addOption('no-baseline', null, InputOption::VALUE_NONE, 'Do not record the baseline (tests only will verify the upgrade)')
            ->addOption('migrate', null, InputOption::VALUE_NONE, 'Run the copy\'s pending migrations before recording, without asking (otherwise init asks, in a terminal)')
            ->addOption('without-git', null, InputOption::VALUE_NONE, 'The project has no git: copy its files (no vendor, .env, dumps, archives, keys or deployment settings) and start git in the copy only. Asked in a terminal')
            ->addOption('composer', null, InputOption::VALUE_REQUIRED, 'Another Composer instead of Gradus\'s own (the version it was tested with, downloaded on first use): for a network without access to getcomposer.org');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $shell = new Shell();
        $source = rtrim((string) (realpath((string) $input->getArgument('project')) ?: $input->getArgument('project')), '/');
        if (!is_file("{$source}/artisan")) {
            $io->error("{$source} is not a Laravel project (no artisan).");

            return self::INVALID;
        }
        $target = (string) ($input->getOption('into') ?? $source . '-upgrade');
        $io->title('Gradus — init');
        $io->writeln("Project (only read): <info>{$source}</info>");
        $io->writeln("Working copy:        <info>{$target}</info>");

        // A project without git: its files can be copied, with git in the copy only. Said why git is worth it first.
        $withGit = is_dir("{$source}/.git");
        if (!$withGit && !$this->agreeWithoutGit($input, $io, $source)) {
            return self::INVALID;
        }

        foreach ((array) $input->getOption('param') as $pair) {
            if (!preg_match('/^\w+=./', (string) $pair)) {
                $io->error("--param expects name=value, got '{$pair}'.");

                return self::INVALID;
            }
        }

        // What init needs, checked before anything is made (doctor checks the rest at the end).
        $finder = new \Symfony\Component\Process\ExecutableFinder();
        // Composer is Gradus's own (downloaded on first use), unless --composer names another one.
        $tools = ['git' => 'git', ...($input->getOption('composer') !== null ? ['composer' => $input->getOption('composer')] : [])];
        $sourceVars = CopyEnvironment::read("{$source}/.env");
        if ($input->getOption('copy-database') && in_array($sourceVars['DB_CONNECTION'] ?? 'mysql', ['mysql', 'mariadb'], true)) {
            $tools += ['mysqldump' => 'mysqldump', 'mysql' => 'mysql'];
        }
        $absent = array_keys(array_filter($tools, static fn (string $t) => !is_file($t) && $finder->find($t) === null));
        if ($absent !== []) {
            $io->error('Not found in PATH: ' . implode(', ', $absent) . '. Install them first (see docs/first-run.md, "What you need").');

            return self::FAILURE;
        }

        try {
            // 1. The copy.
            $io->section('Copy');
            if ($withGit) {
                $target = (new WorkingCopy($shell))->create($source, $target);
                \Gradus\Setup\InstalledMarkers::copy($source, $target);
                $io->writeln('Cloned with git (the branch the project is on); pushing from the copy is disabled; .env and untracked files are not copied.');
            } else {
                $files = new \Gradus\Setup\FileCopy($shell);
                $target = $files->create($source, $target);
                \Gradus\Setup\InstalledMarkers::copy($source, $target);
                $io->writeln("Copied {$files->copied} file(s); git started in the copy only, with one commit of the project as it was. The project is not changed.");
                $this->listLeftOut($io, $files->left);
            }
            $rememberCopy = static fn (string $php) => \Gradus\Setup\WorkingCopies::remember($source, $target, $php);
            $rememberCopy((string) ($input->getOption('php') ?? ''));
            if ($withGit) {
                // Where the upgrade starts from: export diffs against it.
                \Gradus\Setup\WorkingCopies::recordStartBranch($target, trim($shell->run(['git', 'rev-parse', '--abbrev-ref', 'HEAD'], $target, 30)->output));
            } else {
                \Gradus\Setup\WorkingCopies::recordWithoutGit($target);
                file_put_contents("{$target}/.gradus/left-out.txt", implode('', array_map(static fn ($p, $w) => "{$p}: {$w}\n", array_keys($files->left), $files->left)));
            }

            // 2. PHP.
            $binaries = [];
            foreach ((array) $input->getOption('php-binary') as $pair) {
                if (preg_match('/^(\d+\.\d+)=(.+)$/', (string) $pair, $m)) {
                    $binaries[$m[1]] = $m[2];
                }
            }
            $project = (new ProjectInspector())->inspect($target);
            $php = (string) ($input->getOption('php') ?? (new UpgradePlanner(VersionCatalog::default()))->assumedPhp($project->phpConstraint) ?? '8.2');
            try {
                $bin = (new PhpBinaries($shell, $binaries))->for($php);
            } catch (UpgradeFailed $e) {
                // The PHP the app runs on today is needed for composer install and the baseline: offer to install it.
                $io->writeln("PHP {$php} is not installed on this machine: the app runs on it today, so the copy needs it.");
                $installer = new \Gradus\Setup\PhpInstaller();
                if (!PhpInstallCommand::offer($io, $input, $installer, $installer->plan([$php]), false)) {
                    throw $e;
                }
                $bin = (new PhpBinaries($shell, $binaries))->for($php);
            }
            $io->writeln("PHP {$php}: {$bin}");
            $rememberCopy($php);

            // 3. Database and .env.
            $io->section('Database and .env');
            $sourceEnv = CopyEnvironment::read("{$source}/.env");
            $database = $this->database($input, $io, $sourceEnv, $target);
            $port = AppServer::portFor('http://127.0.0.1:0');
            $url = "http://127.0.0.1:{$port}";
            $prefix = substr((string) preg_replace('/[^a-z0-9]+/', '_', strtolower(basename($target))), 0, 30);
            $overrides = ['DB_DATABASE' => $database] + CopyEnvironment::safeOverrides($url, $prefix);
            // Laravel 8's .env.example says null: packages that check their sender at start (laravel-backup 9) stop the app.
            if (in_array(strtolower(trim($sourceEnv['MAIL_FROM_ADDRESS'] ?? '')), ['', 'null'], true)) {
                $overrides['MAIL_FROM_ADDRESS'] = 'copy@sandbox.invalid';
            }
            if (str_contains((string) @file_get_contents("{$target}/composer.lock"), '"name": "laravel/sanctum"')) {
                // The API answers the session of pages on these hosts: the copy's own address, whatever its port.
                $overrides['SANCTUM_STATEFUL_DOMAINS'] = '127.0.0.1:*,127.0.0.1,localhost';
            }
            $blanked = CopyEnvironment::write("{$source}/.env", "{$target}/.env", $overrides);
            $io->writeln("The copy's .env: database {$database}, mail to the log, queues in the process, Redis databases 14/15 with prefix {$prefix}_, APP_URL {$url} (served by Gradus only while it records and verifies).");
            if ($blanked !== []) {
                $io->writeln('Blanked (external services the copy must not reach): ' . implode(', ', $blanked) . '.');
            }

            foreach (CopyEnvironment::testDatabases(CopyEnvironment::read("{$target}/.env")) as $name => $tests) {
                $io->writeln("Kept: {$name}. The copy's tests use the same database as your project's" . ($tests !== '' ? " ({$tests})" : '') . ', and empty it as they do: do not run both at once.');
            }

            // 4. vendor/.
            $io->section('Dependencies');
            $composer = new Composer($target, $shell, $input->getOption('composer'));
            $hadLock = is_file("{$target}/composer.lock");
            $result = $composer->install($bin);
            // Extensions this PHP lacks: offered with php:install, and the install tried again.
            if (!$result->ok() && $hadLock && preg_match_all('/requires (?:PHP extension )?ext-([\w-]+)/', $result->output . $result->errorOutput, $ext)) {
                $missing = array_values(array_unique($ext[1]));
                $io->writeln("PHP {$php} lacks " . implode(', ', $missing) . ', which the app needs.');
                $installer = new \Gradus\Setup\PhpInstaller();
                if (PhpInstallCommand::offer($io, $input, $installer, $installer->plan([], [$php => $missing], [$php => $bin]), false)) {
                    $result = $composer->install($bin);
                }
            }
            if (!$result->ok()) {
                if (!$hadLock) {
                    throw new UpgradeFailed("The project has no composer.lock, so nothing says which versions production runs, and the newest ones composer.json allows do not install on PHP {$php}. Take composer.lock from the server (or run composer install in the project on PHP {$php}), then run init again.\n\n" . $result->tail(12));
                }
                $hint = \Gradus\Setup\LockPhp::hint($target, $php, $result->output . $result->errorOutput);
                throw new UpgradeFailed("composer install failed on PHP {$php}" . ($hint !== null ? ". {$hint}\n\n" : ":\n") . $result->tail());
            }
            $io->writeln('composer install done, from the project\'s composer.lock.');
            if ((new \Gradus\Upgrade\GitWorkspace($target, $shell))->untrackVendor()) {
                @mkdir("{$target}/.gradus", 0700, true);
                touch("{$target}/.gradus/vendor-untracked");
                $io->warning('The project keeps vendor/ in git. In the copy it is out of git (a commit of its own), so that each step shows only what changes in the app. After you merge the upgrade, every server must run composer install.');
            }
            if ((new \Gradus\Upgrade\GitWorkspace($target, $shell))->untrackCompiledCaches()) {
                $io->writeln('The project keeps Laravel\'s compiled caches in git (bootstrap/cache). In the copy they are out of git, in a commit of its own: cached routes or settings of the old version would break the upgraded app. Servers that used them run php artisan optimize after the deploy.');
            }
            $passport = PassportKeys::create($target, $bin, $shell);
            if ($passport !== null) {
                $io->writeln($passport);
            }

            $unbuilt = \Gradus\Setup\FrontEndBuild::missing($target);
            if ($unbuilt !== null) {
                $io->warning($unbuilt);
            }

            // 5. Pending migrations, run on the copy's database before recording: otherwise the pages that need the
            // new tables fail in the baseline, and are never verified.
            $pending = (new Migrations($target, $bin, $shell))->pending();
            if ($pending > 0) {
                $io->section('Migrations');
                $io->writeln("{$pending} migration(s) not run yet on the copied database.");
                if (!(new Migrations($target, $bin, $shell))->offer($io, $input, $pending, $database, (bool) $input->getOption('migrate')) && !$input->isInteractive()) {
                    $io->writeln('Not run (no terminal to ask): pass --migrate, or run php artisan migrate in the copy.');
                }
            }

            // 6. Baseline.
            if (!$input->getOption('no-baseline')) {
                $io->section('Baseline');
                $this->baseline($input, $io, $output, $target, $bin, $port, $url);
            }
            $git = new \Gradus\Upgrade\GitWorkspace($target, $shell);
            $git->restorePublishedAssets();
            $rewritten = $git->ignoreRuntimeChanges();
            if (in_array('.env', $rewritten, true)) {
                $io->writeln("<comment>The project keeps .env in git</comment>: the copy's own .env stays out of the upgrade's commits. Anyone with the repository can read its passwords and keys: take it out of git (git rm --cached .env) and change them.");
                $rewritten = array_values(array_diff($rewritten, ['.env']));
            }
            if ($rewritten !== []) {
                $io->writeln('Files that the app rewrites or deletes while it runs, left out of the upgrade\'s commits: ' . implode(', ', array_slice($rewritten, 0, 5)) . (count($rewritten) > 5 ? ', …' : '') . '.');
            }
        } catch (UpgradeFailed | \RuntimeException $e) {
            $io->error($e->getMessage());
            if (is_dir($target)) {
                $io->writeln("What was done so far is in {$target}: fix the cause and run init again on a new folder, or continue by hand (see docs/first-run.md).");
            }

            return self::FAILURE;
        }

        // 7. Checks.
        $io->section('Checks');
        $doctor = $this->getApplication()?->find('doctor');
        if ($doctor instanceof DoctorCommand) {
            $doctor->offerMigrations = false;
        }
        $ready = $doctor?->run(new ArrayInput(['path' => $target, '--php' => $php, ...($binaries !== [] ? ['--php-binary' => array_map(static fn ($v, $p) => "{$v}={$p}", array_keys($binaries), $binaries)] : [])]), $output);

        $latest = VersionCatalog::default()->latestLaravelMajor();
        if (($ready ?? 0) === 0) {
            $io->success("The working copy is ready: {$target}\nFrom now on, work in the copy, not in the project:");
        } else {
            // Doctor's list above says what to fix: the copy exists, but the upgrade would stop on it.
            $io->warning("The working copy is made, but not ready yet: {$target}\nFix what the checks above list (php:install does the PHP part), check again with doctor, then upgrade. From now on, work in the copy, not in the project:");
        }
        $io->writeln([
            "  <info>cd {$target}</info>",
            ...(($ready ?? 0) === 0 ? [] : ["  <info>gradus doctor --php={$php}</info>"]),
            "  <info>gradus audit --php={$php}</info>",
            "  <info>gradus upgrade --php={$php} --agent=claude</info>   <fg=gray># or codex, gemini, opencode; without --agent, rules only</>",
            '',
            "upgrade works on a new branch, gradus/laravel-{$latest}: one for the whole run (every major on the way to Laravel {$latest}), a commit per change. The branch the copy is on now stays as it is.",
            "Run from the project by mistake, Gradus notices and works on this copy anyway.",
            '',
            ...\Gradus\Setup\TryInBrowser::lines($target, $php, $bin, $url),
        ]);
        $upgrade = $this->getApplication()?->find('upgrade');
        if (($ready ?? 0) !== 0 || !AgentQuestion::canAsk($input) || $input->getOption('no-baseline') || $upgrade === null) {
            return self::SUCCESS;
        }
        $io->newLine();
        if (!$io->confirm('Start the upgrade now? It works in the copy only', true)) {
            return self::SUCCESS;
        }
        $agent = AgentQuestion::beforeUpgrade($io);

        return $upgrade->run(new ArrayInput(['path' => $target, '--php' => $php, ...($agent !== null ? ['--agent' => $agent->id()] : []),
            ...($input->getOption('composer') !== null ? ['--composer' => $input->getOption('composer')] : []),
            ...($binaries !== [] ? ['--php-binary' => array_map(static fn ($v, $p) => "{$v}={$p}", array_keys($binaries), $binaries)] : [])]), $output);
    }

    /** Explains why git is worth having and asks (or reads --without-git) whether to copy the files instead. */
    private function agreeWithoutGit(InputInterface $input, SymfonyStyle $io, string $source): bool
    {
        $io->section('The project has no git');
        $io->writeln([
            'Gradus works with git: every change of the upgrade is its own commit, so you can read each one, undo one, and',
            'see exactly what changed. Having the project in git is worth it anyway (history, safe deploys). To do it now:',
            "  <info>cd {$source}</info>",
            '  <info>git init && git add -A && git commit -m "Before the upgrade"</info>   <fg=gray># first put .env, dumps and backups in .gitignore</>',
            '',
            'Or Gradus copies the files and starts git in the copy only: the project stays as it is. Left out of the copy:',
            'vendor, node_modules, .env files, database dumps, archives and backups, keys, logs and caches, uploads in',
            'storage/app, editor and deployment settings (sftp-config.json…). At the end, gradus export gives you the',
            'upgraded app as a folder, with the list of changed and deleted files.',
        ]);
        if ($input->getOption('without-git')) {
            return true;
        }
        if (!$input->isInteractive()) {
            $io->error("{$source} has no git: put it in git (above), or pass --without-git to copy its files.");

            return false;
        }

        return $io->confirm('Copy the files and start git in the copy only?', true);
    }

    /** @param array<string, string> $left path => why */
    private function listLeftOut(SymfonyStyle $io, array $left): void
    {
        if ($left === []) {
            return;
        }
        $io->writeln('Left out (' . count($left) . '):');
        foreach (array_slice($left, 0, 12, true) as $path => $why) {
            $io->writeln("  - {$path}: {$why}");
        }
        if (count($left) > 12) {
            $io->writeln('  - and ' . (count($left) - 12) . ' more (the full list is in .gradus/left-out.txt)');
        }
    }

    /** The copy's database: copied, or an existing copy named with --db-database; never the project's own. @param array<string, string> $env */
    private function database(InputInterface $input, SymfonyStyle $io, array $env, string $target): string
    {
        $own = $env['DB_DATABASE'] ?? '';
        $name = (string) ($input->getOption('db-database') ?? ($own !== '' ? basename($own, '.sqlite') . '_upgrade' : 'laravel_upgrade'));
        $copy = (bool) $input->getOption('copy-database');
        if (!$copy && $input->getOption('db-database') === null) {
            if (!$input->isInteractive()) {
                throw new UpgradeFailed('Pass --copy-database (to copy the project\'s database) or --db-database=<an existing copy>: the working copy must never use the project\'s own database.');
            }
            $copy = $io->confirm("Copy the project's database ({$own}) into {$name}? The project's one is only read", true);
            if (!$copy) {
                $name = (string) $io->ask('Name of an existing copy of the database for the working copy');
            }
        }
        if ($name === '' || $name === $own) {
            throw new UpgradeFailed('The working copy must not use the project\'s own database: choose another name with --db-database.');
        }
        if ($copy) {
            $io->writeln("Copying the database {$own} into {$name}…");
            $name = (new DatabaseCopy($env))->copyTo($target, $name);
            $io->writeln('Database copied.');
            // A MySQL/MariaDB database lives outside the copy's folder: recorded, so cleanup can drop it (an SQLite
            // copy is a file in the folder).
            $driver = strtolower((string) ($env['DB_CONNECTION'] ?? 'mysql'));
            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                \Gradus\Setup\WorkingCopies::recordDatabase($target, $driver, $name);
            }
        }

        return $name;
    }

    private function baseline(InputInterface $input, SymfonyStyle $io, OutputInterface $output, string $target, string $bin, int $port, string $url): void
    {
        $routes = (new RouteDiscovery($bin))->discover($target);
        $login = null;
        $guessed = false;
        if (!$input->getOption('no-login')) {
            $login = $input->getOption('login-url');
            if ($login === null) {
                $login = \Gradus\Baseline\LoginConfig::pageAmong($routes);
                if ($login === null && ($login = \Gradus\Baseline\LoginConfig::guessedAmong($routes)) !== null) {
                    $guessed = $input->getOption('sign-in-as') === null;
                }
            }
            if ($login === null) {
                $io->writeln('No login page found (pass --login-url): only the pages open without signing in are recorded.');
            }
        }
        $given = [];
        foreach ((array) $input->getOption('param') as $pair) {
            [$name, $value] = explode('=', (string) $pair, 2) + [1 => ''];
            $given[$name] = $value;
        }
        $params = $given + RouteParameters::guess($routes, CopyEnvironment::read("{$target}/.env"), $target);
        // A value given by name is for every address with that parameter.
        $params = array_filter($params, static fn (string $k) => isset($given[$k]) || !preg_match('/\{(\w+)\}$/', $k, $m) || !isset($given[$m[1]]), ARRAY_FILTER_USE_KEY);
        if ($params !== []) {
            $io->writeln('Route parameters, ' . ($given === [] ? '' : 'as given or ') . 'from the first row of each table: ' . implode(', ', array_map(static fn ($k, $v) => "{$k}={$v}", array_keys($params), $params)) . '.');
        }
        $server = new AppServer($target, $bin, $port);
        $server->start();
        try {
            $args = ['path' => $target, '--url' => $url, '--php-binary' => $bin, '--param' => array_map(static fn ($k, $v) => "{$k}={$v}", array_keys($params), $params)];
            if ($login !== null) {
                $args += ['--login-url' => $login, '--create-test-user' => true];
                if ($input->getOption('sign-in-as') !== null) {
                    $args['--sign-in-as'] = $input->getOption('sign-in-as');
                }
                if ($input->getOption('session') !== []) {
                    $args['--session'] = $input->getOption('session');
                }
            }
            $record = new ArrayInput($args);
            $record->setInteractive(false);
            $command = $this->getApplication()?->find('baseline:record');
            if ($command instanceof BaselineRecordCommand) {
                $command->restartServer = static function () use ($server): void {
                    $server->stop();
                    $server->start();
                };
            }
            $code = $command?->run($record, $output);
            if ($code !== 0 && $guessed) {
                $io->warning("{$login} looked like the login page, but nobody could sign in there (see above): only the pages open without signing in are recorded. If the app has another login page, run init again on a new folder with --login-url.");
                unset($args['--login-url'], $args['--create-test-user'], $args['--session']);
                $record = new ArrayInput($args);
                $record->setInteractive(false);
                $code = $command?->run($record, $output);
            }
            if ($code !== 0) {
                throw new UpgradeFailed('The baseline could not be recorded (see above): fix the cause, then run gradus baseline:record on the copy.');
            }
        } finally {
            $server->stop();
        }
    }
}
