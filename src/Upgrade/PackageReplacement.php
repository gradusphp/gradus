<?php

declare(strict_types=1);

namespace LaravelUpgrader\Upgrade;

/** A package an upgrade replaces or removes (data/replacements.json). */
final class PackageReplacement
{
    public function __construct(
        public readonly string $package,
        public readonly ?string $replacement,
        public readonly ?int $from,
        public readonly string $why,
        public readonly bool $keep = false,
    ) {
    }

    /** @return array<string, self> by package name */
    public static function all(?string $file = null): array
    {
        $data = json_decode((string) file_get_contents($file ?? dirname(__DIR__, 2) . '/data/replacements.json'), true);
        unset($data['_comment']);
        $all = [];
        foreach ($data as $package => $r) {
            $all[$package] = new self($package, $r['replacement'] ?? null, $r['from'] ?? null, $r['why'], (bool) ($r['keep'] ?? false));
        }

        return $all;
    }

    /**
     * What to replace or remove when the app moves to $laravel: packages tied to that major (from ≤ target), and
     * renamed or abandoned ones (from: null) whenever they are found.
     *
     * @param list<string> $installed direct requirements of the app
     * @return list<self>
     */
    public static function forStep(array $installed, int $laravel, ?string $file = null): array
    {
        return array_values(array_filter(
            array_intersect_key(self::all($file), array_flip($installed)),
            static fn (self $r) => !$r->keep && ($r->from === null || $r->from <= $laravel),
        ));
    }

    public function describe(): string
    {
        return $this->replacement !== null ? "{$this->package} → {$this->replacement} ({$this->why})" : "{$this->package} removed ({$this->why})";
    }
}
