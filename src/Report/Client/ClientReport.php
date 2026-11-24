<?php

declare(strict_types=1);

namespace Lockstep\Report\Client;

use Lockstep\Audit\AuditResult;
use Lockstep\Audit\PackageVerdict;
use Lockstep\Audit\RiskAssessment;
use Lockstep\Audit\SecurityScanner;
use Lockstep\Data\VersionCatalog;
use Lockstep\Estimate\Estimate;

/**
 * A report for non-technical readers (the app owner, a manager, a client):
 * what the risk is, why it matters, what the work is and what it costs.
 * Technical detail goes to an appendix. Rendered as print-ready HTML,
 * which PdfRenderer turns into a PDF.
 */
final class ClientReport
{
    private const MAX_SERIOUS_ADVISORIES = 25;

    /** @var array<string, mixed> */
    private array $t;

    public function __construct(
        private readonly VersionCatalog $catalog,
        private readonly ClientReportOptions $options,
    ) {
        $this->t = require __DIR__ . "/lang/{$options->lang}.php";
    }

    public function render(AuditResult $audit, ?Estimate $estimate, \DateTimeImmutable $date): string
    {
        $project = $audit->project;
        $projectName = $this->options->projectName ?? basename($project->path);
        $level = RiskAssessment::level($audit->risk?->urgency ?? 0);

        $html = [];
        $html[] = '<!doctype html><html lang="' . $this->options->lang . '"><head><meta charset="utf-8"><title>' . $this->e($this->tr('title')) . '</title>';
        $html[] = '<style>' . self::css() . '</style></head><body>';

        $html[] = $this->header();
        $html[] = '<h1>' . $this->e($this->tr('title')) . '</h1>';
        $html[] = '<p class="subtitle">' . $this->e($this->tr('subtitle', ['project' => $projectName])) . '</p>';

        $meta = [];
        if ($this->options->preparedFor) {
            $meta[] = [$this->tr('prepared_for'), $this->options->preparedFor];
        }
        if ($this->options->preparedBy) {
            $meta[] = [$this->tr('prepared_by'), $this->options->preparedBy];
        }
        $meta[] = [$this->tr('date'), $this->date($date)];
        $html[] = '<table class="meta">';
        foreach ($meta as [$label, $value]) {
            $html[] = '<tr><th>' . $this->e($label) . '</th><td>' . $this->e($value) . '</td></tr>';
        }
        $html[] = '</table>';

        // Summary
        $html[] = '<h2>' . $this->e($this->tr('summary_heading')) . '</h2>';
        $html[] = '<table class="verdict ' . $level . '"><tr>';
        $html[] = '<td class="badge"><span class="badge-label">' . $this->e($this->tr('urgency_label')) . '</span><br><span class="badge-value">' . $this->e($this->tr("level.{$level}")) . '</span></td>';
        $html[] = '<td class="verdict-text">' . $this->e($this->tr("urgency_text.{$level}")) . '</td>';
        $html[] = '</tr></table>';
        $html[] = '<ul class="findings">';
        foreach ($this->findings($audit) as $finding) {
            $html[] = '<li>' . $this->e($finding) . '</li>';
        }
        $html[] = '</ul>';

        // Why
        $html[] = '<h2>' . $this->e($this->tr('why_heading')) . '</h2><ul>';
        foreach ($this->t['why'] as $reason) {
            $html[] = '<li>' . $this->e($reason) . '</li>';
        }
        $html[] = '</ul>';

        // Plan and estimate (with --estimate): its own page, so it can be read (or forwarded) as the quote.
        $html[] = '<h2 class="page-break">' . $this->e($this->tr('plan_heading')) . '</h2>';
        if ($audit->steps === []) {
            $html[] = '<p>' . $this->e($this->tr('plan_none')) . '</p>';
        } else {
            $html[] = '<p>' . $this->e($this->tr('plan_intro')) . '</p>';
            $html[] = '<p><strong>' . $this->e($this->tr('plan_target', [
                'laravel' => (string) $audit->targetLaravel,
                'php' => $audit->targetPhp,
                'until' => $this->date(new \DateTimeImmutable($this->supportedUntil($audit))),
            ])) . '</strong></p>';
            if ($estimate !== null) {
                $html[] = $this->estimateTable($estimate);
            }
        }

        $html[] = $this->appendix($audit);
        $html[] = '</body></html>';

        return implode("\n", $html);
    }

    public function footerText(): string
    {
        return $this->tr('footer');
    }

