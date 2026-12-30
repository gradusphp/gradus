<?php

declare(strict_types=1);

namespace Gradus\Console;

use Gradus\Data\VersionCatalog;
use Gradus\Doctor\Doctor;
use Gradus\Setup\InstallPlan;
use Gradus\Setup\PhpInstaller;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Installs PHP versions and extensions with the system's package manager. Either named (php:install 8.1 8.5
 * --ext=redis) or worked out for a working copy (--for: the PHP versions of its plan and the extensions the app needs
 * on each, as doctor finds them). Shows every command first and runs nothing without a yes (or --yes).
 */
#[AsCommand(name: 'php:install', description: 'Install the PHP versions and extensions an upgrade needs, with your package manager (Homebrew, apt, dnf). Shows the commands and asks first')]
final class PhpInstallCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addArgument('versions', InputArgument::IS_ARRAY, 'PHP versions to install, e.g. 8.1 8.5')
            ->addOption('ext', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Extensions to install on those versions: --ext=redis --ext=imagick')
            ->addOption('for', null, InputOption::VALUE_REQUIRED, 'A working copy: install what its upgrade plan needs (missing PHP versions, and the extensions the app uses)')
            ->addOption('php', null, InputOption::VALUE_REQUIRED, 'With --for: the PHP the app runs on today. Default: the one given to init for the copy, else the lowest composer.json allows')
            ->addOption('target-php', null, InputOption::VALUE_REQUIRED, 'With --for: the final PHP, if not the newest one out for six months')
            ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Run the commands without asking')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only show the commands');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $versions = (array) $input->getArgument('versions');
        foreach ($versions as $v) {
            if (!preg_match('/^\d+\.\d+$/', (string) $v)) {
                $io->error("'{$v}' is not a PHP minor version such as 8.1.");

                return self::INVALID;
            }
        }
        $known = VersionCatalog::default()->phpVersions();
        foreach ($versions as $v) {
            if (!in_array($v, $known, true)) {
                $io->error("PHP {$v} is not a released version Gradus knows (" . implode(', ', $known) . '). Refresh the list with data:sync if it is new.');

                return self::INVALID;
            }
        }
        $extensions = [];
        if ($input->getOption('for') !== null) {
            \Gradus\Setup\WorkingCopies::redirect($input, $output, 'for', option: true);
        }
        if (($for = $input->getOption('for')) !== null) {
            if (!is_file("{$for}/composer.json")) {
                $io->error("{$for} is not a PHP project (no composer.json).");

                return self::INVALID;
            }
            $doctor = new Doctor(VersionCatalog::default(), secureReleases: new \Gradus\Audit\SecureReleaseChecker(\Symfony\Component\HttpClient\HttpClient::create(['headers' => ['User-Agent' => 'gradus/' . Application::VERSION], 'timeout' => 30])));
            $doctor->check((string) $for, $input->getOption('php'), null, $input->getOption('target-php'), runApp: false);
            $versions = [...$versions, ...$doctor->missingPhp];
            $extensions = $doctor->extensionsToInstall();
        }
        foreach ((array) $input->getOption('ext') as $ext) {
            foreach ($versions as $v) {
                $extensions[$v][] = (string) $ext;
            }
        }
        if ($versions === [] && $extensions === []) {
            $io->success($for !== null ? 'Every PHP version and extension the upgrade needs is already installed.' : 'Nothing to install: name the versions (php:install 8.1 8.5) or a working copy (--for=<path>).');

            return self::SUCCESS;
        }

        // Versions already here are not installed again, and extensions they have already are left out.
        $installed = [];
        $shell = new \Gradus\Upgrade\Shell();
        foreach (array_unique([...$versions, ...array_keys($extensions)]) as $v) {
            try {
                $installed[$v] = (new \Gradus\Upgrade\PhpBinaries($shell))->for((string) $v);
            } catch (\Throwable) {
                continue;
            }
            $loaded = array_map('strtolower', preg_split('/(?>\r\n|\n|\r)/', $shell->run([$installed[$v], '-m'], sys_get_temp_dir(), 30)->output) ?: []);
            $extensions[$v] = array_values(array_filter($extensions[$v] ?? [], static fn (string $e) => !in_array(strtolower($e), $loaded, true)));
        }
        $extensions = array_filter($extensions);
        $versions = array_values(array_diff($versions, array_keys($installed)));
        if ($versions === [] && $extensions === []) {
            $io->success('Every PHP version and extension asked for is already installed.');

            return self::SUCCESS;
        }
        $installer = new PhpInstaller();
        $plan = $installer->plan($versions, $extensions, $installed);
        if ($input->getOption('dry-run')) {
            self::show($io, $installer, $plan);

            return self::SUCCESS;
        }

        return self::offer($io, $input, $installer, $plan, (bool) $input->getOption('yes')) ? self::SUCCESS : self::FAILURE;
    }

    /** Shows what would be installed and how. */
    public static function show(SymfonyStyle $io, PhpInstaller $installer, InstallPlan $plan): void
    {
        if ($plan->steps !== []) {
            $io->writeln("To install with {$installer->label()}:");
            foreach ($plan->steps as [$why, $command]) {
                $io->writeln("  <info>" . PhpInstaller::display($command) . "</info>   <fg=gray># {$why}</>");
            }
        }
        foreach ($plan->warnings as $line) {
            $io->writeln("  <comment>Before you go on:</comment> {$line}");
        }
        foreach ($plan->manual as $line) {
            $io->writeln("  <comment>By hand:</comment> {$line}");
        }
    }

    /**
     * Shows the plan, asks (unless $yes), runs it. False when nothing was installed or something failed. Used by
     * php:install, and by doctor and init when they find something missing.
     */
    public static function offer(SymfonyStyle $io, InputInterface $input, PhpInstaller $installer, InstallPlan $plan, bool $yes): bool
    {
        self::show($io, $installer, $plan);
        if ($plan->steps === []) {
            return false;
        }
        if (!$yes) {
            if (!$input->isInteractive()) {
                $io->writeln('Run them yourself, or again with --yes.');

                return false;
            }
            if (!$io->confirm('Run these commands now?', false)) {
                return false;
            }
        }
        $ok = $installer->run($plan, static fn (string $line) => $io->writeln($line));
        // The package manager saying yes is not the PHP loading it (a build made for another PHP, a php.ini line that
        // points nowhere): checked.
        if ($ok && ($notLoaded = $plan->notLoaded()) !== []) {
            $io->error(['Installed, but not loaded: ' . implode(', ', $notLoaded) . '.', 'Look at that PHP\'s startup warnings (php -v) and its php.ini.']);

            return false;
        }
        $ok ? $io->success('Installed.' . ($plan->manual !== [] ? ' What is listed "by hand" is still to do.' : '')) : $io->error('The installation stopped: see the output above. Nothing else was changed.');

        return $ok;
    }
}
