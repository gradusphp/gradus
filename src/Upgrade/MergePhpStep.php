<?php

declare(strict_types=1);

namespace LaravelUpgrader\Upgrade;

/**
 * A PHP step that cannot be done on its own: on the current Laravel major, every set of dependencies that runs on the
 * new PHP includes releases Composer blocks for known vulnerabilities (Laravel 8 needs league/flysystem 1.x, all
 * affected). The new PHP then comes with the next Laravel step, resolved for that PHP directly.
 */
final class MergePhpStep extends \RuntimeException
{
}
