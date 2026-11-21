<?php

declare(strict_types=1);

namespace LaravelUpgrader\Upgrade;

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

    /** @return list<string> distinct errors logged since the mark: the message and the first frames in the app's own code */
    public function errorsSinceMark(int $limit = 12): array
    {
        clearstatcache();
        $errors = [];
        foreach ($this->files() as $file) {
            $from = $this->mark[$file] ?? 0;
            $size = (int) filesize($file);
            if ($size <= $from) {
                continue;
            }
            $handle = fopen($file, 'r');
            fseek($handle, max($from, $size - 4_000_000));
            $text = (string) stream_get_contents($handle);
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
                $errors[$key] = $message . ($frames !== [] ? "\n" . implode("\n", $frames) : '');
                if (count($errors) >= $limit) {
                    break 2;
                }
            }
        }

        return array_values($errors);
    }

    /** @return list<string> */
    private function files(): array
    {
        return glob("{$this->projectPath}/storage/logs/*.log") ?: [];
    }
}
