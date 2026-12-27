<?php

declare(strict_types=1);

namespace Gradus\Console;

use Gradus\Baseline\Baseline;
use Gradus\Baseline\BaselineComparer;
use Gradus\Baseline\Difference;
use Gradus\Baseline\ResponseNormalizer;
use Gradus\Baseline\RouteDiscovery;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'baseline:compare', description: 'Compare the app\'s current behavior with the recorded baseline. Exit code 1 when something broke.')]
final class BaselineCompareCommand extends BaselineCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this
            ->addOption('json', null, InputOption::VALUE_NONE, 'Machine-readable output (for CI and agents)')
            ->addOption('show-info', null, InputOption::VALUE_NONE, 'Also list informational differences (added routes, package routes)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $baseline = Baseline::load($this->baselineDir($input));
            $url = (string) ($input->getOption('url') ?? $baseline->baseUrl);
            $path = rtrim(realpath((string) $input->getArgument('path')) ?: (string) $input->getArgument('path'), '/');
            $routes = (new RouteDiscovery(\Gradus\Setup\WorkingCopies::phpBinary($path, $input->getOption('php-binary'))))->discover($path);
            $this->routes = $baseline->routes;
            // Sign in the same way the baseline was recorded, unless told otherwise.
            $recorder = $this->recorder($input, $this->authenticate($this->loginConfig($input, $baseline->login), $url, $input, $io));
        } catch (\InvalidArgumentException | \RuntimeException $e) {
            $io->error($e->getMessage());

            return self::FAILURE;
        }

        // Re-request exactly the paths in the baseline, so both sides cover the same ground.
        $snapshots = [];
        $bodies = [];
        $done = 0;
        foreach (array_keys($baseline->snapshots) as $requestPath) {
            Activity::progress('Opening the baseline\'s pages', ++$done, count($baseline->snapshots));
            [$snapshots[$requestPath], $bodies[$requestPath]] = $recorder->capture(rtrim($url, '/'), $requestPath);
        }
        Activity::done();

        $differences = (new BaselineComparer(installed: \Gradus\Project\PackageUsages::installedNamespaces($path)))->compare($baseline->renormalized(new ResponseNormalizer()), $routes, $snapshots, $bodies);
        $counts = array_count_values(array_map(static fn (Difference $d) => $d->severity, $differences)) + [Difference::ERROR => 0, Difference::WARNING => 0, Difference::INFO => 0];

        if ($input->getOption('json')) {
            $output->writeln(json_encode([
                'baseline_created_at' => $baseline->createdAt,
                'counts' => $counts,
                'differences' => array_map(static fn (Difference $d) => ['severity' => $d->severity, 'kind' => $d->kind, 'subject' => $d->subject, 'message' => $d->message, 'diff' => $d->diff], $differences),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return $counts[Difference::ERROR] > 0 ? self::FAILURE : self::SUCCESS;
        }

        $io->title('Behavior compared with baseline of ' . $baseline->createdAt);
        $io->writeln(sprintf('%d responses and %d routes checked.', count($snapshots), count($routes)));

        foreach ($differences as $difference) {
            if ($difference->severity === Difference::INFO && !$input->getOption('show-info')) {
                continue;
            }
            $tag = ['error' => '<fg=white;bg=red> ERROR </>', 'warning' => '<fg=black;bg=yellow> CHANGE </>', 'info' => '<fg=gray>info</>'][$difference->severity];
            $io->writeln("\n{$tag} <options=bold>{$difference->subject}</>  {$difference->message}");
            foreach ($difference->diff as $line) {
                $color = match ($line[0] ?? ' ') { '-' => 'red', '+' => 'green', default => 'gray' };
                $io->writeln("    <fg={$color}>" . OutputFormatter::escape($line) . '</>');
            }
        }

        $io->newLine();
        $summary = sprintf('%d error(s), %d change(s) to review, %d info.', $counts[Difference::ERROR], $counts[Difference::WARNING], $counts[Difference::INFO]);
        if ($counts[Difference::ERROR] > 0) {
            $io->error("Behavior broke: {$summary}");

            return self::FAILURE;
        }
        $counts[Difference::WARNING] > 0 ? $io->warning($summary) : $io->success("Same behavior as the baseline. {$summary}");

        return self::SUCCESS;
    }
}
