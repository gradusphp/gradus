<?php

declare(strict_types=1);

namespace Gradus\Upgrade;

/** A package an upgrade replaces or removes (data/replacements.json). */
final class PackageReplacement
{
    public function __construct(
        public readonly string $package,
        public readonly ?string $replacement,
        public readonly ?int $from,
        public readonly string $why,
        public readonly bool $keep = false,
        public readonly bool $dropIn = false,
        /** a regular expression for uses that no class or function name of the package shows */
        public readonly ?string $uses = null,
    ) {
    }

    /** @return array<string, self> by package name */
    public static function all(?string $file = null): array
    {
        $data = json_decode((string) file_get_contents($file ?? dirname(__DIR__, 2) . '/data/replacements.json'), true);
        unset($data['_comment']);
        $all = [];
        foreach ($data as $package => $r) {
            $all[$package] = new self($package, $r['replacement'] ?? null, $r['from'] ?? null, $r['why'], (bool) ($r['keep'] ?? false), (bool) ($r['dropIn'] ?? false), $r['uses'] ?? null);
        }

        return $all;
    }

    /**
     * What to replace or remove when the app moves to $laravel: packages tied to that major (from ≤ target), and
     * renamed or abandoned ones (from: null) whenever they are found.
     *
     * @param list<string> $installed direct requirements of the app
     * @param list<string> $own packages that come from the app's own repositories: a version of theirs of an abandoned
     *     package, already made to work, is not swapped for somebody else's
     * @return list<self>
     */
    public static function forStep(array $installed, int $laravel, ?string $file = null, array $own = []): array
    {
        return array_values(array_filter(
            array_intersect_key(self::all($file), array_flip($installed)),
            static fn (self $r) => !$r->keep && !($r->dropIn && in_array($r->package, $own, true)) && ($r->from === null || $r->from <= $laravel),
        ));
    }

    /**
     * The packages Composer could not install that the app has only through others, and that another package with the same
     * classes can stand in for: the ones that need them stay at their version (luthfi/formfield 1 on laravelcollective/html).
     *
     * @param array<string, string> $locked package => version before the step
     * @param list<string> $direct requirements of the app itself
     * @return list<self>
     */
    public static function dropInsFor(string $composerOutput, array $locked, array $direct, int $laravel, ?string $file = null): array
    {
        return array_values(array_filter(self::all($file), static fn (self $r) => $r->dropIn && $r->replacement !== null && ($r->from === null || $r->from <= $laravel)
            && isset($locked[$r->package]) && !isset($locked[$r->replacement]) && array_intersect([$r->package, $r->replacement], $direct) === []
            && preg_match('#(?<![\w./-])' . preg_quote($r->package, '#') . '(?![\w/-])#', $composerOutput) === 1));
    }

    public function describe(): string
    {
        return $this->replacement !== null ? "{$this->package} → {$this->replacement} ({$this->why})" : "{$this->package} removed ({$this->why})";
    }
}
