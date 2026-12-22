<?php

declare(strict_types=1);

namespace Gradus\Upgrade;


/**
 * Runs Rector with the compatibility rules of data/rector.json on a working copy. Rector (the versions of
 * data/rector/composer.lock) is installed on first use into the user's cache (~/.cache/gradus/rector), never into the
 * app or Gradus's folder; its
 * configuration is written to a temporary file, outside the app.
 */
final class RectorRunner
{
    /** @var array{rules: list<array<string, mixed>>, laravel?: list<array<string, mixed>>} */
    private array $data;

    public function __construct(private readonly Shell $shell = new Shell(), ?string $file = null, private readonly ?string $composer = null, private readonly ?string $tools = null)
    {
        $json = json_decode((string) file_get_contents($file ?? dirname(__DIR__, 2) . '/data/rector.json'), true);
        unset($json['_comment'], $json['_comment_laravel'], $json['_comment_packages']);
        $this->data = $json;
    }

    /**
     * Rules for code moving to $php that must still run on $lowest (the PHP the servers leave).
     *
     * @return list<array{rule: string, php: string, needs: string, auto: bool, why: string}>
     */
    public function rulesFor(string $php, bool $auto, ?string $lowest = null): array
    {
        return array_values(array_filter($this->data['rules'], static fn (array $r) => $r['auto'] === $auto && version_compare($r['php'], $php, '<=')
            && version_compare($r['needs'] ?? '7.1', $lowest ?? $php, '<=')));
    }

    /**
     * rector-laravel rules for the majors a Laravel step crosses (after $from, up to $to).
     *
     * @return list<array<string, mixed>>
     */
    public function laravelRulesFor(int $from, int $to, bool $auto): array
    {
        return array_values(array_filter($this->data['laravel'] ?? [], static fn (array $r) => $r['auto'] === $auto && $r['laravel'] > $from && $r['laravel'] <= $to));
    }

    /**
     * Renames of the packages the step moved to the major that makes them (from below it to it or past it).
     *
     * @param array<string, string> $before locked versions before the step
     * @param array<string, string> $after locked versions now
     * @return list<array<string, mixed>>
     */
    public function packageRulesFor(array $before, array $after, bool $auto): array
    {
        $major = static fn (?string $v) => $v !== null && preg_match('/^v?(\d+)\./', $v, $m) ? (int) $m[1] : null;

        return array_values(array_filter($this->data['packages'] ?? [], static fn (array $r) => $r['auto'] === $auto && !isset($r['rename_namespace']) && !isset($r['rename_class'])
            && ($b = $major($before[$r['package']] ?? null)) !== null && ($a = $major($after[$r['package']] ?? null)) !== null
            && $b < $r['major'] && $a >= $r['major']));
    }

