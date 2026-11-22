<?php

declare(strict_types=1);

namespace LaravelUpgrader\Report;

use LaravelUpgrader\Audit\AuditResult;
use LaravelUpgrader\Estimate\Estimate;

/** Stable machine-readable output: for CI, dashboards and AI agents driving the tool. */
final class JsonReport
{
    public const SCHEMA_VERSION = 1;

    public function render(AuditResult $audit, ?Estimate $estimate = null): string
    {
        $project = $audit->project;

        $data = [
            'schema' => self::SCHEMA_VERSION,
            'project' => [
                'path' => $project->path,
                'laravel' => ['installed' => $project->laravelInstalled, 'constraint' => $project->laravelConstraint, 'major' => $project->laravelMajor],
                'php' => ['current' => $audit->currentPhp, 'assumed' => $audit->phpWasAssumed, 'constraint' => $project->phpConstraint],
                'php_files' => $project->phpFileCount,
                'real_tests' => $project->realTestCount,
                'legacy_skeleton' => $project->usesLegacySkeleton,
            ],
            'target' => ['laravel' => $audit->targetLaravel, 'php' => $audit->targetPhp],
            'risk' => $audit->risk === null ? null : [
                'urgency' => ['score' => $audit->risk->urgency, 'reasons' => $audit->risk->urgencyReasons],
                'difficulty' => ['score' => $audit->risk->difficulty, 'reasons' => $audit->risk->difficultyReasons],
            ],
            'steps' => array_map(static fn ($s) => ['kind' => $s->kind, 'from' => $s->from, 'to' => $s->to, 'via' => $s->via, 'insecure_target' => $s->insecureTarget, 'reason' => $s->reason], $audit->steps),
            'packages' => array_values(array_map(static fn ($v) => [
                'name' => $v->dependency->name,
                'dev' => $v->dependency->dev,
                'constraint' => $v->dependency->constraint,
                'installed' => $v->dependency->installed,
                'status' => $v->status,
                'compatible_version' => $v->bestVersion,
                'note' => $v->note,
            ], $audit->packages)),
            'security' => $audit->security === null ? null : [
                'counts' => $audit->security->countBySeverity(),
                'advisories' => array_map(static fn ($a) => ['package' => $a->package, 'severity' => $a->severity, 'cve' => $a->cve, 'title' => $a->title, 'link' => $a->link], $audit->security->advisories),
                'abandoned' => $audit->security->abandoned,
            ],
            'estimate' => $estimate === null ? null : [
                'hours' => ['min' => $estimate->minHours(), 'max' => $estimate->maxHours()],
                'phases' => array_map(static fn ($p) => ['key' => $p->key, 'params' => $p->params, 'min' => $p->minHours, 'max' => $p->maxHours], $estimate->phases),
            ],
            'decisions' => array_map(static fn ($d) => $d->toArray(), $audit->decisions),
            'notes' => $audit->notes,
        ];

        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }
}
