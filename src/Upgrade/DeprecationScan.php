<?php

declare(strict_types=1);

namespace LaravelUpgrader\Upgrade;

/**
 * Code the target PHP compiles with deprecation warnings (an implicitly nullable parameter, "${var}"…), found with
 * `php -l`: nothing of the app runs. What is left here works today and breaks on the next major PHP.
 */
final class DeprecationScan
{
    private const DIRS = ['app', 'src', 'database', 'routes', 'config', 'tests', 'modules', 'Modules'];

    public function __construct(private readonly Shell $shell = new Shell())
    {
    }

    /** @return list<string> "file:line message" */
    public function scan(string $projectPath, string $php): array
    {
        $found = [];
        foreach (self::DIRS as $dir) {
            if (!is_dir("{$projectPath}/{$dir}")) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("{$projectPath}/{$dir}", \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if (!$file->isFile() || !str_ends_with($file->getFilename(), '.php') || str_ends_with($file->getFilename(), '.blade.php')) {
                    continue;
                }
                $result = $this->shell->run([$php, '-d', 'error_reporting=E_ALL', '-d', 'display_errors=stderr', '-l', $file->getPathname()], $projectPath, 60);
                foreach (preg_split('/\R/', $result->errorOutput . "\n" . $result->output) ?: [] as $line) {
                    if (preg_match('/Deprecated:\s*(.+?) in (.+?) on line (\d+)/', $line, $m)) {
                        $relative = str_starts_with($m[2], $projectPath . '/') ? substr($m[2], strlen($projectPath) + 1) : $m[2];
                        $found[] = "{$relative}:{$m[3]} {$m[1]}";
                    }
                }
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * Packages whose files Composer loads on every request (autoload "files") and that the given PHP compiles with
     * deprecation warnings: printed before the app's error handler exists, they break headers where errors show.
     *
     * @return array<string, string> package => first warning
     */
    public function vendorAtLoad(string $projectPath, string $php): array
    {
        $map = "{$projectPath}/vendor/composer/autoload_files.php";
        if (!is_file($map)) {
            return [];
        }
        $files = (static fn () => require $map)();
        $found = [];
        foreach (is_array($files) ? $files : [] as $file) {
            if (!is_string($file) || !preg_match('#/vendor/([^/]+/[^/]+)/#', $file, $p) || isset($found[$p[1]]) || !is_file($file)) {
                continue;
            }
            $result = $this->shell->run([$php, '-d', 'error_reporting=E_ALL', '-d', 'display_errors=stderr', '-l', $file], $projectPath, 60);
            if (preg_match('/Deprecated:\s*(.+?) in /', $result->errorOutput . "\n" . $result->output, $m)) {
                $found[$p[1]] = trim($m[1]);
            }
        }

        return $found;
    }
}
