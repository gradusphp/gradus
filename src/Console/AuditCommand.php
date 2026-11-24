<?php

declare(strict_types=1);

namespace Lockstep\Console;

use Lockstep\Audit\Auditor;
use Lockstep\Audit\PackageCompatibility;
use Lockstep\Audit\SecureReleaseChecker;
use Lockstep\Audit\SecurityScanner;
use Lockstep\Data\VersionCatalog;
use Lockstep\Estimate\EffortEstimator;
use Lockstep\Report\Client\ClientReport;
use Lockstep\Report\Client\ClientReportOptions;
use Lockstep\Report\Client\PdfRenderer;
use Lockstep\Project\ProjectInspector;
use Lockstep\Report\ConsoleReport;
use Lockstep\Report\JsonReport;
use Lockstep\Report\MarkdownReport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\HttpClient\HttpClient;

#[AsCommand(name: 'audit', description: 'Analyse a Laravel project (read-only): upgrade plan, package compatibility, known vulnerabilities, risk.')]
final class AuditCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addArgument('path', InputArgument::OPTIONAL, 'Path to the Laravel project', '.')
            ->addOption('php', null, InputOption::VALUE_REQUIRED, 'The PHP version production runs today (e.g. 8.1), not the one to reach. Optional but recommended: without it, the lowest composer.json allows')
            ->addOption('target', null, InputOption::VALUE_REQUIRED, 'Target Laravel major. Default: latest')
            ->addOption('target-php', null, InputOption::VALUE_REQUIRED, 'Final PHP version (e.g. 8.4), if not the newest the target supports. Must still receive security fixes')
            ->addOption('format', 'f', InputOption::VALUE_REQUIRED, 'console, json, markdown, or a client report: pdf, html', 'console')
            ->addOption('output', 'o', InputOption::VALUE_REQUIRED, 'Write the report to this file instead of stdout')
            ->addOption('allow-insecure-intermediate', null, InputOption::VALUE_NONE, 'Plan every Laravel major as its own step, even those Composer blocks because all their releases have known vulnerabilities (sandbox only)')
            ->addOption('no-security', null, InputOption::VALUE_NONE, 'Skip `composer audit` (fully offline except Packagist package lookups)')
            // Client report (pdf/html): plain language, for the app owner or the end client.
            ->addOption('lang', null, InputOption::VALUE_REQUIRED, 'Client report language: ' . implode(', ', ClientReportOptions::LANGUAGES), 'en')
            ->addOption('prepared-by', null, InputOption::VALUE_REQUIRED, 'Your company or name, shown in the header')
            ->addOption('client', null, InputOption::VALUE_REQUIRED, 'The client the report is for')
            ->addOption('project-name', null, InputOption::VALUE_REQUIRED, 'Application name to show (default: folder name)')
            ->addOption('logo', null, InputOption::VALUE_REQUIRED, 'Logo image (PNG/JPG) for the header')
            ->addOption('estimate', null, InputOption::VALUE_NONE, 'Add the effort estimate (hours per phase) to the pdf, html and json reports; off by default')
            ->addOption('rate', null, InputOption::VALUE_REQUIRED, 'Hourly rate: adds amounts to the estimate (implies --estimate)')
            ->addOption('currency', null, InputOption::VALUE_REQUIRED, 'Currency symbol for amounts', '€')
            ->addOption('estimate-config', null, InputOption::VALUE_REQUIRED, 'Your own effort coefficients (same shape as data/estimate.json; implies --estimate)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        \Lockstep\Setup\WorkingCopies::redirect($input, $output);
        $io = new SymfonyStyle($input, $output);
        $format = (string) $input->getOption('format');
        if (!in_array($format, ['console', 'json', 'markdown', 'pdf', 'html'], true)) {
            $io->error("Unknown format '{$format}'. Use console, json, markdown, pdf or html.");

            return self::INVALID;
        }

        try {
            $estimator = $input->getOption('estimate-config')
                ? EffortEstimator::fromFile((string) $input->getOption('estimate-config'))
                : EffortEstimator::default();
            $clientOptions = new ClientReportOptions(
                lang: (string) $input->getOption('lang'),
                preparedBy: $input->getOption('prepared-by'),
                preparedFor: $input->getOption('client'),
                logoPath: $input->getOption('logo'),
                hourlyRate: $input->getOption('rate') !== null ? (float) str_replace(',', '.', (string) $input->getOption('rate')) : null,
                currency: (string) $input->getOption('currency'),
                projectName: $input->getOption('project-name'),
            );
        } catch (\InvalidArgumentException | \JsonException $e) {
            $io->error($e->getMessage());

            return self::INVALID;
        }

        $php = $input->getOption('php');
        if ($php !== null && !preg_match('/^\d+\.\d+$/', (string) $php)) {
            $io->error("--php expects a minor version such as 8.3, got '{$php}'.");

            return self::INVALID;
        }

        $http = HttpClient::create(['headers' => ['User-Agent' => 'lockstep/' . Application::VERSION], 'timeout' => 30]);
        $catalog = VersionCatalog::default();
        $auditor = new Auditor(
            $catalog,
            new ProjectInspector(),
            new PackageCompatibility($http),
            $input->getOption('no-security') ? null : new SecurityScanner(),
            new SecureReleaseChecker($http),
        );

        try {
            $result = $auditor->audit(
                (string) $input->getArgument('path'),
                $php,
                $input->getOption('target') !== null ? (int) $input->getOption('target') : null,
                allowInsecureIntermediate: (bool) $input->getOption('allow-insecure-intermediate'),
                targetPhp: $input->getOption('target-php') !== null ? (string) $input->getOption('target-php') : null,
            );
        } catch (\InvalidArgumentException | \RuntimeException $e) {
            $io->error($e->getMessage());

            return self::FAILURE;
        }

        if ($format === 'console' && $input->getOption('output') === null) {
            (new ConsoleReport())->render($result, $io);

            return self::SUCCESS;
        }

        // The estimate only when asked for: a report is often shown to a client before any quote is agreed.
        $withEstimate = $input->getOption('estimate') || $input->getOption('rate') !== null || $input->getOption('estimate-config') !== null;
        $estimate = $withEstimate ? $estimator->estimate($result) : null;

        if (in_array($format, ['pdf', 'html'], true)) {
            $report = new ClientReport($catalog, $clientOptions);
            $html = $report->render($result, $estimate, new \DateTimeImmutable('today'));
            $content = $format === 'pdf' ? (new PdfRenderer())->render($html, $report->footerText()) : $html;
            $file = $input->getOption('output') ?? sprintf('upgrade-report-%s.%s', basename($result->project->path), $format);
            file_put_contents((string) $file, $content);
            $io->success("Client report written to {$file}");

            return self::SUCCESS;
        }

        $content = match ($format) {
            'json' => (new JsonReport())->render($result, $estimate),
            default => (new MarkdownReport())->render($result, new \DateTimeImmutable()),
        };

        if ($file = $input->getOption('output')) {
            file_put_contents((string) $file, $content);
            $io->success("Report written to {$file}");
        } else {
            $output->write($content, false, OutputInterface::OUTPUT_RAW);
        }

        return self::SUCCESS;
    }
}
