<?php

declare(strict_types=1);

namespace Lockstep\Console;

/**
 * Reads a percentage from what a program prints, line by line, for the programs that say how far they are:
 * PHPUnit and Rector ("60 / 151 ( 39%)", "12/80 [▓▓░░]"), Composer ("Package operations: 3 installs, 12 updates",
 * then one line per package).
 */
final class ProgressParser
{
    private int $operations = 0;

    private int $applied = 0;

    /** The percentage this line tells, or null. */
    public function feed(string $line): ?int
    {
        if (preg_match('/Package operations: (\d+) installs?, (\d+) updates?, (\d+) removals?/', $line, $m)) {
            $this->operations = (int) $m[1] + (int) $m[2] + (int) $m[3];
            $this->applied = 0;

            return $this->operations > 0 ? 0 : null;
        }
        if ($this->operations > 0 && preg_match('/^\s*- (Installing|Upgrading|Downgrading|Removing|Updating) /', $line)) {
            $this->applied = min($this->operations, $this->applied + 1);

            return (int) floor(100 * $this->applied / $this->operations);
        }
        if (preg_match('/(\d+)\s*\/\s*(\d+)\s*(?:\(\s*\d+%\)|\[)/', $line, $m) && (int) $m[2] > 0 && (int) $m[1] <= (int) $m[2]) {
            return (int) floor(100 * (int) $m[1] / (int) $m[2]);
        }

        return null;
    }
}
