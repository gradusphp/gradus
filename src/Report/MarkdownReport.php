<?php

declare(strict_types=1);

namespace LaravelUpgrader\Report;

use LaravelUpgrader\Audit\AuditResult;
use LaravelUpgrader\Audit\RiskAssessment;

/** A report meant to be shared: with a team, a client, or attached to a security review. */
final class MarkdownReport
{
    public function render(AuditResult $audit, \DateTimeImmutable $generatedAt): string
    {
        $project = $audit->project;
        $risk = $audit->risk;
        $md = [];

        $md[] = '# Upgrade audit — ' . basename($project->path);
        $md[] = '';
        $md[] = '_Generated ' . $generatedAt->format('Y-m-d H:i') . ' by laravel-upgrader. Read-only: no project file was changed._';
        $md[] = '';
        $md[] = '| | |';
        $md[] = '|---|---|';
        $md[] = '| Laravel | ' . ($project->laravelInstalled ?? $project->laravelConstraint) . ' |';
        $md[] = "| PHP | {$audit->currentPhp}" . ($audit->phpWasAssumed ? ' (assumed)' : '') . ' |';
        $md[] = "| Target | Laravel {$audit->targetLaravel} on PHP {$audit->targetPhp} |";
        $md[] = "| Code | {$project->phpFileCount} PHP files, {$project->realTestCount} real test file(s) |";

        if ($risk !== null) {
            foreach (['Urgency (security)' => [$risk->urgency, $risk->urgencyReasons], 'Difficulty (upgrade)' => [$risk->difficulty, $risk->difficultyReasons]] as $label => [$score, $reasons]) {
                $md[] = '';
                $md[] = "## {$label}: {$score}/100 (" . RiskAssessment::level($score) . ')';
                $md[] = '';
                foreach ($reasons as $reason) {
                    $md[] = "- {$reason}";
                }
            }
        }

        $md[] = '';
        $md[] = '## Upgrade plan';
        $md[] = '';
        foreach ($audit->steps as $i => $step) {
            $md[] = ($i + 1) . ". **{$step->label()}**: {$step->reason}";
        }

        $md[] = '';
        $md[] = "## Packages vs Laravel {$audit->targetLaravel} / PHP {$audit->targetPhp}";
        $md[] = '';
        $md[] = '| Package | Installed | Compatible | Status | Note |';
        $md[] = '|---|---|---|---|---|';
        foreach ($audit->packages as $verdict) {
            $md[] = sprintf(
                '| %s%s | %s | %s | %s | %s |',
                $verdict->dependency->name,
                $verdict->dependency->dev ? ' (dev)' : '',
                $verdict->dependency->installed ?? $verdict->dependency->constraint,
                $verdict->bestVersion ?? '—',
                $verdict->status,
                $verdict->note,
            );
        }

        if ($audit->security !== null) {
            $counts = $audit->security->countBySeverity();
            $md[] = '';
            $md[] = '## Known vulnerabilities';
            $md[] = '';
            $md[] = sprintf('%d advisories: %d critical, %d high, %d medium, %d low, %d unrated.', array_sum($counts), $counts['critical'], $counts['high'], $counts['medium'], $counts['low'], $counts['unknown']);
            $md[] = '';
            $md[] = '| Severity | Package | Advisory |';
            $md[] = '|---|---|---|';
            $advisories = $audit->security->advisories;
            usort($advisories, static fn ($a, $b) => array_search($a->severity, \LaravelUpgrader\Audit\SecurityScanner::SEVERITIES, true) <=> array_search($b->severity, \LaravelUpgrader\Audit\SecurityScanner::SEVERITIES, true));
            foreach ($advisories as $advisory) {
                $title = str_replace('|', '\|', $advisory->cve ? "{$advisory->cve}: {$advisory->title}" : $advisory->title);
                $md[] = "| {$advisory->severity} | {$advisory->package} | " . ($advisory->link ? "[{$title}]({$advisory->link})" : $title) . ' |';
            }
        }

        if ($audit->decisions !== []) {
            $md[] = '## Decisions the upgrade will ask you';
            $md[] = '';
            foreach ($audit->decisions as $decision) {
                $md[] = "### {$decision->title}";
                $md[] = '';
                $md[] = $decision->problem;
                $md[] = '';
                foreach ($decision->options as $option) {
                    $md[] = '- ' . ($option->id === $decision->recommended ? '**' . $option->id . '** (recommended)' : "`{$option->id}`") . ": {$option->label}";
                }
                $md[] = '';
                $md[] = "Recommended because {$decision->why}";
                $md[] = '';
            }
        }

        if ($audit->notes !== []) {
            $md[] = '';
            $md[] = '## Notes';
            $md[] = '';
            foreach ($audit->notes as $note) {
                $md[] = "- {$note}";
            }
        }

        return implode("\n", $md) . "\n";
    }
}