    private function header(): string
    {
        $logo = '';
        if ($this->options->logoPath !== null) {
            $mime = mime_content_type($this->options->logoPath) ?: 'image/png';
            $logo = '<img class="logo" src="data:' . $mime . ';base64,' . base64_encode((string) file_get_contents($this->options->logoPath)) . '" alt="">';
        }
        $company = $this->options->preparedBy ? '<span class="company">' . $this->e($this->options->preparedBy) . '</span>' : '';
        if ($logo === '' && $company === '') {
            return '';
        }

        return '<table class="header"><tr><td>' . $logo . '</td><td class="right">' . $company . '</td></tr></table>';
    }

    /** @return list<string> */
    private function findings(AuditResult $audit): array
    {
        $project = $audit->project;
        $today = new \DateTimeImmutable('today');
        $findings = [];

        $laravel = $this->catalog->laravel($project->laravelMajor);
        $laravelUntil = new \DateTimeImmutable($laravel['security_until']);
        $findings[] = $this->tr($laravelUntil < $today ? 'finding.laravel_eol' : 'finding.laravel_ok', [
            'version' => (string) $project->laravelMajor,
            'date' => $this->date($laravelUntil),
        ]);

        if ($php = $this->catalog->php($audit->currentPhp)) {
            $phpUntil = new \DateTimeImmutable($php['security_until']);
            $findings[] = $this->tr($phpUntil < $today ? 'finding.php_eol' : 'finding.php_ok', [
                'version' => $audit->currentPhp,
                'date' => $this->date($phpUntil),
            ]);
        }

        if ($audit->security !== null) {
            $counts = $audit->security->production($project->devOnlyPackages)->countBySeverity();
            $total = array_sum($counts);
            $findings[] = $total === 0
                ? $this->tr('finding.no_vulns')
                : $this->tr('finding.vulns', ['total' => (string) $total, 'critical' => (string) $counts['critical'], 'high' => (string) $counts['high']]);
        }

        if ($project->realTestCount === 0 && $audit->steps !== []) {
            $findings[] = $this->tr('finding.no_tests');
        }

        return $findings;
    }

    private function estimateTable(Estimate $estimate): string
    {
        $rate = $this->options->hourlyRate;
        $html = ['<table class="estimate"><thead><tr>'];
        $html[] = '<th>' . $this->e($this->tr('col.activity')) . '</th><th class="num">' . $this->e($this->tr('col.hours')) . '</th>';
        if ($rate !== null) {
            $html[] = '<th class="num">' . $this->e($this->tr('col.amount')) . '</th>';
        }
        $html[] = '</tr></thead><tbody>';

        foreach ($estimate->phases as $phase) {
            $html[] = '<tr><td>' . $this->e($this->tr("phase.{$phase->key}", array_map('strval', $phase->params))) . '</td>';
            $html[] = '<td class="num">' . $this->hours($phase->minHours, $phase->maxHours) . '</td>';
            if ($rate !== null) {
                $html[] = '<td class="num">' . $this->money($phase->minHours * $rate, $phase->maxHours * $rate) . '</td>';
            }
            $html[] = '</tr>';
        }

        $html[] = '</tbody><tfoot><tr><td>' . $this->e($this->tr('total')) . '</td>';
        $html[] = '<td class="num">' . $this->hours($estimate->minHours(), $estimate->maxHours()) . '</td>';
        if ($rate !== null) {
            $html[] = '<td class="num">' . $this->money($estimate->minHours() * $rate, $estimate->maxHours() * $rate) . '</td>';
        }
        $html[] = '</tr></tfoot></table>';

        $note = $this->tr('estimate_note') . ($rate !== null ? ' ' . $this->tr('vat_note') : '');
        $html[] = '<p class="note">' . $this->e($note) . '</p>';

        return implode('', $html);
    }

