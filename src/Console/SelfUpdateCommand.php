<?php

declare(strict_types=1);

namespace Lockstep\Console;

use Lockstep\Setup\SelfUpdater;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\Process;

/**
 * Updates Lockstep itself (the .phar on the PATH) to the latest release, or to a named one, and rolls back. Named
 * self-update because `upgrade` upgrades apps.
 */
#[AsCommand(name: 'self-update', description: 'Update Lockstep itself to the latest release (or --to a given one), checking its SHA-256; --rollback goes back', aliases: ['selfupdate'])]
final class SelfUpdateCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('check', null, InputOption::VALUE_NONE, 'Only say whether a newer release exists')
            ->addOption('to', null, InputOption::VALUE_REQUIRED, 'Install this release instead of the latest (e.g. 0.2.0), also an older one')
            ->addOption('rollback', null, InputOption::VALUE_NONE, 'Go back to the version used before the last update');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $current = Application::VERSION;
        $target = defined('LOCKSTEP_PHAR') ? (string) constant('LOCKSTEP_PHAR') : '';
        if ($target === '' || !is_file($target)) {
            $io->error('This Lockstep runs from its source code, not from lockstep.phar: update it with git pull and composer install.');

            return self::FAILURE;
        }
        $backup = SelfUpdater::backupPath();

        if ($input->getOption('rollback')) {
            if (!is_file($backup)) {
                $io->error('No previous version kept: there was no update yet on this machine.');

                return self::FAILURE;
            }
            $tmp = dirname($target) . '/.lockstep-rollback-' . getmypid() . '.phar';
            if (!@copy($backup, $tmp)) {
                $io->error("Could not write in " . dirname($target) . '.');

                return self::FAILURE;
            }
            $previous = $this->versionOf($tmp) ?? 'the previous version';
            try {
                SelfUpdater::install($tmp, $target, $backup . '.rollback');
            } catch (\RuntimeException $e) {
                $io->error($e->getMessage());

                return self::FAILURE;
            }
            @rename($backup . '.rollback', $backup);
            $io->success("Back to Lockstep {$previous} (was {$current}). Run self-update --rollback again to return.");

            return self::SUCCESS;
        }

        $updater = SelfUpdater::fromEnvironment();
        $wanted = $input->getOption('to') !== null ? ltrim((string) $input->getOption('to'), 'v') : null;
        $mirror = getenv('LOCKSTEP_DOWNLOAD_URL') ?: null;
        if ($wanted === null && $mirror === null) {
            try {
                $latest = $updater->latest();
            } catch (\Throwable $e) {
                $io->error('Could not reach GitHub to find the latest release: ' . $e->getMessage());

                return self::FAILURE;
            }
            if (!SelfUpdater::isNewer($latest, $current)) {
                $io->success("Lockstep {$current} is up to date (latest release: {$latest}).");

                return self::SUCCESS;
            }
            if ($input->getOption('check')) {
                $io->writeln("Lockstep {$latest} is available (you have {$current}). Update with: lockstep self-update");

                return self::SUCCESS;
            }
            $wanted = $latest;
        } elseif ($input->getOption('check')) {
            $io->writeln($wanted !== null ? "--check compares with the latest release; --to installs {$wanted} directly." : "With LOCKSTEP_DOWNLOAD_URL there is no release list to check: run self-update to install what is there.");

            return self::SUCCESS;
        }

        if (!is_writable(dirname($target)) || !is_writable($target)) {
            $io->error("Lockstep is installed in " . dirname($target) . ", which this user cannot write. Run the installer again, or this command as the user who installed it.");

            return self::FAILURE;
        }
        $io->writeln('Downloading Lockstep' . ($wanted !== null ? " {$wanted}" : '') . ' from ' . $updater->baseUrl($mirror !== null ? null : $wanted) . '…');
        try {
            $verified = $updater->download($mirror !== null ? null : $wanted, $target);
        } catch (\Throwable $e) {
            $io->error($e->getMessage());

            return self::FAILURE;
        }
        $io->writeln('Checksum verified.');
        $new = $this->versionOf($verified);
        if ($new === null) {
            @unlink($verified);
            $io->error('The downloaded Lockstep does not start on this PHP (' . PHP_VERSION . '): nothing was changed.');

            return self::FAILURE;
        }
        try {
            SelfUpdater::install($verified, $target, $backup);
        } catch (\RuntimeException $e) {
            $io->error($e->getMessage());

            return self::FAILURE;
        }
        $io->success("Lockstep {$current} → {$new}. The previous version is kept: lockstep self-update --rollback goes back.");
        if ($mirror === null && $wanted !== null) {
            $io->writeln("What changed: https://github.com/" . (getenv('LOCKSTEP_REPO') ?: SelfUpdater::DEFAULT_REPO) . "/releases/tag/v{$wanted}");
        }

        return self::SUCCESS;
    }

    /** The version a phar reports, or null when it does not run. */
    private function versionOf(string $phar): ?string
    {
        $process = new Process([PHP_BINARY, $phar, '--version', '--no-ansi'], null, null, null, 120);
        $process->run();

        return $process->isSuccessful() && preg_match('/lockstep\s+(\S+)/i', $process->getOutput(), $m) ? $m[1] : null;
    }
}
