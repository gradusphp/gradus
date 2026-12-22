<?php

declare(strict_types=1);

namespace Gradus\Setup;

use Gradus\Upgrade\Shell;
use Gradus\Upgrade\ShellResult;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The copy's pending migrations. Pages that need the missing tables fail in the baseline and are then never verified,
 * so init and doctor offer to run them, on the copy's database only (the copy's .env names it; the project's database
 * is never reached from the copy).
 */
final class Migrations
{
    public function __construct(private readonly string $path, private readonly string $php, private readonly Shell $shell = new Shell())
    {
    }

    /** The migrate:status result; pending() and ran() read it. */
    public function status(): ShellResult
    {
        return $this->shell->run([$this->php, 'artisan', 'migrate:status', '--no-interaction', '--no-ansi'], $this->path, 120);
    }

    /** Pending migrations, or null when the status cannot be read. */
    public function pending(): ?int
    {
        $status = $this->status();

        return $status->ok() ? self::count($status->output, 'Pending', 'No') : null;
    }

    /** @return list<string> the names of the pending migrations (empty when the status cannot be read) */
    public function pendingNames(): array
    {
        $status = $this->status();
        if (!$status->ok()) {
            return [];
        }

        return self::names($status->output);
    }

    /** @return list<string> */
    public static function names(string $status): array
    {
        $names = [];
        foreach (preg_split('/(?>\r\n|\n|\r)/', $status) ?: [] as $line) {
            // "  2024_01_01_000000_create_trips_table ..... Pending" (Laravel 9+) or "| No   | 2024_01_01_... |" (8).
            if (preg_match('/^\s*(\d{4}_\d{2}_\d{2}_\d{6}_\w+)\s.*\bPending\b/', $line, $m) || preg_match('/^\|\s*No\s*\|\s*(\S+)/', $line, $m)) {
                $names[] = $m[1];
            }
        }

        return $names;
    }

    public static function count(string $status, string $word, string $tableValue): int
    {
        // The table of Laravel 8 first: its header ("Ran?") contains the word too.
        return str_contains($status, '| Ran?')
            ? (int) preg_match_all('/^\|\s*' . $tableValue . '\s*\|/m', $status)
            : (int) preg_match_all('/\b' . $word . '\b/', $status);
    }

    public function run(): ShellResult
    {
        // --force: never asked by artisan on a copy, whose APP_ENV is local anyway.
        return $this->shell->run([$this->php, 'artisan', 'migrate', '--force', '--no-interaction', '--no-ansi'], $this->path, 900);
    }

    /**
     * Asks (in a terminal; $always runs without asking) and runs the pending migrations on the copy. True when they
     * ran. $database is only shown.
     */
    public function offer(SymfonyStyle $io, InputInterface $input, int $pending, string $database, bool $always): bool
    {
        if (!$always && !$input->isInteractive()) {
            return false;
        }
        $question = "Run the {$pending} pending migration(s) on the copy's database ({$database})? The project's database is not touched";
        if (!$always && !$io->confirm($question, true)) {
            $io->writeln("Not run: pages that need the new tables fail in the baseline. Later: php artisan migrate in the copy.");

            return false;
        }
        $result = $this->run();
        if (!$result->ok()) {
            $io->warning("php artisan migrate failed on the copy:\n" . $result->tail(15));

            return false;
        }
        $io->writeln("Migrations done on {$database}.");

        return true;
    }
}