    private function appendix(AuditResult $audit): string
    {
        $project = $audit->project;
        $html = ['<div class="page-break"></div>'];
        $html[] = '<h2>' . $this->e($this->tr('appendix_heading')) . '</h2>';
        $html[] = '<p class="note">' . $this->e($this->tr('appendix_intro')) . '</p>';

        $html[] = '<table class="meta">';
        $html[] = '<tr><th>' . $this->e($this->tr('tech.current')) . '</th><td>Laravel ' . $this->e($project->laravelInstalled ?? $project->laravelConstraint) . ' · PHP ' . $this->e($audit->currentPhp) . '</td></tr>';
        $html[] = '<tr><th>' . $this->e($this->tr('tech.target')) . '</th><td>Laravel ' . $audit->targetLaravel . ' · PHP ' . $this->e($audit->targetPhp) . '</td></tr>';
        $html[] = '</table>';

        $toChange = array_filter($audit->packages, static fn (PackageVerdict $v) => $v->status !== PackageVerdict::OK);
        if ($toChange !== []) {
            $html[] = '<h3>' . $this->e($this->tr('tech.packages')) . '</h3><table class="data"><thead><tr>';
            foreach (['col.package', 'col.installed', 'col.compatible', 'col.action'] as $col) {
                $html[] = '<th>' . $this->e($this->tr($col)) . '</th>';
            }
            $html[] = '</tr></thead><tbody>';
            foreach ($toChange as $verdict) {
                $html[] = '<tr><td class="mono">' . $this->e($verdict->dependency->name) . '</td>'
                    . '<td>' . $this->e($verdict->dependency->installed ?? $verdict->dependency->constraint) . '</td>'
                    . '<td>' . $this->e($verdict->bestVersion ?? '—') . '</td>'
                    . '<td>' . $this->e($this->tr("status.{$verdict->status}")) . '</td></tr>';
            }
            $html[] = '</tbody></table>';
        }

        if ($audit->security !== null && $audit->security->advisories !== []) {
            $html[] = '<h3>' . $this->e($this->tr('tech.vulns')) . '</h3><table class="data"><thead><tr><th>' . $this->e($this->tr('col.package')) . '</th>';
            foreach (SecurityScanner::SEVERITIES as $severity) {
                $html[] = '<th class="num">' . $this->e($this->tr("severity.{$severity}")) . '</th>';
            }
            $html[] = '</tr></thead><tbody>';
            $hasDev = false;
            foreach ($audit->security->byPackage() as $package => $counts) {
                $dev = in_array($package, $project->devOnlyPackages, true);
                $hasDev = $hasDev || $dev;
                $html[] = '<tr><td class="mono">' . $this->e($package) . ($dev ? ' *' : '') . '</td>';
                foreach ($counts as $severity => $count) {
                    $html[] = '<td class="num' . ($count > 0 && in_array($severity, ['critical', 'high'], true) ? ' sev-' . $severity : '') . '">' . ($count ?: '·') . '</td>';
                }
                $html[] = '</tr>';
            }
            $html[] = '</tbody></table>';
            if ($hasDev) {
                $html[] = '<p class="note">' . $this->e($this->tr('dev_note')) . '</p>';
            }

            $serious = array_values(array_filter($audit->security->advisories, static fn ($a) => in_array($a->severity, ['critical', 'high'], true)));
            usort($serious, static fn ($a, $b) => [$a->severity !== 'critical', $a->package] <=> [$b->severity !== 'critical', $b->package]);
            if ($serious !== []) {
                $html[] = '<h3>' . $this->e($this->tr('tech.serious')) . '</h3><table class="data"><tbody>';
                foreach (array_slice($serious, 0, self::MAX_SERIOUS_ADVISORIES) as $advisory) {
                    $html[] = '<tr><td class="sev-' . $advisory->severity . '">' . $this->e($this->tr("severity.{$advisory->severity}")) . '</td>'
                        . '<td class="mono">' . $this->e($advisory->package) . '</td>'
                        . '<td>' . $this->e(($advisory->cve ? "{$advisory->cve}: " : '') . preg_replace('/^CVE-\d+-\d+:\s*/', '', $advisory->title)) . '</td></tr>';
                }
                $html[] = '</tbody></table>';
                if (count($serious) > self::MAX_SERIOUS_ADVISORIES) {
                    $html[] = '<p class="note">' . $this->e($this->tr('and_more', ['count' => (string) (count($serious) - self::MAX_SERIOUS_ADVISORIES)])) . '</p>';
                }
            }
        }

        return implode('', $html);
    }

    /** The target stack is only as supported as its shortest-lived part. */
    private function supportedUntil(AuditResult $audit): string
    {
        $dates = [$this->catalog->laravel($audit->targetLaravel)['security_until']];
        if ($php = $this->catalog->php($audit->targetPhp)) {
            $dates[] = $php['security_until'];
        }

        return min($dates);
    }

    /** @param array<string, string> $params */
    private function tr(string $key, array $params = []): string
    {
        $text = $this->t[$key] ?? $key;
        foreach ($params as $name => $value) {
            $text = str_replace(":{$name}", $value, $text);
        }

        return $text;
    }