    /**
     * Applies (or, with $dryRun, only computes) the rules on the app's own code.
     *
     * @param list<array{rule: string, php: string, auto: bool, why: string}> $rules
     * @return array{files: list<string>, rules: array<string, int>, diffs: array<string, string>, errors?: int} relative paths, applications per rule, diff per file, files it could not process
     */
    public function run(string $projectPath, array $rules, bool $dryRun, ?string $targetPhp = null): array
    {
        $empty = ['files' => [], 'rules' => [], 'diffs' => []];
        $paths = array_values(array_filter(array_map(static fn (string $d) => "{$projectPath}/{$d}", \Gradus\Project\AppFolders::with($projectPath, ['app', 'src', 'database', 'routes', 'config', 'tests', 'modules', 'Modules'])), 'is_dir'));
        if ($rules === [] || $paths === []) {
            return $empty;
        }
        // Rector runs on Gradus's own PHP (8.3+), whatever the step's: it does not load the app (see below), the
        // target comes from withPhpVersion, and rector-laravel needs PHP 8.3 to install (seen on a fresh Linux box,
        // installing on a step's PHP 8.2).
        $php = PHP_BINARY;
        $rector = $this->binary($php);
        $config = tempnam(sys_get_temp_dir(), 'lu-rector-') . '.php';
        // A cache of its own, new each time: Rector skips files it saw in an earlier run (a dry run with other rules
        // included), and its usual cache is one folder for the whole computer, which two upgrades at once (or the
        // app's own Rector) empty under each other's feet.
        $cache = "{$config}.cache";
        file_put_contents($config, "<?php\n// Written by Gradus: compatibility rules only.\nreturn Rector\\Config\\RectorConfig::configure()\n"
            . '    ->withPaths(' . var_export($paths, true) . ")\n"
            . '    ->withCache(' . var_export($cache, true) . ")\n"
            // No autoload of the app: its autoload "files" would run its own code; the rules here need none.
            // The target PHP, not the app's config.platform.php (the step's lower end): rules about deprecations of a
            // newer PHP are skipped otherwise.
            . ($targetPhp !== null && preg_match('/^(\d+)\.(\d+)/', $targetPhp, $v) ? '    ->withPhpVersion(' . ((int) $v[1] * 10000 + (int) $v[2] * 100) . ")\n" : '')
            . self::rulesConfig($rules) . ";\n");
        try {
            $result = $this->shell->run([$php, '-d', 'memory_limit=2G', $rector, 'process', "--config={$config}", '--output-format=json', '--no-progress-bar', ...($dryRun ? ['--dry-run'] : [])], $projectPath, 1800);
        } finally {
            @unlink($config);
            @unlink(substr($config, 0, -4));
            $this->shell->run(['rm', '-rf', $cache], sys_get_temp_dir(), 60);
        }
        $json = json_decode(trim($result->output), true);
        if (!is_array($json)) {
            // Symfony Console prints the command's whole usage after the error: the error is what helps.
            $why = preg_match('/^\s*In \S+ line \d+:\s*(?>\r\n|\n|\r)(.+?)(?>\r\n|\n|\r)\s*(?>\r\n|\n|\r)/ms', $result->output . "\n" . $result->errorOutput, $e) ? trim((string) preg_replace('/\s+/', ' ', $e[1]))
                // PHP stopped while loading the app's own files: that line, not the end of its stack trace.
                : (preg_match('/^.*?((?:Fatal error|Parse error|Uncaught \w+):? .+)$/mi', $result->output . "\n" . $result->errorOutput, $e) ? trim($e[1]) : $result->tail());
            throw new UpgradeFailed("Rector did not run:\n" . $why);
        }
        // Files Rector could not process would pass as "nothing to change": say so instead.
        $errors = array_values(array_filter(array_map(static fn ($e) => is_array($e) ? (string) ($e['message'] ?? '') . (isset($e['file']) ? " in {$e['file']}" . (isset($e['line']) ? ":{$e['line']}" : '') : '') : (string) $e, $json['errors'] ?? [])));
        // One file it cannot read (broken in the app itself) says nothing about the others, which it did look at.
        $general = array_filter($json['errors'] ?? [], static fn ($e) => !is_array($e) || !isset($e['file']));
        if ($errors !== [] && $general !== [] && ($json['file_diffs'] ?? []) === []) {
            throw new UpgradeFailed('Rector could not process the code: ' . mb_strimwidth(trim($errors[0]), 0, 300, '…'));
        }
        $out = $empty;
        $out['errors'] = count($errors);
        foreach ($json['file_diffs'] ?? [] as $diff) {
            $file = (string) $diff['file'];
            $relative = str_starts_with($file, $projectPath . '/') ? substr($file, strlen($projectPath) + 1) : ltrim((string) preg_replace('#^(\.\./)+#', '', $file), '/');
            $out['files'][] = $relative;
            $out['diffs'][$relative] = (string) ($diff['diff'] ?? '');
            foreach ($diff['applied_rectors'] ?? [] as $rule) {
                $short = substr((string) strrchr('\\' . $rule, '\\'), 1);
                $out['rules'][$short] = ($out['rules'][$short] ?? 0) + 1;
            }
        }

        return $out;
    }

