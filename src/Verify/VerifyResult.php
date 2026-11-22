<?php

declare(strict_types=1);

namespace LaravelUpgrader\Verify;

use LaravelUpgrader\Baseline\Difference;

/** What `verify` found on a change, compared with its base. */
final class VerifyResult
{
    /** @var list<string> */
    public array $problems = [];
    /** @var list<string> */
    public array $packages = [];
    public ?int $testsBefore = null;
    public ?int $testsAfter = null;
    /** @var array<string, string> */
    public array $newFailures = [];
    /** @var list<string> */
    public array $missingTests = [];
    /** @var list<string> */
    public array $fixedTests = [];
    /** @var list<Difference> */
    public array $differences = [];
    /** @var list<string> pages that already differed from the baseline on the base */
    public array $unstable = [];
    /** @var array<string, list<string>> migration title => places still using the removed API */
    public array $residue = [];
    /** @var list<string> */
    public array $logged = [];
    /** @var list<string> */
    public array $notes = [];
    /** The change could not even be installed: nothing else was compared. */
    public bool $stoppedEarly = false;

    public function __construct(
        public readonly string $base,
        public readonly string $head,
        public readonly string $phpBefore,
        public readonly string $phpAfter,
    ) {
    }

    /** @return list<Difference> */
    public function breakage(): array
    {
        return array_values(array_filter($this->differences, static fn (Difference $d) => $d->severity === Difference::ERROR));
    }

    /** @return list<Difference> */
    public function toReview(): array
    {
        return array_values(array_filter($this->differences, static fn (Difference $d) => $d->severity === Difference::WARNING));
    }

    public function broke(): bool
    {
        return $this->problems !== [] || $this->newFailures !== [] || $this->missingTests !== [] || $this->breakage() !== [] || $this->residue !== [];
    }

    /** For a pull request comment or a ticket. */
    public function markdown(): string
    {
        $md = "## Verification of `{$this->head}` against `{$this->base}`\n\n"
            . ($this->broke() ? "**Something broke.** " : "**Nothing broke.** ")
            . "Base on PHP {$this->phpBefore}, change on PHP {$this->phpAfter}. Checked with laravel-upgrader `verify`.\n\n";
        foreach ($this->problems as $problem) {
            $md .= "- :x: " . str_replace("\n", "\n  ", $problem) . "\n";
        }
        if ($this->stoppedEarly) {
            return $md . "\nTests and behavior were not compared: the change does not install.\n";
        }
        if ($this->testsAfter !== null) {
            $md .= "### Tests\n\n{$this->testsBefore} on the base, {$this->testsAfter} on the change.";
            $md .= $this->newFailures === [] && $this->missingTests === [] ? " No new failures.\n\n" : "\n\n";
            foreach ($this->newFailures as $name => $message) {
                $md .= "- :x: `{$name}`: {$message}\n";
            }
            if ($this->missingTests !== []) {
                $md .= '- :x: ' . count($this->missingTests) . ' test(s) no longer run, e.g. `' . implode('`, `', array_slice($this->missingTests, 0, 5)) . "`\n";
            }
            if ($this->fixedTests !== []) {
                $md .= '- Now passing: `' . implode('`, `', array_slice($this->fixedTests, 0, 5)) . "`\n";
            }
            $md .= "\n";
        } else {
            $md .= "### Tests\n\nNot run (no test suite, or --skip-tests).\n\n";
        }
        $md .= "### Behavior (baseline)\n\n";
        if ($this->differences === [] && $this->unstable === []) {
            $md .= "Same responses as when the baseline was recorded.\n\n";
        }
        foreach ($this->breakage() as $d) {
            $md .= "- :x: `{$d->subject}`: {$d->message}\n";
        }
        foreach ($this->toReview() as $d) {
            $md .= "- `{$d->subject}`: {$d->message}" . ($d->diff !== [] ? "\n  <details><summary>diff</summary>\n\n  ```diff\n  " . implode("\n  ", array_slice($d->diff, 0, 40)) . "\n  ```\n  </details>" : '') . "\n";
        }
        if ($this->unstable !== []) {
            $md .= '- Not compared, they already differ on the base: `' . implode('`, `', array_slice($this->unstable, 0, 10)) . "`\n";
        }
        $md .= "\n";
        foreach ($this->residue as $title => $places) {
            $md .= "### {$title}: code still using the removed API\n\n" . implode("\n", array_map(static fn ($l) => "- :x: {$l}", array_slice($places, 0, 30)))
                . (count($places) > 30 ? "\n- … " . (count($places) - 30) . ' more' : '') . "\n\n";
        }
        if ($this->logged !== []) {
            $md .= "### Errors the app logged\n\n" . implode("\n", array_map(static fn ($l) => '- ' . str_replace("\n", ' ', $l), $this->logged)) . "\n\n";
        }
        if ($this->packages !== []) {
            $md .= '<details><summary>' . count($this->packages) . " package(s) changed</summary>\n\n" . implode("\n", array_map(static fn ($p) => "- {$p}", $this->packages)) . "\n</details>\n\n";
        }
        foreach ($this->notes as $note) {
            $md .= "> {$note}\n";
        }

        return $md;
    }
}