    private function date(\DateTimeImmutable $date): string
    {
        $month = $this->t['months'][(int) $date->format('n') - 1];

        return $this->options->lang === 'en'
            ? "{$month} {$date->format('j')}, {$date->format('Y')}"
            : "{$date->format('j')} {$month} {$date->format('Y')}";
    }

    private function number(float $value, int $decimals = 0): string
    {
        [$decimal, $thousands] = $this->t['number'];

        return number_format($value, $decimals, $decimal, $thousands);
    }

    private function hours(float $min, float $max): string
    {
        $format = fn (float $h) => $this->number($h, fmod($h, 1.0) === 0.0 ? 0 : 1);

        return $min === $max ? $format($min) . ' h' : $this->tr('hours', ['min' => $format($min), 'max' => $format($max)]);
    }

    private function money(float $min, float $max): string
    {
        $format = fn (float $v) => $this->options->lang === 'en'
            ? $this->options->currency . $this->number($v)
            : $this->number($v) . ' ' . $this->options->currency;

        return $min === $max ? $format($min) : $format($min) . '–' . $format($max);
    }

    private function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** Kept to what dompdf supports: tables for layout, no flexbox or grid. */
    private static function css(): string
    {
        return <<<'CSS'
            @page { margin: 2cm 1.8cm 2.2cm 1.8cm; }
            body { font-family: "DejaVu Sans", sans-serif; font-size: 9.5pt; color: #1d2433; line-height: 1.45; }
            h1 { font-size: 20pt; color: #16325c; margin: 0 0 2pt 0; }
            h2 { font-size: 13pt; color: #16325c; margin: 18pt 0 6pt 0; padding-bottom: 3pt; border-bottom: 1px solid #d5dbe5; }
            h3 { font-size: 10.5pt; color: #16325c; margin: 14pt 0 4pt 0; }
            p { margin: 0 0 6pt 0; }
            ul { margin: 0 0 6pt 0; padding-left: 14pt; }
            li { margin-bottom: 4pt; }
            .subtitle { font-size: 12pt; color: #4a5568; margin-bottom: 10pt; }
            table { border-collapse: collapse; width: 100%; }
            .header { margin-bottom: 18pt; }
            .header td { vertical-align: middle; }
            .header .right { text-align: right; }
            .logo { max-height: 42pt; max-width: 160pt; }
            .company { font-size: 11pt; font-weight: bold; color: #16325c; }
            .meta th { text-align: left; width: 32%; color: #4a5568; font-weight: normal; padding: 2pt 0; }
            .meta td { padding: 2pt 0; }
            .verdict { margin: 4pt 0 10pt 0; border-radius: 4pt; }
            .verdict td { padding: 10pt 12pt; vertical-align: middle; }
            .verdict .badge { width: 28%; text-align: center; color: #fff; }
            .badge-label { font-size: 8pt; text-transform: uppercase; letter-spacing: 0.5pt; }
            .badge-value { font-size: 17pt; font-weight: bold; }
            .verdict-text { font-size: 11pt; font-weight: bold; }
            .verdict.high .badge { background: #b42318; }
            .verdict.high .verdict-text { background: #fef3f2; color: #7a271a; }
            .verdict.medium .badge { background: #b54708; }
            .verdict.medium .verdict-text { background: #fffaeb; color: #7a2e0e; }
            .verdict.low .badge { background: #067647; }
            .verdict.low .verdict-text { background: #ecfdf3; color: #054f31; }
            .estimate { margin: 8pt 0 6pt 0; }
            .estimate th, .data th { background: #16325c; color: #fff; text-align: left; padding: 5pt 6pt; font-weight: bold; font-size: 8.5pt; }
            .estimate td, .data td { padding: 5pt 6pt; border-bottom: 1px solid #e2e7ef; vertical-align: top; }
            .estimate tfoot td { font-weight: bold; border-top: 2px solid #16325c; border-bottom: none; background: #f2f5f9; }
            .data td { font-size: 8.5pt; }
            .num { text-align: right; white-space: nowrap; }
            .mono { font-family: "DejaVu Sans Mono", monospace; font-size: 8pt; }
            .sev-critical { color: #b42318; font-weight: bold; }
            .sev-high { color: #b54708; font-weight: bold; }
            .note { font-size: 8.5pt; color: #4a5568; }
            .page-break { page-break-before: always; }
            CSS;
    }
}
