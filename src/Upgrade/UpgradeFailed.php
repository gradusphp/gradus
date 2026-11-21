<?php

declare(strict_types=1);

namespace LaravelUpgrader\Upgrade;

/** The upgrade stopped: the branch keeps every commit made so far, and the message says why. */
final class UpgradeFailed extends \RuntimeException
{
    /**
     * @param string $details what an agent (or a person) needs to fix it: diffs, log entries, code left to migrate
     * @param bool $fixable the code can fix it (a regression after a step), as opposed to a decision or the environment
     */
    public function __construct(string $message, public readonly string $details = '', public readonly bool $fixable = false)
    {
        parent::__construct($message);
    }
}
