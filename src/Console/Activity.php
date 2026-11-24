<?php

declare(strict_types=1);

namespace Lockstep\Console;

use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Terminal;
use Symfony\Component\Process\Process;

/**
 * Shows that Lockstep is working while nothing else is printed: a spinner line on stderr with what runs, how long it
 * has run, its percentage when known (PHPUnit, Composer, pages, packages) and the last line the program wrote.
 * Only in a terminal; in a pipe or CI nothing is drawn, and stdout (audit -f json) is never touched.
 *
 * -v also prints each program Lockstep runs, with its duration; -vv streams their output.
 */
final class Activity
{
    private const FRAMES = ['⠋', '⠙', '⠹', '⠸', '⠼', '⠴', '⠦', '⠧', '⠇', '⠏'];

    private static ?OutputInterface $out = null;

    private static bool $animate = false;

    private static int $frame = 0;

    private static bool $drawn = false;

    private static float $lastDraw = 0.0;

    private static ?float $since = null;

    private static string $sinceLabel = '';

    /** What the run is doing as a whole (an upgrade step), shown before the task. */
    private static string $context = '';

    public static function configure(OutputInterface $output): void
    {
        self::$out = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        self::$animate = !$output->isQuiet() && self::$out->isDecorated() && self::isTerminal();
    }

    /** E.g. "Step 3/6 · Laravel 12 → 13"; '' clears it. */
    public static function context(string $context): void
    {
        self::$context = $context;
    }

    /**
     * Runs a process (instead of $process->run()), drawing the spinner while it runs.
     *
     * @param string|null $label what the user reads; derived from the command when null
     * @param bool $private its output is never shown (it can hold a password): no -vv stream, no last line
     */
    public static function run(Process $process, ?string $label = null, bool $private = false): void
    {
        $label ??= self::describe($process->getCommandLine());
        $verbose = self::$out !== null && self::$out->isVerbose();
        $streams = !$private && self::$out !== null && self::$out->isVeryVerbose();
        if ($verbose) {
            self::line('<fg=gray>  $ ' . self::escape(mb_strimwidth($process->getCommandLine(), 0, 300, '…')) . '</>');
        }
        if (!self::$animate && !$streams) {
            $start = microtime(true);
            $process->run();
            $verbose && self::line(sprintf('<fg=gray>    %s, exit %d</>', self::duration(microtime(true) - $start), $process->getExitCode() ?? -1));

            return;
        }

        $start = microtime(true);
        $last = '';
        $buffer = '';
        $percent = null;
        $parser = new ProgressParser();
        $process->start();
        while ($process->isRunning()) {
            $process->checkTimeout();
            $chunk = $process->getIncrementalOutput() . $process->getIncrementalErrorOutput();
            if ($chunk !== '') {
                $buffer .= $chunk;
                $lines = preg_split('/\r\n|\r|\n/', $buffer) ?: [];
                $buffer = (string) array_pop($lines);
                foreach ($lines as $l) {
                    $percent = $parser->feed($l) ?? $percent;
                    // The last line, as a hint of what goes on: not progress dots, not JSON.
                    if (!$private && trim($l) !== '' && !preg_match('/^\s*([.FEWSRIDN]{3,}|[{\[])/', $l)) {
                        $last = trim($l);
                        $streams && self::line('<fg=gray>    ' . self::escape(mb_strimwidth($l, 0, 400, '…')) . '</>');
                    }
                }
            }
            self::draw($label, microtime(true) - $start, $percent, $last);
            usleep(100_000);
        }
        // What was left after the last poll, for -vv.
        if ($streams) {
            foreach (preg_split('/\r\n|\r|\n/', $buffer . $process->getIncrementalOutput() . $process->getIncrementalErrorOutput()) ?: [] as $l) {
                trim($l) !== '' && self::line('<fg=gray>    ' . self::escape(mb_strimwidth($l, 0, 400, '…')) . '</>');
            }
        }
        self::clear();
        $verbose && self::line(sprintf('<fg=gray>    %s, exit %d</>', self::duration(microtime(true) - $start), $process->getExitCode() ?? -1));
    }

    /** A step of a loop with a known length: "Checking pages 12/33". */
    public static function progress(string $label, int $done, int $total): void
    {
        self::status($label . ($total > 0 ? " {$done}/{$total}" : ''), $total > 0 ? (int) floor(100 * $done / $total) : null);
    }

