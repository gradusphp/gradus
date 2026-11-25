<?php

declare(strict_types=1);

namespace Gradus\Console;

use Gradus\Baseline\TestUser;
use Gradus\Setup\CopyCleanup;
use Gradus\Setup\WorkingCopies;
use Gradus\Upgrade\UpgradeFailed;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Removes a working copy made by init (its folder, and the database init created for it), once nothing in it would
 * be lost: every branch's commits are in the project, nothing uncommitted, no stash. The project is only read.
 */
#[AsCommand(name: 'cleanup', description: 'Remove a working copy made by init, and the database init created for it, once its upgrade branch is in the project (or written out with export)')]
final class CleanupCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addArgument('path', InputArgument::OPTIONAL, 'The working copy (or the project: its copy is found)', '.')
            ->addOption('keep-database', null, InputOption::VALUE_NONE, 'Remove the folder only, not the database init created')
            ->addOption('discard-upgrade', null, InputOption::VALUE_NONE, 'Also remove work that is not in the project (commits, changes): it is lost. Asks you to type the folder name');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        WorkingCopies::redirect($input, $output);
        $io = new SymfonyStyle($input, $output);
        $path = rtrim((string) (realpath((string) $input->getArgument('path')) ?: $input->getArgument('path')), '/');
        $io->title('Gradus — cleanup');

        try {
            $cleanup = (new CopyCleanup($path))->inspect();
        } catch (UpgradeFailed $e) {
            $io->error($e->getMessage());

            return self::INVALID;
        }
        $source = $cleanup->source;
        $io->writeln("Working copy: <info>{$path}</info>");
        $io->writeln('Project:      ' . ($source !== null ? "<info>{$source}</info> (only read" . ($cleanup->projectGit ? ')' : '; no git: an upgrade is kept with gradus export)') : '<comment>not found</comment>, so nothing in the copy can be checked as saved'));

        // 1. What would be lost.
        if (!$cleanup->safe()) {
            $io->section('Not in the project yet');
            foreach (array_keys($cleanup->unsaved) as $branch) {
                $io->writeln(" <fg=red>✗</> Branch <info>{$branch}</info> has commits the project does not have");
            }
            if ($cleanup->uncommitted !== []) {
                $io->writeln(' <fg=red>✗</> ' . count($cleanup->uncommitted) . ' file(s) changed and not committed, e.g. ' . implode(', ', array_slice($cleanup->uncommitted, 0, 5)));
            }
            if ($cleanup->stashed) {
                $io->writeln(' <fg=red>✗</> Changes kept in git stash');
            }
            if (!$input->getOption('discard-upgrade')) {
                $io->newLine();
                if ($cleanup->unsaved !== [] && $source !== null && !$cleanup->projectGit) {
                    $io->writeln('To keep the upgrade, write it out of the copy (a new folder; the project is not touched), then run cleanup again:');
                    foreach ($cleanup->unsaved as $command) {
                        $io->writeln("  <info>{$command}</info>");
                    }
                } elseif ($cleanup->unsaved !== [] && $source !== null) {
                    $io->writeln('To keep the upgrade, bring its branch into the project (this only adds the branch: your files and other branches are not touched), then run cleanup again:');
                    $io->writeln("  <info>cd {$source}</info>");
                    foreach ($cleanup->unsaved as $command) {
                        $io->writeln("  <info>{$command}</info>");
                    }
                }
                if ($cleanup->uncommitted !== [] || $cleanup->stashed) {
                    $io->writeln("Commit what is in the copy first (or throw it away with git there), then run cleanup again.");
                }
                $io->error('Nothing was removed: the copy holds work the project does not have. To throw it away on purpose: gradus cleanup --discard-upgrade');

                return self::FAILURE;
            }
        }

        // 2. What goes.
        $io->section('To remove');
        $io->writeln(" - the folder {$path}");
        $dropDatabase = $cleanup->database !== null && !$input->getOption('keep-database');
        if ($dropDatabase) {
            $io->writeln(" - the database <info>{$cleanup->database}</info>, which init created for the copy (the project's own is never touched)");
        } else {
            $io->writeln(' - no database' . ($cleanup->database !== null ? " ({$cleanup->database} is kept: --keep-database)" : ' (init did not create one, or it is a file inside the folder)'));
        }
        $io->writeln(' - the copy\'s entry in ' . (WorkingCopies::registryFile() ?? 'Gradus\'s config'));
        if (!$cleanup->safe()) {
            $io->writeln(' - <fg=red>the work listed above, which is not in the project: it is lost</>');
        }

        if (!$input->isInteractive()) {
            $io->error('cleanup removes things: it asks first, in a terminal. Nothing was removed.');

            return self::FAILURE;
        }
        if (!$cleanup->safe()) {
            $typed = (string) $io->ask('This throws away work that exists only in the copy. Type the folder name (' . basename($path) . ') to confirm');
            if ($typed !== basename($path)) {
                $io->writeln('Not confirmed: nothing was removed.');

                return self::FAILURE;
            }
        } elseif (!$io->confirm('Remove them?', false)) {
            $io->writeln('Nothing was removed.');

            return self::SUCCESS;
        }

        // 3. Removal: the database first (its credentials are in the folder's .env).
        try {
            $testUser = TestUser::load($path);
            if (!$dropDatabase && $testUser !== null) {
                // The test user lives in a database that stays: it goes, so no account with a known password is left.
                try {
                    $php = (string) (WorkingCopies::entry($path)['php'] ?? '');
                    $bin = (new \Gradus\Upgrade\PhpBinaries(new \Gradus\Upgrade\Shell()))->for($php !== '' ? $php : PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION);
                    (new \Gradus\Baseline\TestUserManager($path, $bin))->remove();
                    $io->writeln('Test user ' . TestUser::EMAIL . ' removed from the kept database.');
                } catch (\Throwable $e) {
                    $io->error('The test user ' . TestUser::EMAIL . ' could not be removed from the kept database (' . $e->getMessage() . '): nothing was removed. Run gradus test-user:remove in the copy, then cleanup again.');

                    return self::FAILURE;
                }
            }
            if ($dropDatabase) {
                $cleanup->dropDatabase();
                $io->writeln("Database {$cleanup->database} dropped.");
            }
            $cleanup->removeFolder();
        } catch (UpgradeFailed | \RuntimeException $e) {
            $io->error($e->getMessage());

            return self::FAILURE;
        }
        $io->success("The working copy is gone: {$path}" . ($source !== null ? "\nBack to the project: cd {$source}" : ''));

        return self::SUCCESS;
    }
}
