<?php

declare(strict_types=1);

namespace Gradus\Upgrade;

use Gradus\Upgrade\Rule\PhpFiles;
use Symfony\Component\Process\Process;

/**
 * Loads every class of the app with the installed packages, and tells which ones no longer load. Pages and tests show
 * only the classes they reach: a menu component whose getId($favorite) does not match Livewire 3's getId() took down
 * every page behind the sign-in, and no recorded page had it.
 */
final class ClassLoading
{
    private const RESTARTS = 60; // PHP stops at a class that does not match its parent, and is started again after it

    /** @return array<string, string>|null file => why its class does not load; null when it could not be checked */
    public static function failures(string $path, string $bin): ?array
    {
        $classes = self::classes($path);
        if ($classes === []) {
            return [];
        }
        // Copied out first: inside the .phar they are not files the app's PHP can run.
        $helper = (string) tempnam(sys_get_temp_dir(), 'gr-classes-');
        $list = (string) tempnam(sys_get_temp_dir(), 'gr-classes-');
        copy(__DIR__ . '/class-load-helper.php', $helper);
        file_put_contents($list, json_encode(array_keys($classes)));
        $names = array_keys($classes);
        $failures = [];
        try {
            for ($from = $starts = 0; $starts < self::RESTARTS; $starts++) {
                $process = new Process([$bin, $helper, $path, $list, (string) $from], $path, timeout: 180);
                \Gradus\Console\Activity::run($process, 'Loading the app\'s classes');
                $at = null;
                $done = false;
                foreach (explode("\n", $process->getOutput()) as $line) {
                    $event = ($p = strpos($line, '@@GR@@')) === false ? null : json_decode(substr($line, $p + 6), true);
                    if (isset($event['at'])) {
                        $at = (int) $event['at'];
                    } elseif (isset($event['failed']) && $at !== null) {
                        $failures[$classes[$names[$at]]] ??= str_replace($path . '/', '', (string) $event['failed']);
                    }
                    $done = $done || isset($event['done']);
                }
                if ($done) {
                    return $failures;
                }
                if ($at === null) {
                    return null; // the autoloader itself does not run
                }
                $from = $at + 1;
            }

            return $failures;
        } catch (\Symfony\Component\Process\Exception\ExceptionInterface) {
            return null;
        } finally {
            @unlink($helper);
            @unlink($list);
        }
    }

    /**
     * The app's own tests, or those of a module or of a package kept in packages/: no user runs them, and the test suite
     * says better what is wrong with them. Under app/, "tests" can be anything (an exam app's).
     */
    public static function isTest(string $file): bool
    {
        return preg_match('#^(?!app/)(?:.+/)?tests/#i', $file) === 1;
    }

    /** The classes Composer would find by their name: files of functions, or run as scripts, are never loaded. @return array<string, string> class => file */
    private static function classes(string $path): array
    {
        $composer = json_decode((string) @file_get_contents("{$path}/composer.json"), true);
        $classes = [];
        foreach ((array) ($composer['autoload']['psr-4'] ?? []) as $prefix => $folders) {
            foreach ((array) $folders as $folder) {
                $folder = trim((string) $folder, './') === '' ? '' : rtrim((string) preg_replace('#^\./#', '', (string) $folder), '/');
                if ($folder === '' || str_starts_with($folder, 'vendor')) {
                    continue;
                }
                foreach (PhpFiles::in($path, [$folder]) as $relative => $absolute) {
                    if (str_ends_with($relative, '.blade.php') || !str_starts_with($relative, $folder . '/')) {
                        continue;
                    }
                    $class = $prefix . str_replace('/', '\\', substr($relative, strlen($folder) + 1, -4));
                    $short = substr((string) strrchr('\\' . $class, '\\'), 1);
                    $code = (string) file_get_contents($absolute);
                    // Another namespace than its folder's: a local fork under an app's "Packages\\": "packages/", which its
                    // own composer.json loads. By this name it would only be declared twice.
                    $namespace = preg_match('/^\s*(?:<\?php\s+)?(?:declare\([^)]*\);\s*)?namespace\s+([\w\\\\]+)\s*[;{]/mi', $code, $m) ? $m[1] : '';
                    if (strcasecmp($namespace, substr($class, 0, -strlen($short) - 1)) !== 0) {
                        continue;
                    }
                    if (preg_match('/^\w+$/', $short) && preg_match('/^\s*(?:(?:abstract|final|readonly)\s+)*(?:class|interface|trait|enum)\s+' . $short . '\b/mi', $code)) {
                        $classes[$class] = $relative;
                    }
                }
            }
        }

        return $classes;
    }
}
