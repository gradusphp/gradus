<?php

declare(strict_types=1);

namespace LaravelUpgrader\Baseline;

/**
 * Pages print today's date (headings, date pickers defaulting to today, "min" dates) and day counters ("since 402 days").
 * A baseline recorded yesterday then differs everywhere today, with no change to the app. Two bodies are equivalent when
 * they only differ by those: the recording day (and the days around it) in the old body, the same offsets from today
 * in the new one, and counters that grew by exactly the days elapsed.
 */
final class DateShift
{
    /** What follows a day counter, in the languages apps are usually written in: other numbers that grew by one must still count. */
    private const DAYS = '/^\s*(?:days?|giorn[oi]|gg\.?|jours?|d[ií]as?|tage?n?|dagen|dage|dni|dias?)\b/iu';

    public static function equivalent(string $old, string $new, \DateTimeImmutable $then, \DateTimeImmutable $now): bool
    {
        $then = $then->setTime(0, 0);
        $now = $now->setTimezone($then->getTimezone())->setTime(0, 0);
        $elapsed = (int) $then->diff($now)->format('%r%a');
        if ($elapsed === 0) {
            return false;
        }
        $a = self::maskDays($old, $then);
        $b = self::maskDays($new, $now);
        if ($a === $b || self::onlyCountersMoved($a, $b, $elapsed)) {
            return true;
        }
        $a2 = self::maskDays($old, $then, true);
        $b2 = self::maskDays($new, $now, true);
        if ($a2 === $b2 || self::onlyCountersMoved($a2, $b2, $elapsed)) {
            return true;
        }
        // Dates computed from today ("from: three months ago", a due date in 30 days) move with it. Taken one by one,
        // in order: a date of the new body that is the old body's date plus the days elapsed counts as the same.
        $back = self::alignShiftedDates($a, $b, $elapsed);

        return $back !== null && $back !== $b && ($a === $back || self::onlyCountersMoved($a, $back, $elapsed));
    }

    private const DATE = '/(?<![\d\/-])(?:(\d{4})-(\d{2})-(\d{2})|(\d{2})\/(\d{2})\/(\d{4}))(?![\d\/])/';

    /** $new with each date that is the matching date of $old plus $days put back as $old has it; null when the dates do not pair up. */
    private static function alignShiftedDates(string $old, string $new, int $days): ?string
    {
        preg_match_all(self::DATE, $old, $o, PREG_SET_ORDER);
        preg_match_all(self::DATE, $new, $n, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        if ($o === [] || count($o) !== count($n)) {
            return null;
        }
        $toDay = static function (array $m): ?\DateTimeImmutable {
            [$y, $mo, $d] = ($m[1] ?? '') !== '' ? [(int) $m[1], (int) $m[2], (int) $m[3]] : [(int) $m[6], (int) $m[5], (int) $m[4]];

            return checkdate($mo, $d, $y) ? new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $y, $mo, $d)) : null;
        };
        $result = $new;
        for ($i = count($n) - 1; $i >= 0; $i--) {
            $newMatch = array_map(static fn (array $g) => $g[0], $n[$i]);
            $was = $toDay($o[$i]);
            $is = $toDay($newMatch);
            if ($was !== null && $is !== null && $is->modify(sprintf('%+d days', -$days))->format('Y-m-d') === $was->format('Y-m-d')) {
                $result = substr_replace($result, $o[$i][0], $n[$i][0][1], strlen($n[$i][0][0]));
            }
        }

        return $result;
    }

    /** Replace yesterday, today and tomorrow (relative to $day), in the usual numeric and written formats, with tokens. */
    public static function maskDays(string $body, \DateTimeImmutable $day, bool $derivedFirst = false): string
    {
        // Also the days a page derives from today: this week's Monday or Sunday, this month's first and last day.
        $derived = [
            '{week-mon}' => $day->modify('monday this week'),
            '{week-sun}' => $day->modify('sunday last week'),
            '{week-end}' => $day->modify('sunday this week'),
            '{week-sat}' => $day->modify('saturday this week'),
            '{month-first}' => $day->modify('first day of this month'),
            '{month-last}' => $day->modify('last day of this month'),
        ];
        $days = [-1 => '{day-1}', 0 => '{day}', 1 => '{day+1}'];
        // A Monday is both "today" and "this week's Monday": either reading may be the one the page meant.
        foreach ($derivedFirst ? $derived + $days : $days + $derived as $offset => $token) {
            $d = is_int($offset) ? $day->modify(sprintf('%+d days', $offset)) : $token;
            $token = is_int($offset) ? $token : $offset;
            [$Y, $y, $m, $n, $dd, $j] = [$d->format('Y'), $d->format('y'), $d->format('m'), $d->format('n'), $d->format('d'), $d->format('j')];
            $numeric = array_unique(["{$Y}-{$m}-{$dd}", "{$Y}/{$m}/{$dd}", "{$dd}/{$m}/{$Y}", "{$dd}-{$m}-{$Y}", "{$dd}.{$m}.{$Y}", "{$m}/{$dd}/{$Y}",
                "{$j}/{$n}/{$Y}", "{$n}/{$j}/{$Y}", "{$dd}/{$m}/{$y}", "{$j}.{$n}.{$Y}"]);
            $body = preg_replace('#(?<![\d/.-])(?:' . implode('|', array_map(static fn ($f) => preg_quote($f, '#'), $numeric)) . ')(?![\d/.-]*\d)#', $token, $body) ?? $body;
            // Written dates in any language: "Sab 21 Nov 2026", "21 novembre 2026", "November 21, 2026", "Saturday, 21 November 2026".
            $body = preg_replace('/(?:\p{L}{2,}\.?,?\s+)?\b0?' . $j . '\.?\s+\p{L}{3,}\.?,?\s+' . $Y . '\b/u', $token, $body) ?? $body;
            $body = preg_replace('/(?:\p{L}{2,}\.?,?\s+)?\b\p{L}{3,}\.?\s+0?' . $j . '(?:st|nd|rd|th)?,?\s+' . $Y . '\b/u', $token, $body) ?? $body;
        }

        return $body;
    }

    /** Same lines, except day counters that each grew by exactly the days elapsed ("402 days ago" a day later is "403 days ago"). */
    private static function onlyCountersMoved(string $a, string $b, int $elapsed): bool
    {
        $left = explode("\n", $a);
        $right = explode("\n", $b);
        if (count($left) !== count($right)) {
            return false;
        }
        foreach ($left as $i => $line) {
            if ($line === $right[$i]) {
                continue;
            }
            $split = static fn (string $l) => preg_split('/(\d+)/', $l, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
            [$x, $y] = [$split($line), $split($right[$i])];
            if (count($x) !== count($y)) {
                return false;
            }
            foreach ($x as $k => $part) {
                if ($k % 2 === 0 ? $part !== $y[$k] : ($part !== $y[$k] && ((int) $y[$k] - (int) $part !== $elapsed || !preg_match(self::DAYS, $y[$k + 1] ?? '')))) {
                    return false;
                }
            }
        }

        return true;
    }
}
