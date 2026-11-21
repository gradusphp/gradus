<?php

declare(strict_types=1);

namespace LaravelUpgrader\Console;

use LaravelUpgrader\Data\CatalogSynchronizer;
use LaravelUpgrader\Data\VersionCatalog;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\HttpClient\HttpClient;

#[AsCommand(name: 'data:sync', description: 'Refresh data/versions.json (Laravel and PHP release cycles) from endoflife.date.')]
final class DataSyncCommand extends Command
{
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $file = VersionCatalog::writableFile();
        $current = is_file($file) ? $file : VersionCatalog::bundledFile();
        $old = json_decode((string) @file_get_contents($current), true);

        $http = HttpClient::create(['headers' => ['User-Agent' => 'laravel-upgrader/' . Application::VERSION], 'timeout' => 30]);
        $data = (new CatalogSynchronizer($http))->build();
        @mkdir(dirname($file), 0755, true);
        file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

        $newCycles = [];
        foreach (['laravel' => 'Laravel', 'php' => 'PHP'] as $key => $label) {
            foreach (array_diff_key($data[$key], $old[$key] ?? []) as $cycle => $_) {
                $newCycles[] = "{$label} {$cycle}";
            }
        }

        $io->success('Catalog updated: ' . count($data['laravel']) . ' Laravel and ' . count($data['php']) . " PHP cycles ({$file}).");
        if ($old !== null && $newCycles !== []) {
            $io->warning('New release cycles: ' . implode(', ', $newCycles) . '. Upgrade recipes may need to be added.');
        }

        return self::SUCCESS;
    }
}
