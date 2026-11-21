<?php

declare(strict_types=1);

namespace LaravelUpgrader\Upgrade;

/** A PHP step must go through an intermediate PHP version: no lock installs on both of its ends. */
final class SplitPhpStep extends \RuntimeException
{
    public function __construct(public readonly string $via)
    {
        parent::__construct("Go through PHP {$via}");
    }
}
