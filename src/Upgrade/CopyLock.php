<?php

declare(strict_types=1);

namespace LaravelUpgrader\Upgrade;

/**
 * One run at a time on a copy: two upgrades (or an upgrade and a verify) on the same folder switch vendor/ and
 * branches under each other's tests. The lock is an flock on <path>/.laravel-upgrader/run.lock, released by the
 * operating system when the process ends, however it ends.
 */
final class CopyLock
{
    /** @var resource|null */
    private $handle = null;

    public function __construct(private readonly string $path)
    {
    }

    public function acquire(): void
    {
        $dir = rtrim($this->path, '/') . '/.laravel-upgrader';
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return;
        }
        $handle = @fopen("{$dir}/run.lock", 'c');
        if ($handle === false) {
            return;
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            throw new UpgradeFailed("Another laravel-upgrader run is working on {$this->path}: wait for it to finish (two runs on one copy switch vendor/ and branches under each other).");
        }
        $this->handle = $handle;
    }

    public function release(): void
    {
        if ($this->handle !== null) {
            flock($this->handle, LOCK_UN);
            fclose($this->handle);
            $this->handle = null;
        }
    }

    public function __destruct()
    {
        $this->release();
    }
}
