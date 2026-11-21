<?php

declare(strict_types=1);

namespace LaravelUpgrader\Upgrade\Rule;

use LaravelUpgrader\Upgrade\StepContext;

/**
 * A deterministic change that keeps the app's behavior across an upgrade. Each rule that changes
 * something becomes its own commit, so a regression can be traced to a single rule.
 */
interface CodeRule
{
    /** Short id, e.g. "carbon3-diff-in". */
    public function id(): string;

    /** Commit message title. */
    public function title(): string;

    public function appliesTo(StepContext $step): bool;

    public function apply(string $projectPath, StepContext $step): RuleOutcome;
}