    /** Something going on with no process to watch (waiting for a server, HTTP requests). */
    public static function status(string $label, ?int $percent = null): void
    {
        if (!self::$animate) {
            return;
        }
        if (self::$sinceLabel !== self::baseLabel($label)) {
            self::$sinceLabel = self::baseLabel($label);
            self::$since = microtime(true);
        }
        self::draw($label, microtime(true) - (self::$since ?? microtime(true)), $percent, '', true);
    }

    /** Removes the spinner line; call when a loop ends, before printing. */
    public static function done(): void
    {
        self::$since = null;
        self::$sinceLabel = '';
        self::clear();
    }

    /** A command line as the user reads it: "composer update", "artisan migrate", "the tests". */
    public static function describe(string $commandLine): string
    {
        $words = array_map(static fn ($w) => trim($w, "'\""), preg_split('/\s+/', trim($commandLine)) ?: []);
        // Skip the PHP binary and its -d options: what matters is what it runs.
        $i = 0;
        if (isset($words[0]) && preg_match('/(^|\/)php[\d.]*$/', $words[0])) {
            $i = 1;
            while (isset($words[$i]) && $words[$i] === '-d') {
                $i += 2;
            }
        }
        $program = basename($words[$i] ?? '');
        $next = array_values(array_filter(array_slice($words, $i + 1), static fn ($w) => $w !== '' && $w[0] !== '-'));

        return match (true) {
            in_array($program, ['phpunit', 'pest', 'paratest'], true) => 'Running the tests',
            $program === 'artisan' && ($next[0] ?? '') === 'test' => 'Running the tests',
            $program === 'artisan' => 'artisan ' . ($next[0] ?? ''),
            str_starts_with($program, 'composer') => 'composer ' . ($next[0] ?? ''),
            $program === 'rector' => 'Rector ' . ($next[0] ?? 'process'),
            $program === 'mysqldump' => 'Exporting the database',
            $program === 'mysql' || $program === 'mariadb' => 'MySQL',
            $program === 'git' => 'git ' . ($next[0] ?? ''),
            default => trim($program . ' ' . ($next[0] ?? '')),
        };
    }

    public static function duration(float $seconds): string
    {
        $s = (int) round($seconds);

        return $s < 60 ? "{$s}s" : sprintf('%dm %02ds', intdiv($s, 60), $s % 60);
    }

    private static function draw(string $label, float $elapsed, ?int $percent, string $last, bool $force = false): void
    {
        if (!self::$animate || self::$out === null) {
            return;
        }
        $now = microtime(true);
        if (!$force && $now - self::$lastDraw < 0.09) {
            return;
        }
        self::$lastDraw = $now;
        self::$frame = (self::$frame + 1) % count(self::FRAMES);
        $text = self::FRAMES[self::$frame] . ' ' . (self::$context !== '' ? self::$context . ' · ' : '') . $label
            . ($percent !== null ? " {$percent}%" : '') . ' · ' . self::duration($elapsed);
        $width = max(20, (new Terminal())->getWidth() - 1);
        $plain = mb_strimwidth($text, 0, $width, '…');
        $room = $width - mb_strwidth($plain) - 3;
        $tail = $last !== '' && $room > 10 ? ' · ' . mb_strimwidth(preg_replace('/\e\[[\d;]*m/', '', $last) ?? $last, 0, $room, '…') : '';
        self::$out->write("\r\033[2K<fg=cyan>" . self::escape($plain) . '</><fg=gray>' . self::escape($tail) . '</>');
        self::$drawn = true;
    }

    private static function clear(): void
    {
        if (self::$drawn && self::$out !== null) {
            self::$out->write("\r\033[2K");
            self::$drawn = false;
        }
    }

    private static function line(string $message): void
    {
        if (self::$out === null) {
            return;
        }
        self::clear();
        self::$out->writeln($message);
    }

    private static function baseLabel(string $label): string
    {
        return (string) preg_replace('/\s\d+\/\d+$/', '', $label);
    }

    private static function escape(string $text): string
    {
        return \Symfony\Component\Console\Formatter\OutputFormatter::escape($text);
    }

    private static function isTerminal(): bool
    {
        return \defined('STDERR') && \function_exists('stream_isatty') && @stream_isatty(STDERR);
    }
}
