<?php

declare(strict_types=1);

namespace LaravelUpgrader\Upgrade\Rule;

final class RuleOutcome
{
    /**
     * @param list<string> $changedFiles relative to the project
     * @param list<string> $notes things a person should look at (places the rule found but did not change)
     */
    public function __construct(public readonly array $changedFiles = [], public readonly array $notes = [])
    {
    }
}
