<?php

declare(strict_types=1);

namespace Gradus\Upgrade;

/**
 * The official upgrade guides, item by item, and who covers each one (data/upgrade-guides.json). After a Laravel step,
 * the items Gradus cannot change safely on its own (behavior that changed, an API used in a way no rule can rewrite)
 * are checked in the app's code: what matches is listed under "Review before merging". These checks never stop the
 * upgrade and never edit anything.
 */
final class UpgradeGuide
{
    private const SHOWN = 4;

    /** @var array<string, array{url: string, source: string, items: list<array<string, mixed>>}> */
    private array $guides;

    public function __construct(?string $file = null)
    {
        $data = json_decode((string) file_get_contents($file ?? dirname(__DIR__, 2) . '/data/upgrade-guides.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->guides = $data['guides'];
    }

    /** @return array<string, array{url: string, source: string, items: list<array<string, mixed>>}> major => guide */
    public function guides(): array
    {
        return $this->guides;
    }

    /**
     * The review lines for the majors a step reaches: "Laravel 11 (Modifying Columns): file:line, file:line — what to check".
     *
     * @param list<int> $majors
     * @return list<string>
     */
    public function reviewIn(string $projectPath, array $majors): array
    {
        $lines = [];
        foreach ($majors as $major) {
            foreach ($this->guides[(string) $major]['items'] ?? [] as $item) {
                foreach ($item['check'] ?? [] as $check) {
                    $places = self::places($projectPath, $check);
                    if ($places === []) {
                        continue;
                    }
                    $shown = array_slice($places, 0, self::SHOWN);
                    $more = count($places) - count($shown);
                    $lines[] = "Laravel {$major} ({$item['title']}): " . implode(', ', $shown) . ($more > 0 ? " and {$more} more" : '') . " — {$check['message']}.";
                }
            }
        }

        return $lines;
    }

    /** @param array{pattern: string, message: string, paths?: list<string>, files?: list<string>, absent?: bool, multiline?: bool} $check @return list<string> */
    private static function places(string $projectPath, array $check): array
    {
        $regex = '#' . str_replace('#', '\#', $check['pattern']) . '#';
        if (isset($check['files'])) {
            $found = [];
            foreach ($check['files'] as $file) {
                if (!is_file("{$projectPath}/{$file}")) {
                    continue;
                }
                $code = (string) file_get_contents("{$projectPath}/{$file}");
                if (!empty($check['absent'])) {
                    if (!preg_match($regex, $code)) {
                        $found[] = $file;
                    }
                    continue;
                }
                foreach (preg_split('/\R/', $code) ?: [] as $i => $line) {
                    if (preg_match($regex, $line)) {
                        $found[] = "{$file}:" . ($i + 1);
                    }
                }
            }

            return $found;
        }
        $found = [];
        foreach ($check['paths'] ?? [] as $dir) {
            if (!is_dir("{$projectPath}/{$dir}")) {
                continue;
            }
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("{$projectPath}/{$dir}", \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $relative = substr($file->getPathname(), strlen($projectPath) + 1);
                if (!empty($check['multiline'])) {
                    // A pattern over the whole file (a closure's body): reported at the line where the match starts.
                    $code = (string) file_get_contents($file->getPathname());
                    if (preg_match_all($regex . 's', $code, $m, PREG_OFFSET_CAPTURE)) {
                        foreach ($m[0] as [, $offset]) {
                            $found["{$relative}:" . (substr_count($code, "\n", 0, $offset) + 1)] = true;
                        }
                    }
                    continue;
                }
                foreach (file($file->getPathname()) ?: [] as $i => $line) {
                    if (preg_match($regex, $line)) {
                        $found["{$relative}:" . ($i + 1)] = true;
                    }
                }
            }
        }
        ksort($found);

        return array_keys($found);
    }
}
