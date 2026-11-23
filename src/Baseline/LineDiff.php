<?php

declare(strict_types=1);

namespace LaravelUpgrader\Baseline;

/**
 * Minimal line diff (LCS) for showing what changed in a response body.
 * Bodies above the size limit are reported as changed without detail.
 */
final class LineDiff
{
    private const MAX_LINES = 3000;

    /** @return list<string> Lines prefixed with "- ", "+ " or "  ", with context, capped at $maxOutput. */
    public static function diff(string $old, string $new, int $context = 2, int $maxOutput = 40): array
    {
        $a = explode("\n", rtrim($old, "\n"));
        $b = explode("\n", rtrim($new, "\n"));

        // Trim the common prefix and suffix: cheap, and usually most of the page.
        $prefix = 0;
        while ($prefix < count($a) && $prefix < count($b) && $a[$prefix] === $b[$prefix]) {
            $prefix++;
        }
        $suffix = 0;
        while ($suffix < count($a) - $prefix && $suffix < count($b) - $prefix && $a[count($a) - 1 - $suffix] === $b[count($b) - 1 - $suffix]) {
            $suffix++;
        }
        $midA = array_slice($a, $prefix, count($a) - $prefix - $suffix);
        $midB = array_slice($b, $prefix, count($b) - $prefix - $suffix);

        if (count($midA) > self::MAX_LINES || count($midB) > self::MAX_LINES) {
            // No full diff at this size, but where it starts: usually enough to see the cause.
            $start = array_merge(
                array_map(static fn (string $l) => '- ' . $l, array_slice($midA, 0, 3)),
                array_map(static fn (string $l) => '+ ' . $l, array_slice($midB, 0, 3)),
            );

            return [...array_map(static fn (string $l) => mb_strimwidth($l, 0, 200, '…'), $start),
                '  (body too large for a line diff: ' . count($midA) . ' vs ' . count($midB) . ' changed lines; the first ones above)'];
        }

        $ops = [];
        foreach (array_slice($a, max(0, $prefix - $context), min($context, $prefix)) as $line) {
            $ops[] = '  ' . $line;
        }
        foreach (self::lcsOps($midA, $midB) as $op) {
            $ops[] = $op;
        }
        foreach (array_slice($a, count($a) - $suffix, min($context, $suffix)) as $line) {
            $ops[] = '  ' . $line;
        }

        if (count($ops) > $maxOutput) {
            $hidden = count($ops) - $maxOutput;
            $ops = array_slice($ops, 0, $maxOutput);
            $ops[] = "  … {$hidden} more line(s)";
        }

        return array_map(static fn (string $l) => mb_strimwidth($l, 0, 200, '…'), $ops);
    }

    /** @return list<string> */
    private static function lcsOps(array $a, array $b): array
    {
        $n = count($a);
        $m = count($b);
        $lcs = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $lcs[$i][$j] = $a[$i] === $b[$j] ? $lcs[$i + 1][$j + 1] + 1 : max($lcs[$i + 1][$j], $lcs[$i][$j + 1]);
            }
        }

        $ops = [];
        $i = $j = 0;
        while ($i < $n && $j < $m) {
            if ($a[$i] === $b[$j]) {
                $ops[] = '  ' . $a[$i];
                $i++;
                $j++;
            } elseif ($lcs[$i + 1][$j] >= $lcs[$i][$j + 1]) {
                $ops[] = '- ' . $a[$i++];
            } else {
                $ops[] = '+ ' . $b[$j++];
            }
        }
        while ($i < $n) {
            $ops[] = '- ' . $a[$i++];
        }
        while ($j < $m) {
            $ops[] = '+ ' . $b[$j++];
        }

        return $ops;
    }
}
