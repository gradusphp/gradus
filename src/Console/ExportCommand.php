<?php

declare(strict_types=1);

namespace Gradus\Console;

use Gradus\Setup\WorkingCopies;
use Gradus\Upgrade\Shell;
use Gradus\Upgrade\UpgradeFailed;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Writes the upgraded app out of the working copy: the files of the upgrade branch in a new folder (no vendor, no
 * .env, nothing git does not keep), and next to it the full diff and a summary of what changed and what was deleted.
 * The way to keep an upgrade when the project has no git, and a handy hand-off for a deploy by file upload. The copy
 * and the project are not changed.
 */
#[AsCommand(name: 'export', description: 'Write the upgraded app into a new folder (the upgrade branch\'s files, no vendor or .env), with the diff and the list of changed and deleted files. For projects without git, or a deploy by upload')]
final class ExportCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addArgument('path', InputArgument::OPTIONAL, 'The working copy (or the project: its copy is found)', '.')
            ->addOption('to', null, InputOption::VALUE_REQUIRED, 'The new folder. Default: <project>-upgraded next to the project')
            ->addOption('branch', null, InputOption::VALUE_REQUIRED, 'The branch to export. Default: the upgrade branch (gradus/laravel-N)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        WorkingCopies::redirect($input, $output);
        $io = new SymfonyStyle($input, $output);
        $shell = new Shell();
        $copy = rtrim((string) (realpath((string) $input->getArgument('path')) ?: $input->getArgument('path')), '/');
        $io->title('Gradus — export');
        $entry = WorkingCopies::entry($copy);
        if ($entry === null || !is_dir("{$copy}/.git")) {
            $io->error("{$copy} is not a working copy made by gradus init.");

            return self::INVALID;
        }
        $git = static fn (array $args) => $shell->run(['git', ...$args], $copy, 120);

        try {
            $branch = (string) ($input->getOption('branch') ?? self::upgradeBranch($git));
            $commit = trim($git(['rev-parse', '--verify', '--quiet', "refs/heads/{$branch}"])->output);
            if ($commit === '') {
                throw new UpgradeFailed("The copy has no branch {$branch}.");
            }
            $base = self::base($git, $branch, (string) ($entry['startBranch'] ?? ''));
            $source = (string) ($entry['source'] ?? '');
            $to = rtrim((string) ($input->getOption('to') ?? (($source !== '' ? $source : $copy) . '-upgraded')), '/');
            self::checkFolder($to, $source, $copy);

            // The branch's files, as git keeps them: what the upgrade made, nothing of the copy's own (.env, vendor).
            $tar = tempnam(sys_get_temp_dir(), 'gradus-export-') . '.tar';
            try {
                $archive = $git(['archive', '--format=tar', '-o', $tar, $commit]);
                if (!$archive->ok()) {
                    throw new UpgradeFailed('git archive failed: ' . $archive->tail());
                }
                @mkdir($to, 0755, true);
                (new \PharData($tar))->extractTo($to, null, true);
            } finally {
                @unlink($tar);
            }

            $diff = $git(['diff', '--binary', $base, $commit])->output;
            file_put_contents("{$to}.diff", $diff);
            $summary = self::summary($git, $base, $commit, $branch, $to, (string) @file_get_contents("{$copy}/.gradus/left-out.txt"));
            file_put_contents("{$to}.md", $summary['text']);
            WorkingCopies::recordExport($copy, $branch, $commit, $to);
        } catch (UpgradeFailed $e) {
            $io->error($e->getMessage());

            return self::FAILURE;
        }

        if (trim($git(['status', '--porcelain', '--untracked-files=no'])->output) !== '') {
            $io->warning('The copy has changes not committed: they are not in the export (commit them, or run upgrade --resume, then export again).');
        }
        $io->success("Exported branch {$branch} ({$summary['commits']} commit(s)) into {$to}");
        $io->writeln([
            "  <info>{$to}</info>        the upgraded app (no vendor/, no .env)",
            "  <info>{$to}.md</info>     what changed: commits, files added, changed and <comment>deleted</comment> ({$summary['deleted']})",
            "  <info>{$to}.diff</info>   the full diff from the project as it was",
            '',
            'Deploying by copying files: also delete on the server the files the summary lists as deleted, and run',
            "composer install --no-dev there{$summary['php']}. Deploy the code before switching the server's PHP.",
            'The copy is kept; gradus cleanup now takes the export as kept and removes it.',
        ]);

        return self::SUCCESS;
    }

    /** The current branch when it is Gradus's, else the newest gradus/laravel-N. */
    private static function upgradeBranch(\Closure $git): string
    {
        $current = trim($git(['rev-parse', '--abbrev-ref', 'HEAD'])->output);
        if (str_starts_with($current, 'gradus/')) {
            return $current;
        }
        $branches = array_filter(explode("\n", trim($git(['for-each-ref', '--format=%(refname:short)', 'refs/heads/gradus/'])->output)));
        usort($branches, static fn (string $a, string $b) => (int) preg_replace('/\D+/', '', $b) <=> (int) preg_replace('/\D+/', '', $a));

        return $branches[0] ?? throw new UpgradeFailed('The copy has no upgrade branch (gradus/laravel-N) yet: run gradus upgrade first, or name one with --branch.');
    }

    /** Where the upgrade started: the branch the copy was made from, else another local branch it grew from. */
    private static function base(\Closure $git, string $branch, string $start): string
    {
        $candidates = $start !== '' ? [$start] : [];
        foreach (array_filter(explode("\n", trim($git(['for-each-ref', '--format=%(refname:short)', 'refs/heads'])->output))) as $b) {
            if (!str_starts_with($b, 'gradus/') && $b !== $branch) {
                $candidates[] = $b;
            }
        }
        foreach (array_unique($candidates) as $candidate) {
            $base = trim($git(['merge-base', $candidate, $branch])->output);
            if ($base !== '') {
                return $base;
            }
        }
        // Only the upgrade branch: its first commit's parent is the project as it was.
        $root = trim((string) strtok($git(['rev-list', '--max-parents=0', $branch])->output, "\n"));

        return $root !== '' ? $root : throw new UpgradeFailed("Where {$branch} started could not be found.");
    }

    private static function checkFolder(string $to, string $source, string $copy): void
    {
        if (is_dir($to) && (glob($to . '/{,.}[!.]*', GLOB_BRACE) ?: []) !== []) {
            throw new UpgradeFailed("{$to} exists and is not empty: export never overwrites. Choose another folder with --to.");
        }
        if (file_exists($to) && !is_dir($to)) {
            throw new UpgradeFailed("{$to} is a file: choose a folder with --to.");
        }
        $real = rtrim((string) (realpath(dirname($to)) ?: dirname($to)), '/') . '/' . basename($to);
        foreach (array_filter([$source, $copy]) as $kept) {
            $kept = rtrim((string) (realpath($kept) ?: $kept), '/');
            if ($real === $kept || str_starts_with($real . '/', $kept . '/') || str_starts_with($kept . '/', $real . '/')) {
                throw new UpgradeFailed("{$to} is inside the project or the copy (or holds them): choose a folder outside both with --to.");
            }
        }
    }

    /** @return array{text: string, commits: int, deleted: int, php: string} */
    private static function summary(\Closure $git, string $base, string $commit, string $branch, string $to, string $leftOut = ''): array
    {
        $commits = array_filter(explode("\n", trim($git(['log', '--reverse', '--format=- %h %s', "{$base}..{$commit}"])->output)));
        $groups = ['A' => [], 'M' => [], 'D' => [], 'R' => []];
        foreach (array_filter(explode("\n", trim($git(['diff', '--name-status', '-M', $base, $commit])->output))) as $line) {
            $parts = explode("\t", $line);
            $kind = substr($parts[0], 0, 1);
            $groups[isset($groups[$kind]) ? $kind : 'M'][] = $kind === 'R' ? "{$parts[1]} → {$parts[2]}" : (string) ($parts[1] ?? '');
        }
        $composer = json_decode($git(['show', "{$commit}:composer.json"])->output, true);
        $php = is_array($composer) && is_string($composer['require']['php'] ?? null) ? " (PHP {$composer['require']['php']})" : '';
        $list = static fn (array $files) => $files === [] ? "None.\n" : implode('', array_map(static fn ($f) => "- `{$f}`\n", $files));
        $text = "# Upgrade exported by Gradus\n\nBranch `{$branch}`, commit `" . substr($commit, 0, 12) . '`, exported ' . date('Y-m-d H:i') . ".\n"
            . "The app is in `" . basename($to) . "/` (no `vendor/`, no `.env`); the full diff in `" . basename($to) . ".diff`.\n\n"
            . "## To deploy by copying files\n\n1. Copy the folder over the app on the server (keep the server's own `.env`, uploads and `storage/`).\n"
            . '2. **Delete on the server the ' . count($groups['D']) . " file(s) listed under Deleted**, and the old name of each renamed file: copying does not remove them.\n"
            . "3. Run `composer install --no-dev --optimize-autoloader` there{$php}, then `php artisan migrate --force` if the upgrade added migrations.\n"
            . "4. Deploy the code first, then switch the server's PHP.\n\n"
            . '## Commits (' . count($commits) . ")\n\n" . implode("\n", $commits) . "\n\n"
            . '## Deleted (' . count($groups['D']) . ")\n\n" . $list($groups['D']) . "\n"
            . '## Renamed (' . count($groups['R']) . ")\n\n" . $list($groups['R']) . "\n"
            . '## Added (' . count($groups['A']) . ")\n\n" . $list($groups['A']) . "\n"
            . '## Changed (' . count($groups['M']) . ")\n\n" . $list($groups['M'])
            // A project without git: what init did not copy is not in the export either, and the server keeps its own.
            . (trim($leftOut) !== '' ? "\n## Never in the copy (left out by init; keep the server's own)\n\n" . implode('', array_map(static fn ($l) => "- {$l}\n", array_filter(explode("\n", trim($leftOut))))) : '');

        return ['text' => $text, 'commits' => count($commits), 'deleted' => count($groups['D']) + count($groups['R']), 'php' => $php];
    }
}
