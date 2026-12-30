<?php

declare(strict_types=1);

namespace Gradus\Console;

use Gradus\Agent\AgentRegistry;
use Gradus\Data\VersionCatalog;
use Gradus\Doctor\Check;
use Gradus\Doctor\Doctor;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'doctor', description: 'Check that a copy is ready to upgrade: git, lock, PHP binaries, .env (mail, database, live keys), database, tests, baseline')]
final class DoctorCommand extends Command
{
    /** Set after an installation, so the second check never offers it again. */
    private bool $installed = false;

    /** Whether to offer the copy's pending migrations; init turns it off once it asked itself. */
    public bool $offerMigrations = true;

    protected function configure(): void
    {
        $this
            ->addArgument('path', InputArgument::OPTIONAL, 'Path to the copy of the Laravel project', '.')
            ->addOption('php', null, InputOption::VALUE_REQUIRED, 'The PHP version production runs today (e.g. 8.1), not the one to reach. Default: the one given to init for this copy, else the lowest composer.json allows')
            ->addOption('target', null, InputOption::VALUE_REQUIRED, 'Target Laravel major. Default: latest')
            ->addOption('target-php', null, InputOption::VALUE_REQUIRED, 'Final PHP version, if not the newest one out for six months')
            ->addOption('php-binary', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'PHP binary for a version: --php-binary=8.5=/usr/bin/php8.5')
            ->addOption('agent', null, InputOption::VALUE_REQUIRED, 'Also check this coding agent (claude, codex, gemini, opencode)')
            ->addOption('baseline-dir', null, InputOption::VALUE_REQUIRED, 'Baseline to check. Default: <path>/.gradus/baseline')
            ->addOption('no-app', null, InputOption::VALUE_NONE, 'Do not boot the app (skips the database and migration checks)')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Machine-readable output')
            ->addOption('install-php', null, InputOption::VALUE_NONE, 'Install missing PHP versions and extensions without asking (otherwise doctor asks, in a terminal)')
            ->addOption('migrate', null, InputOption::VALUE_NONE, 'Run the copy\'s pending migrations without asking (otherwise doctor asks, in a terminal)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        \Gradus\Setup\WorkingCopies::redirect($input, $output);
        $io = new SymfonyStyle($input, $output);
        $path = realpath((string) $input->getArgument('path'));
        if ($path === false || !is_file("{$path}/composer.json")) {
            $io->error("{$input->getArgument('path')} is not a PHP project (no composer.json).");

            return self::INVALID;
        }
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

        try {
            $agent = $input->getOption('agent') !== null ? AgentRegistry::default()->get((string) $input->getOption('agent')) : null;
            $doctor = new Doctor(VersionCatalog::default(), phpBinaries: $binaries, secureReleases: new \Gradus\Audit\SecureReleaseChecker(\Symfony\Component\HttpClient\HttpClient::create(['headers' => ['User-Agent' => 'gradus/' . Application::VERSION], 'timeout' => 30])));
            $checks = $doctor->check(
                $path,
                $input->getOption('php'),
                $input->getOption('target') !== null ? (int) $input->getOption('target') : null,
                $input->getOption('target-php'),
                !$input->getOption('no-app'),
                $agent,
                $input->getOption('baseline-dir'),
            );
        } catch (\InvalidArgumentException | \RuntimeException $e) {
            $io->error($e->getMessage());

            return self::FAILURE;
        }
        $failed = count(array_filter($checks, static fn (Check $c) => $c->status === Check::FAIL));
        $warned = count(array_filter($checks, static fn (Check $c) => $c->status === Check::WARN));

        if ($input->getOption('json')) {
            $output->writeln(json_encode(['path' => $path, 'ready' => $failed === 0, 'checks' => array_map(static fn (Check $c) => $c->toArray(), $checks)], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return $failed === 0 ? self::SUCCESS : self::FAILURE;
        }

        $io->title('Gradus — doctor');
        $io->writeln(" {$path}");
        $group = null;
        foreach ($checks as $check) {
            if ($check->group !== $group) {
                $io->section($group = $check->group);
            }
            $mark = match ($check->status) {
                Check::OK => '<fg=green>✓</>',
                Check::WARN => '<fg=yellow>!</>',
                default => '<fg=red>✗</>',
            };
            $io->writeln(" {$mark} {$check->title}");
            if ($check->detail !== '' && $check->status !== Check::OK) {
                $io->writeln('   <fg=gray>' . \Symfony\Component\Console\Formatter\OutputFormatter::escape($check->detail) . '</>');
            }
        }
        $io->newLine();
        // Missing PHP versions or extensions: offer to install them, then check again.
        if (($doctor->missingPhp !== [] || $doctor->missingExtensions !== []) && !$this->installed && ($input->isInteractive() || $input->getOption('install-php'))) {
            $io->section('Install what is missing');
            $installer = new \Gradus\Setup\PhpInstaller();
            if (PhpInstallCommand::offer($io, $input, $installer, $installer->plan($doctor->missingPhp, $doctor->extensionsToInstall()), (bool) $input->getOption('install-php'))) {
                $this->installed = true;
                $io->writeln('Checking again…');

                return $this->execute($input, $output);
            }
        }
        // Pending migrations on a working copy: offer to run them on its database, then check again.
        if ($doctor->pendingMigrations > 0 && $doctor->appBinary !== null && $this->offerMigrations && \Gradus\Setup\WorkingCopies::isCopy($path)
            && ($input->isInteractive() || $input->getOption('migrate'))) {
            $this->offerMigrations = false;
            $io->section('Pending migrations');
            $database = (string) ((Doctor::readEnv("{$path}/.env") ?? [])['DB_DATABASE'] ?? 'its database');
            if ((new \Gradus\Setup\Migrations($path, $doctor->appBinary))->offer($io, $input, $doctor->pendingMigrations, $database, (bool) $input->getOption('migrate'))) {
                $io->writeln('upgrade records the baseline again before any change, with the new tables. Checking again…');

                return $this->execute($input, $output);
            }
        }
        if ($failed > 0) {
            $io->error("Not ready: {$failed} problem(s) to fix" . ($warned > 0 ? ", {$warned} warning(s)" : '') . '.');

            return self::FAILURE;
        }
        $warned > 0
            ? $io->warning("Ready, with {$warned} warning(s) worth a look.")
            : $io->success('Ready to upgrade.');

        return self::SUCCESS;
    }
}
