<?php

declare(strict_types=1);

namespace Gradus\Baseline;

/**
 * How much of the app a baseline really watches. A page recorded as a redirect, a 404 or an error compares
 * as "the same" after the upgrade without having shown anything: only pages that answered 2xx prove something.
 */
final class Coverage
{
    /** Below this share of pages with content, "nothing changed" is a weak answer. */
    private const ENOUGH = 0.5;

    public function __construct(
        public readonly int $pages,
        public readonly int $shown,
        public readonly int $redirects,
        public readonly int $refused,
        public readonly int $missing,
        public readonly int $broken,
    ) {
    }

    public static function of(Baseline $baseline): self
    {
        $count = ['shown' => 0, 'redirects' => 0, 'refused' => 0, 'missing' => 0, 'broken' => 0];
        foreach ($baseline->snapshots as $snapshot) {
            $count[match (true) {
                $snapshot->failed(), $snapshot->status >= 500 => 'broken',
                $snapshot->status < 300 => 'shown',
                $snapshot->status < 400 => 'redirects',
                $snapshot->status === 404 => 'missing',
                default => 'refused',
            }]++;
        }

        return new self(count($baseline->snapshots), $count['shown'], $count['redirects'], $count['refused'], $count['missing'], $count['broken']);
    }

    public function isWeak(): bool
    {
        return $this->shown < $this->pages * self::ENOUGH || $this->shown === 0;
    }

    /** "25 of 84 recorded pages showed their content (40 redirected, 19 not found)". */
    public function describe(): string
    {
        $rest = array_filter(['redirected' => $this->redirects, 'not found' => $this->missing, 'refused' => $this->refused, 'failing' => $this->broken]);

        return "{$this->shown} of {$this->pages} recorded pages showed their content"
            . ($rest === [] ? '' : ' (' . implode(', ', array_map(static fn (string $what, int $n) => "{$n} {$what}", array_keys($rest), $rest)) . ')');
    }

    /** What to do about the largest group of pages that showed nothing. */
    public function advice(): string
    {
        $most = max($this->redirects, $this->refused, $this->missing, $this->broken);

        return match (true) {
            $most === 0 => 'Check that the app has pages Gradus can open.',
            $most === $this->broken => 'Many pages already fail before the upgrade: the copy\'s database probably lacks tables or data. Load a fuller one.',
            $most === $this->missing => 'Many pages find no record: load a database with real data or, where people see only their own, sign in as someone who has some (--sign-in-as=<id, email or username>).',
            $most === $this->refused => 'Many pages refuse the test user: sign in as a user with more permissions (--sign-in-as=<id, email or username>).',
            default => 'Many pages only redirect: check that the baseline signs in, and that its user has finished the app\'s first setup and has the permissions (--sign-in-as=<id, email or username>).',
        };
    }
}
