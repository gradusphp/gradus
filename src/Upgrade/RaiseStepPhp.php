<?php

declare(strict_types=1);

namespace LaravelUpgrader\Upgrade;

/** The owner chose to run a Laravel step on a newer PHP (a secure release of a dependency needs it). */
final class RaiseStepPhp extends \RuntimeException
{
    public function __construct(public readonly string $php)
    {
        parent::__construct("Run the step on PHP {$php}");
    }
}
