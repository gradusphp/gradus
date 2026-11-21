<?php

declare(strict_types=1);

namespace LaravelUpgrader\Upgrade;

/**
 * A package major whose upgrade needs code changes no version bump can make (data/migrations.json).
 * The residue patterns are checks only: code still matching one after the step is known to break.
 */
final class Migration
{
    /**
     * @param list<string> $instructions
     * @param list<array{paths: list<string>, extensions: list<string>, pattern: string, message: string}> $residue
     */
    public function __construct(
        public readonly string $package,
        public readonly int $major,
        public readonly string $title,
        public readonly string $guide,
        public readonly array $instructions,
        public readonly array $residue,
    ) {
    }

    /** @return list<self> */
    public static function all(?string $file = null): array
    {
        $data = json_decode((string) file_get_contents($file ?? dirname(__DIR__, 2) . '/data/migrations.json'), true);
        unset($data['_comment']);
        $all = [];
        foreach ($data as $package => $majors) {
            foreach ($majors as $major => $m) {
                $all[] = new self($package, (int) $major, $m['title'], $m['guide'], $m['instructions'], $m['residue'] ?? []);
            }
        }

        return $all;
    }

    /**
     * @param array<string, string> $before locked versions when the step started
     * @param array<string, string> $now
     * @return list<self> migrations the step crosses: the package's locked major moves to or past theirs
     */
    public static function active(array $before, array $now, ?string $file = null): array
    {
        return array_values(array_filter(self::all($file), static fn (self $m) => ($b = self::majorOf($before[$m->package] ?? null)) !== null
            && ($a = self::majorOf($now[$m->package] ?? null)) !== null && $b < $m->major && $a >= $m->major));
    }

    /** @param array<string, string> $now @return list<self> migrations whose major is installed: old API left in the code breaks */
    public static function installed(array $now, ?string $file = null): array
    {
        return array_values(array_filter(self::all($file), static fn (self $m) => (self::majorOf($now[$m->package] ?? null) ?? -1) >= $m->major));
    }

    /** What the agent is asked to do. */
    public function goal(): string
    {
        return "Migrate the application's code for {$this->title} (official guide: {$this->guide}). The dependency is already installed; the code still uses the old API.\n\n"
            . "How to migrate, keeping the behavior identical:\n" . implode("\n", array_map(static fn (string $l) => "- {$l}", $this->instructions))
            . "\n\nSearch the whole app (app/, resources/views, resources/js, routes/, config/) for every use, not only the places listed below: the list only has what can be found by pattern.";
    }

    private static function majorOf(?string $version): ?int
    {
        return $version !== null && preg_match('/^v?(\d+)\./', $version, $m) ? (int) $m[1] : null;
    }

    /** @return list<string> "file:line: code — why", what is left to migrate */
    public function residueIn(string $projectPath, int $limit = 200): array
    {
        $found = [];
        foreach ($this->residue as $check) {
            foreach ($check['paths'] as $dir) {
                if (!is_dir("{$projectPath}/{$dir}")) {
                    continue;
                }
                $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("{$projectPath}/{$dir}", \FilesystemIterator::SKIP_DOTS));
                foreach ($files as $file) {
                    if (!in_array($file->getExtension(), $check['extensions'], true)) {
                        continue;
                    }
                    $relative = substr($file->getPathname(), strlen($projectPath) + 1);
                    foreach (file($file->getPathname()) ?: [] as $i => $line) {
                        if (preg_match('#' . str_replace('#', '\#', $check['pattern']) . '#', $line)) {
                            $found["{$relative}:" . ($i + 1)] = "{$relative}:" . ($i + 1) . ': ' . trim(mb_strimwidth(trim($line), 0, 140, '…')) . " — {$check['message']}";
                            if (count($found) >= $limit) {
                                return array_values($found);
                            }
                        }
                    }
                }
            }
        }

        return array_values($found);
    }
}
