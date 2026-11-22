<?php

declare(strict_types=1);

namespace LaravelUpgrader\Audit;

use LaravelUpgrader\Project\Project;

final class AuditResult
{
    public ?RiskAssessment $risk = null;
    /** @var list<\LaravelUpgrader\Upgrade\Decision\Decision> choices the upgrade will ask the owner for, known before it starts */
    public array $decisions = [];

    /**
     * @param list<UpgradeStep> $steps
     * @param array<string, PackageVerdict> $packages
     * @param list<string> $notes
     */
    public function __construct(
        public readonly Project $project,
        public readonly string $currentPhp,
        public readonly bool $phpWasAssumed,
        public readonly int $targetLaravel,
        public readonly string $targetPhp,
        public readonly array $steps,
        public readonly array $packages,
        public readonly ?SecurityReport $security,
        public readonly array $notes,
    ) {
    }
}
