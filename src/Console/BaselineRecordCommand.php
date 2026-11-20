<?php

declare(strict_types=1);

namespace LaravelUpgrader\Console;

use LaravelUpgrader\Baseline\RouteDiscovery;
use LaravelUpgrader\Baseline\Snapshot;
use LaravelUpgrader\Project\ProjectInspector;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'baseline:record', description: 'Record how the app behaves today (routes and GET responses), to compare after each upgrade step.')]
final class BaselineRecordCommand extends BaselineCommand
{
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
            $routes = (new RouteDiscovery((string) $input->getOption('php-binary')))->discover($project->path);
            $login = $this->loginConfig($input);
            $recorder = $this->recorder($input, $this->authenticate($login, (string) $url, $input, $io));
        } catch (\InvalidArgumentException | \RuntimeException $e) {
            $io->error($e->getMessage());

            return self::FAILURE;
        }

        $io->writeln(sprintf('Found <options=bold>%d</> routes. Recording GET responses from %s …', count($routes), $url));
        $progress = $io->createProgressBar();
        $baseline = $recorder->record($routes, (string) $url, $project->laravelInstalled, static fn (Snapshot $s) => $progress->advance(), $login);
        $progress->finish();
        $io->newLine(2);

        $dir = $this->baselineDir($input);
        $baseline->save($dir);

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
        if ($failed > 0) {
            $io->warning("{$failed} request(s) failed without an HTTP response. Is the app running at {$url}?");
        }
        if (($byStatus['3xx'] ?? 0) > count($baseline->snapshots) / 2) {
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
