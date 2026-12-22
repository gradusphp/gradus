<?php

declare(strict_types=1);

namespace Gradus\Upgrade;

/**
 * The upgrade notes packages ship (vendor/<package>/UPGRADE.md and the like), cut to the sections between the major
 * the app had and the one it has now: the authors' own list of breaking changes, handed to the coding agent so it
 * does not have to guess. Read from disk only; nothing is fetched.
 */
final class UpgradeNotes
{
    private const FILES = ['UPGRADE.md', 'UPGRADING.md', 'upgrade.md', 'UPGRADE-GUIDE.md', 'docs/upgrade.md', 'docs/UPGRADE.md'];
    private const PER_PACKAGE = 6000;
    private const TOTAL = 24000;

    /**
     * @param array<string, string> $before locked versions before the step
     * @param array<string, string> $after locked versions now
     */
    public static function between(string $path, array $before, array $after): string
    {
        $parts = [];
        $total = 0;
        foreach ($after as $package => $version) {
            $old = self::major($before[$package] ?? null);
            $new = self::major($version);
            if ($old === null || $new === null || $new <= $old || $package === 'laravel/framework') {
                continue;
            }
            $file = null;
            foreach (self::FILES as $candidate) {
                if (is_file("{$path}/vendor/{$package}/{$candidate}")) {
                    $file = "{$path}/vendor/{$package}/{$candidate}";
                    break;
                }
            }
            if ($file === null) {
                continue;
            }
            $text = self::sections((string) file_get_contents($file), $old, $new);
            if ($text === '') {
                continue;
            }
            $text = mb_strimwidth($text, 0, self::PER_PACKAGE, "\n…(cut; the full notes are in vendor/{$package}/" . basename($file) . ')');
            if ($total + mb_strlen($text) > self::TOTAL) {
                $parts[] = "### {$package} {$before[$package]} → {$version}\n\nSee vendor/{$package}/" . basename($file) . '.';
                continue;
            }
            $total += mb_strlen($text);
            $parts[] = "### {$package} {$before[$package]} → {$version}\n\n{$text}";
        }

        return $parts === [] ? '' : "## Upgrade notes from the packages' authors\n\nThe sections for the majors this step crossed, from the notes each package ships:\n\n" . implode("\n\n", $parts);
    }

    /**
     * The sections whose heading names a major after $old, up to $new: "## Upgrading To 12.0 From 11.x",
     * "## From 7.x to 8.0", "## v12.0.0", "## 12.x".
     */
    public static function sections(string $markdown, int $old, int $new): string
    {
        $lines = preg_split('/(?>\r\n|\n|\r)/', $markdown) ?: [];
        $kept = [];
        $keeping = false;
        $level = null;
        foreach ($lines as $line) {
            if (preg_match('/^(#{1,4})\s+(.*)$/', $line, $h)) {
                $depth = strlen($h[1]);
                $major = self::targetMajor($h[2]);
                if ($major !== null && ($level === null || $depth <= $level)) {
                    $keeping = $major > $old && $major <= $new;
                    $level = $depth;
                } elseif ($level !== null && $depth <= $level) {
                    $keeping = false; // a section of the same level about no version ("General Notes")
                }
            }
            if ($keeping) {
                $kept[] = $line;
            }
        }

        return trim(implode("\n", $kept));
    }

    /** The major a heading is about: the version it upgrades to, or the only version it names. */
    private static function targetMajor(string $heading): ?int
    {
        if (preg_match('/\bto\s+v?(\d+)(?:\.[\dx*]+)*/i', $heading, $m)) {
            return (int) $m[1];
        }
        if (preg_match_all('/\bv?(\d+)\.(?:\d+|x)(?:\.\d+)?\b/i', $heading, $m) && count($m[1]) >= 1) {
            return (int) max($m[1]);
        }

        return null;
    }

    private static function major(?string $version): ?int
    {
        return $version !== null && preg_match('/^v?(\d+)\./', $version, $m) ? (int) $m[1] : null;
    }
}