    /**
     * The rules as Rector configuration calls: plain rule classes, and the renames rector-laravel configures.
     *
     * @param list<array<string, mixed>> $rules
     */
    private static function rulesConfig(array $rules): string
    {
        $q = static fn (string $v) => var_export($v, true);
        $plain = [];
        $methods = [];
        $properties = [];
        $classes = [];
        $namespaces = [];
        $visibility = [];
        foreach ($rules as $r) {
            if (isset($r['rule'])) {
                $plain[] = '\\' . ltrim((string) $r['rule'], '\\') . '::class';
            } elseif (isset($r['rename_method'])) {
                $methods[] = 'new \\Rector\\Renaming\\ValueObject\\MethodCallRename(' . implode(', ', array_map($q, $r['rename_method'])) . ')';
            } elseif (isset($r['rename_property'])) {
                $properties[] = 'new \\Rector\\Renaming\\ValueObject\\RenameProperty(' . implode(', ', array_map($q, $r['rename_property'])) . ')';
            } elseif (isset($r['rename_class'])) {
                $classes += $r['rename_class'];
            } elseif (isset($r['rename_namespace'])) {
                $namespaces += $r['rename_namespace'];
            } elseif (isset($r['public_method'])) {
                $visibility[] = 'new \\Rector\\Visibility\\ValueObject\\ChangeMethodVisibility(' . implode(', ', array_map($q, $r['public_method'])) . ', \\Rector\\ValueObject\\Visibility::PUBLIC)';
            }
        }
        $config = $plain !== [] ? '    ->withRules([' . implode(', ', $plain) . "])\n" : '';
        foreach ([
            ['\\Rector\\Renaming\\Rector\\MethodCall\\RenameMethodRector::class', $methods],
            ['\\Rector\\Renaming\\Rector\\PropertyFetch\\RenamePropertyRector::class', $properties],
            ['\\Rector\\Visibility\\Rector\\ClassMethod\\ChangeMethodVisibilityRector::class', $visibility],
        ] as [$rule, $items]) {
            if ($items !== []) {
                $config .= "    ->withConfiguredRule({$rule}, [" . implode(', ', $items) . "])\n";
            }
        }
        // rename_namespace is Gradus's own rule (PackageNamespaceRule): Rector 2 has none for it.
        if ($classes !== []) {
            $config .= '    ->withConfiguredRule(\\Rector\\Renaming\\Rector\\Name\\RenameClassRector::class, ' . var_export($classes, true) . ")\n";
        }

        return rtrim($config);
    }

    /**
     * Rector's entry script, installed into the cache on first use from data/rector/composer.lock: the exact versions
     * CI tested, the same for everyone. A new lock (a Gradus release with a newer Rector) installs into a new folder.
     */
    public function binary(string $php): string
    {
        $tools = $this->tools ?? dirname(__DIR__, 2) . '/data/rector';
        $json = (string) file_get_contents("{$tools}/composer.json");
        $lock = (string) file_get_contents("{$tools}/composer.lock");
        $base = getenv('XDG_CACHE_HOME') ?: ((getenv('HOME') ?: '') !== '' ? getenv('HOME') . '/.cache' : sys_get_temp_dir());
        $dir = rtrim($base, '/') . '/gradus/rector/' . substr(hash('sha256', $json . $lock), 0, 12);
        $bin = "{$dir}/vendor/bin/rector";
        if (is_file($bin)) {
            return $bin;
        }
        // Installed aside, then moved into place: another upgrade starting now must not find half of it.
        $final = $dir;
        $dir .= '.' . getmypid() . '.part';
        @mkdir($dir, 0755, true);
        // Copied out of Gradus's folder (it may be inside the .phar): Composer works in the cache only.
        file_put_contents("{$dir}/composer.json", $json);
        file_put_contents("{$dir}/composer.lock", $lock);
        $composer = ComposerBinary::resolve($this->composer);
        $install = $this->shell->run([$php, $composer, 'install', '--no-dev', '--no-plugins', '--no-scripts', '--no-interaction', '--no-progress', '--working-dir', $dir], $dir, 600);
        $installed = $install->ok() && is_file("{$dir}/vendor/bin/rector");
        if ($installed && !is_file($bin)) {
            if (is_dir($final)) { // what an interrupted install left there
                $this->shell->run(['rm', '-rf', $final], sys_get_temp_dir(), 60);
            }
            @rename($dir, $final);
        }
        if (is_dir($dir)) {
            $this->shell->run(['rm', '-rf', $dir], sys_get_temp_dir(), 60);
        }
        if (!$installed || !is_file($bin)) {
            throw new UpgradeFailed("Rector could not be installed into {$final}:\n" . $install->tail());
        }

        return $bin;
    }
}
