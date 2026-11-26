<?php

declare(strict_types=1);

namespace Gradus\Report;

use Gradus\Audit\AuditResult;
use Gradus\Audit\PackageVerdict;
use Gradus\Audit\RiskAssessment;
use Symfony\Component\Console\Helper\Helper;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Console\Terminal;

final class ConsoleReport
{
    private const STATUS_LABELS = [
        PackageVerdict::BLOCKED => '<fg=red>blocked</>',
        PackageVerdict::ABANDONED => '<fg=red>abandoned</>',
        PackageVerdict::UNKNOWN => '<fg=yellow>unknown</>',
        PackageVerdict::BUMP => '<fg=yellow>new major</>',
        PackageVerdict::OK => '<fg=green>ok</>',
    ];

    /**
     * A table that fits the terminal: the column of long text ($wrap) wraps inside its cell instead of making every
     * line longer than the window (which the terminal then breaks anywhere).
     *
     * @param list<string> $headers
     * @param list<list<mixed>> $rows
     */
    private static function table(SymfonyStyle $io, array $headers, array $rows, int $wrap): void
    {
        $table = $io->createTable()->setHeaders($headers)->setRows($rows);
        $others = 0;
        foreach (array_keys($headers) as $column) {
            if ($column === $wrap) {
                continue;
            }
            $widest = 0;
            foreach ([$headers, ...$rows] as $row) {
                $widest = max($widest, Helper::width(Helper::removeDecoration($io->getFormatter(), (string) ($row[$column] ?? ''))));
            }
            $others += $widest;
        }
        // Each column takes one space of padding on either side, plus the separators between columns.
        $room = (new Terminal())->getWidth() - $others - 3 * count($headers) - 1;
        if ($room >= 24) {
            $table->setColumnMaxWidth($wrap, $room);
        }
        $table->render();
        $io->newLine();
    }

    public function render(AuditResult $audit, SymfonyStyle $io): void
    {
        $project = $audit->project;
        $risk = $audit->risk;

        $io->title('Gradus — audit');
        $io->definitionList(
            ['Project' => $project->path],
            ['Laravel' => ($project->laravelInstalled ?? $project->laravelConstraint) . " (constraint {$project->laravelConstraint})"],
            ['PHP' => $audit->currentPhp . ($audit->phpWasAssumed ? " <fg=yellow>(assumed from \"{$project->phpConstraint}\"; pass --php to set it)</>" : '')],
            ['Target' => "Laravel {$audit->targetLaravel} on PHP {$audit->targetPhp}"],
            ['Code' => "{$project->phpFileCount} PHP files, {$project->realTestCount} real test file(s)"],
        );

        if ($risk !== null) {
            $io->section('Risk');
            $this->score($io, 'Urgency (security)', $risk->urgency, $risk->urgencyReasons);
            $this->score($io, 'Difficulty (upgrade)', $risk->difficulty, $risk->difficultyReasons);
        }

        $io->section('Upgrade plan');
        if ($audit->steps === []) {
            $io->success('Already on the target versions.');
        } else {
            $rows = [];
            foreach ($audit->steps as $i => $step) {
                $rows[] = [$i + 1, $step->label(), $step->reason];
            }
            self::table($io, ['#', 'Step', 'Why'], $rows, 2);
        }

        $io->section("Packages vs Laravel {$audit->targetLaravel} / PHP {$audit->targetPhp}");
        $verdicts = $audit->packages;
        uasort($verdicts, static fn (PackageVerdict $a, PackageVerdict $b) => array_search($a->status, array_keys(self::STATUS_LABELS), true) <=> array_search($b->status, array_keys(self::STATUS_LABELS), true));
        $rows = [];
        foreach ($verdicts as $verdict) {
            $rows[] = [
                $verdict->dependency->name . ($verdict->dependency->dev ? ' <fg=gray>(dev)</>' : ''),
                $verdict->dependency->installed ?? $verdict->dependency->constraint,
                $verdict->bestVersion ?? '—',
                self::STATUS_LABELS[$verdict->status],
                $verdict->note,
            ];
        }
        self::table($io, ['Package', 'Installed', 'Compatible', 'Status', 'Note'], $rows, 4);

        if ($audit->security !== null) {
            $io->section('Known vulnerabilities (installed versions)');
            $counts = $audit->security->countBySeverity();
            $total = array_sum($counts);
            if ($total === 0) {
                $io->success('No known vulnerabilities.');
            } else {
                $io->writeln(sprintf(
                    '<options=bold>%d</> advisories in %d packages: <fg=red>%d critical</>, <fg=red>%d high</>, <fg=yellow>%d medium</>, %d low, %d unrated',
                    $total, count($audit->security->byPackage()), $counts['critical'], $counts['high'], $counts['medium'], $counts['low'], $counts['unknown'],
                ));
                $devCount = $total - count($audit->security->production($project->devOnlyPackages)->advisories);
                if ($devCount > 0) {
                    $io->writeln("<fg=gray>{$devCount} of them in development-only packages (not deployed).</>");
                }
                $rows = [];
                foreach (array_slice($audit->security->byPackage(), 0, 10, true) as $package => $c) {
                    $dev = in_array($package, $project->devOnlyPackages, true) ? ' <fg=gray>(dev)</>' : '';
                    $rows[] = [$package . $dev, $c['critical'], $c['high'], $c['medium'], $c['low'] + $c['unknown']];
                }
                $io->table(['Package', 'Critical', 'High', 'Medium', 'Low/other'], $rows);
            }
        }

        if ($audit->decisions !== []) {
            $io->section('Decisions the upgrade will ask you');
            foreach ($audit->decisions as $decision) {
                $io->writeln(" <options=bold>{$decision->title}</>");
                $io->writeln("   {$decision->problem}");
                foreach ($decision->options as $option) {
                    $io->writeln(sprintf('   %s %s: %s', $option->id === $decision->recommended ? '<info>*</info>' : '-', $option->id, $option->label));
                }
                $io->writeln("   Recommended: {$decision->recommended} — {$decision->why}");
                $io->newLine();
            }
            $io->writeln(' Answer them up front: gradus upgrade ' . implode(' ', array_map(static fn ($d) => "--decide={$d->id}={$d->recommended}", $audit->decisions)));
        }

        if ($audit->notes !== []) {
            $io->section('Notes');
            $io->listing($audit->notes);
        }
    }

    /** @param list<string> $reasons */
    private function score(SymfonyStyle $io, string $label, int $score, array $reasons): void
    {
        $level = RiskAssessment::level($score);
        $color = ['high' => 'red', 'medium' => 'yellow', 'low' => 'green'][$level];
        $io->writeln(sprintf('<options=bold>%s:</> <fg=%s;options=bold>%d/100 (%s)</>', $label, $color, $score, $level));
        foreach ($reasons as $reason) {
            $io->writeln("  • {$reason}");
        }
        $io->newLine();
    }
}
