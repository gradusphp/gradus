<?php

declare(strict_types=1);

namespace Gradus\Upgrade;

/**
 * The app's own log (storage/logs/*.log): what it wrote while being verified explains a broken page
 * better than the error page does. Read only from the position marked before the verification.
 */
final class AppLog
{
    /** @var array<string, int> file => size at the mark */
    private array $mark = [];

    public function __construct(private readonly string $projectPath)
    {
    }

    public function mark(): void
    {
        clearstatcache();
        $this->mark = [];
        foreach ($this->files() as $file) {
            $this->mark[$file] = (int) filesize($file);
        }
    }

    /**
     * Distinct errors logged since the mark: the message and the first frames in the app's own code. Those the app did
     * not log before the mark come first: a page that always failed says nothing about what broke.
     *
     * @return list<string>
     */
    public function errorsSinceMark(int $limit = 12): array
    {
        clearstatcache();
        $errors = $older = [];
        foreach ($this->files() as $file) {
            $from = $this->mark[$file] ?? 0;
            $size = (int) filesize($file);
            if ($size <= $from) {
                continue;
            }
            $handle = fopen($file, 'r');
            fseek($handle, max($from, $size - 4_000_000));
            $text = (string) stream_get_contents($handle);
            fseek($handle, max(0, $from - 4_000_000));
            $earlier = $from > 0 ? (string) fread($handle, min($from, 4_000_000)) : '';
            fclose($handle);
            foreach (preg_split('/^(?=\[\d{4}-\d\d-\d\d[ T][\d:.+-]+\] \w+\.[A-Z]+:)/m', $text) ?: [] as $entry) {
                if (!preg_match('/^\[[^\]]+\] \w+\.(ERROR|CRITICAL|ALERT|EMERGENCY): (.*)$/m', $entry, $m)) {
                    continue;
                }
                $message = mb_strimwidth(preg_replace('/\s*\{"(userId|exception)".*$/', '', $m[2]) ?? $m[2], 0, 400, '…');
                $frames = [];
                preg_match_all('/^#\d+ (' . preg_quote($this->projectPath, '/') . '\/(?!vendor\/)\S+)/m', $entry, $f);
                foreach (array_slice(array_unique($f[1]), 0, 3) as $frame) {
                    $frames[] = '    at ' . substr($frame, strlen($this->projectPath) + 1);
                }
                $key = $message;
                // As it was written there: the message above is shortened.
                if (str_contains($earlier, substr((string) preg_replace('/\s*\{"(userId|exception)".*$/', '', $m[2]), 0, 200))) {
                    $older[$key] = true;
                }
                $errors[$key] = $message . ($frames !== [] ? "\n" . implode("\n", $frames) : '');
            }
        }

        return array_slice(array_values([...array_diff_key($errors, $older), ...array_intersect_key($errors, $older)]), 0, $limit);
    }

    /** @return list<string> */
    private function files(): array
    {
        return glob("{$this->projectPath}/storage/logs/*.log") ?: [];
    }
}
