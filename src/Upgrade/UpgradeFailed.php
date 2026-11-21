<?php

declare(strict_types=1);

namespace LaravelUpgrader\Upgrade;

/** The upgrade stopped: the branch keeps every commit made so far, and the message says why. */
final class UpgradeFailed extends \RuntimeException
{
}
