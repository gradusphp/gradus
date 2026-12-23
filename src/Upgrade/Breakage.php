<?php

declare(strict_types=1);

namespace Gradus\Upgrade;

/**
 * What is broken after a step, item by item: new test failures, tests that no longer run, pages that broke, code left
 * on a removed API, a suite that no longer starts. Two measurements tell whether an agent attempt made progress
 * (fewer problems, none new), and the items group into causes the agent can fix one at a time.
 */
final class Breakage
{
    /**
     * @param array<string, string> $failures test name => first line of its failure
     * @param list<string> $missing tests that no longer run
     * @param array<string, string> $pages page => what broke
     * @param array<string, list<string>> $residue migration title => places still using the removed API
     * @param array<string, string> $classes file => why its class no longer loads
     */
    public function __construct(
        public readonly array $failures = [],
        public readonly array $missing = [],
        public readonly array $pages = [],
        public readonly array $residue = [],
        public readonly ?string $suiteError = null,
        public readonly array $classes = [],
    ) {
    }

    /** One key per problem, so two measurements can be compared item by item. @return list<string> */
    public function keys(): array
    {
        $keys = [];
        if ($this->suiteError !== null) {
            $keys[] = 'suite';
        }
        foreach (array_keys($this->failures) as $test) {
            $keys[] = "test:{$test}";
        }
        foreach ($this->missing as $test) {
            $keys[] = "missing:{$test}";
        }
        foreach (array_keys($this->pages) as $page) {
            $keys[] = "page:{$page}";
        }
        foreach (array_keys($this->classes) as $file) {
            $keys[] = "class:{$file}";
        }
        foreach ($this->residue as $title => $places) {
            foreach ($places as $place) {
                $keys[] = "residue:{$title}:{$place}";
            }
        }

        return $keys;
    }

    /**
     * How many problems: a suite that does not start counts as every test it would run, so fixing it is never
     * "worse" even though the failures it hid then show.
     */
    public function size(int $testCount): int
    {
        $size = count($this->failures) + count($this->missing) + count($this->pages) + count($this->classes) + array_sum(array_map('count', $this->residue));

        return $this->suiteError !== null ? max($size, $testCount) + 1 : $size;
    }

    /** Problems here that $before did not have. @return list<string> */
    public function newSince(self $before): array
    {
        // Tests the broken suite hid are not new: they could not be seen.
        if ($before->suiteError !== null) {
            return array_values(array_filter(array_diff($this->keys(), $before->keys()), static fn (string $k) => !str_starts_with($k, 'test:') && !str_starts_with($k, 'missing:')));
        }

        // Nor pages behind a sign-in that failed.
        $new = array_diff($this->keys(), $before->keys());

        return array_values($before->signInFails() ? array_filter($new, static fn (string $k) => !str_starts_with($k, 'page:')) : $new);
    }

    /** Nobody could sign in: the pages were not compared at all, and that one problem stands for all of them. */
    public function signInFails(): bool
    {
        return array_filter($this->pages, static fn (string $message) => str_contains($message, 'Signing in no longer works')) !== [];
    }

    /**
     * Problems still there whose error changed: the fix got past the first error and the next one shows (a page that
     * now fails further on). Not fewer problems, but not nothing either.
     *
     * @return array<string, array{string, string}> key => [before, now]
     */
    public function movedSince(self $before): array
    {
        $moved = [];
        // A suite that still does not start, but now on another error: the first one is fixed, PHP got further.
        if ($this->suiteError !== null && $before->suiteError !== null && self::normalize(self::suiteCause($before->suiteError)) !== self::normalize(self::suiteCause($this->suiteError))) {
            $moved['suite:the whole suite'] = [self::suiteCause($before->suiteError), self::suiteCause($this->suiteError)];
        }
        foreach ([['test:', $this->failures, $before->failures], ['page:', $this->pages, $before->pages], ['class:', $this->classes, $before->classes]] as [$prefix, $now, $was]) {
            foreach ($now as $key => $message) {
                if (isset($was[$key]) && self::normalize($was[$key]) !== self::normalize($message)) {
                    $moved[$prefix . $key] = [$was[$key], $message];
                }
            }
        }

        return $moved;
    }

    /** Fewer problems and none that $before did not have. */
    public function isProgressSince(self $before, int $testCount): bool
    {
        $further = $before->signInFails() && !$this->signInFails() && $this->suiteError === null;

        return ($further || $this->size($testCount) < $before->size($testCount)) && $this->newSince($before) === [];
    }

    /**
     * The problems grouped by cause, the biggest first: failures with the same message (numbers, quoted values and
     * paths left out), pages with the same error, each removed API.
     *
     * @return list<array{cause: string, items: list<string>}>
     */
    public function causes(): array
    {
        if ($this->suiteError !== null) {
            return [['cause' => 'The test suite no longer starts: ' . self::suiteCause($this->suiteError), 'items' => ['the whole suite']]];
        }
        $groups = [];
        foreach ($this->failures as $test => $message) {
            $groups[self::normalize($message)][] = $test;
        }
        foreach ($this->pages as $page => $message) {
            $groups[self::normalize($message)][] = "page {$page}";
        }
        foreach ($this->classes as $file => $message) {
            $groups['A class no longer loads: ' . self::normalize($message)][] = $file;
        }
        foreach ($this->residue as $title => $places) {
            foreach ($places as $place) {
                $groups["{$title}: code still on the removed API"][] = $place;
            }
        }
        if ($this->missing !== []) {
            $groups['Tests that no longer run (a class or data provider that no longer loads)'] = $this->missing;
        }
        uasort($groups, static fn (array $a, array $b) => count($b) <=> count($a));
        $causes = [];
        foreach ($groups as $cause => $items) {
            $causes[] = ['cause' => (string) $cause, 'items' => $items];
        }

        return $causes;
    }

    /**
     * The error that stops the suite, out of PHPUnit's output: the first line that is not a heading ("The test suite
     * did not run:", Symfony's "In File.php line 9:") or blank. The fatal error PHP prints is preferred.
     */
    public static function suiteCause(string $error): string
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $error)), static fn (string $l) => $l !== ''
            && !preg_match('/^(The test suite did not run:?|In \S+ line \d+:|PHPUnit \S+ by .*|Runtime:.*|Configuration:.*)$/', $l)));
        foreach ($lines as $line) {
            if (preg_match('/^(PHP )?(Fatal error|Parse error|Uncaught)\b/', $line)) {
                return mb_strimwidth($line, 0, 400, '…');
            }
        }

        return mb_strimwidth($lines[0] ?? self::firstLine($error), 0, 400, '…');
    }

    private static function normalize(string $message): string
    {
        $m = self::firstLine($message);
        $m = (string) preg_replace('#(/[\w.@-]+)+(\.php)?(:\d+)?#', '<path>', $m);
        // Quoted values go, except class names: "Class "PragmaRX\…\Facade" not found" is the cause itself.
        $m = (string) preg_replace_callback('/"([^"]*)"|\'([^\']*)\'/', static fn (array $q) => str_contains($q[0], '\\') ? $q[0] : '"…"', $m);
        $m = (string) preg_replace('/\b\d+\b/', 'N', $m);

        return mb_strimwidth(trim($m), 0, 240, '…');
    }

    private static function firstLine(string $text): string
    {
        return trim((string) strtok(trim($text), "\n"));
    }
}
