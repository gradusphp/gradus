<?php

declare(strict_types=1);

namespace LaravelUpgrader\Upgrade\Decision;

use LaravelUpgrader\Upgrade\UpgradeFailed;

/** The run stops for the owner's choice (no answer given, and no terminal to ask in). */
final class NeedsDecision extends UpgradeFailed
{
    public function __construct(public readonly Decision $decision)
    {
        parent::__construct($decision->describe());
    }
}
