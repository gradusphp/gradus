<?php

declare(strict_types=1);

namespace LaravelUpgrader\Verify;

use LaravelUpgrader\Baseline\Difference;
use LaravelUpgrader\Baseline\LoginFailed;
use LaravelUpgrader\Baseline\TestUser;
use LaravelUpgrader\Baseline\TestUserManager;
use LaravelUpgrader\Upgrade\AppLog;
use LaravelUpgrader\Upgrade\BaselineVerifier;
use LaravelUpgrader\Upgrade\Composer;
use LaravelUpgrader\Upgrade\GitWorkspace;
use LaravelUpgrader\Upgrade\Migration;
use LaravelUpgrader\Upgrade\PhpBinaries;
use LaravelUpgrader\Upgrade\Shell;
use LaravelUpgrader\Upgrade\TestSuite;
use LaravelUpgrader\Upgrade\UpgradeFailed;
use LaravelUpgrader\Upgrade\UpgradeRunner;

/**
 * Verifies a change made by someone else (a Laravel Shift pull request, a colleague's upgrade branch, a manual
 * `composer update`): the app's tests on the base and on the change, compared by name; the baseline (recorded on the
 * base) against the change; code left on an API the change's packages removed; errors the app logged.
 * Nothing is committed: the copy ends on the branch it was on.
 */
final class ChangeVerifier
{
    /** @var callable(string): void */
    private $progress;

    /** @param array<string, string> $phpBinaries */
    public function __construct(
        private readonly string $path,
        private readonly Shell $shell = new Shell(),
        private readonly array $phpBinaries = [],
        private readonly ?string $composerBinary = null,
        ?callable $progress = null,
    ) {
        $this->progress = $progress ?? static function (string $m): void {
        };
    }

    public function verify(string $base, ?string $head, string $phpBefore, string $phpAfter, ?string $baselineDir, ?string $loginPassword,
        bool $runTests = true, bool $testDbIsDisposable = false, bool $keepTestUser = false): VerifyResult
    {
        $git = new GitWorkspace($this->path, $this->shell);
        $git->assertReady();
        $start = $git->currentBranch();
        $head ??= $start;
        foreach ([$base, $head] as $ref) {
            if (!$this->shell->run(['git', 'rev-parse', '--verify', '--quiet', "{$ref}^{commit}"], $this->path, 30)->ok()) {
                throw new UpgradeFailed("No commit or branch named {$ref} in {$this->path}.");
            }
        }
        $binaries = new PhpBinaries($this->shell, $this->phpBinaries);
        [$before, $after] = [$binaries->for($phpBefore), $binaries->for($phpAfter)];
        $composer = new Composer($this->path, $this->shell, $this->composerBinary);
        $suite = new TestSuite($this->path, $this->shell);
        $verifier = new BaselineVerifier($this->path, $baselineDir ?? "{$this->path}/.laravel-upgrader/baseline", $loginPassword);
        $result = new VerifyResult($base, $head, $phpBefore, $phpAfter);
        $createdUser = false;

        try {
            // The base: the reference for tests and for what the baseline already sees differently on its own.
            ($this->progress)("Base {$base} on PHP {$phpBefore}: installing its lock…");
            $this->checkout($base);
            $this->mustInstall($composer, $before, $base);
            $lockBefore = UpgradeRunner::locked($this->path);
            $tests = $runTests && $suite->exists() ? $suite : null;
            if ($tests !== null && ($reason = $tests->unsafeReason($testDbIsDisposable)) !== null) {
                throw new UpgradeFailed($reason);
            }
            $testsBefore = null;
            if ($tests !== null) {
                ($this->progress)('Running the tests on the base…');
                $testsBefore = $tests->run($before);
            }
            $unstable = [];
            if ($verifier->available()) {
                if (($email = $verifier->ensureTestUser($before)) !== null) {
                    $createdUser = true;
                    ($this->progress)("Test user {$email} created again for the baseline.");
                }
                ($this->progress)('Comparing the base with the baseline (pages that differ already are not blamed on the change)…');
                foreach ($verifier->verify($before) as $d) {
                    if ($d->severity !== Difference::INFO) {
                        $unstable[$d->subject] = true;
                    }
                }
                $result->unstable = array_keys($unstable);
            }

            // The change.
            ($this->progress)("Change {$head} on PHP {$phpAfter}: installing its lock…");
            $this->checkout($head);
            $install = $composer->install($after);
            if (!$install->ok()) {
                $needs = preg_match('/require a PHP version "?>= ?(\d+\.\d+)/', $install->output, $m) ? $m[1] : null;
                $result->problems[] = "composer install fails on {$head} with PHP {$phpAfter}"
                    . ($needs !== null ? ": its lock requires PHP {$needs} or newer, while composer.json allows {$phpAfter}. Servers on PHP {$phpAfter} could not install it; pass --php-after={$needs} to verify the rest anyway." : ":\n" . $install->tail());
                $result->stoppedEarly = true;
                // The test user was created on the base: remove it there, where vendor/ works.
                if ($createdUser && !$keepTestUser) {
                    $this->checkout($base);
                    $composer->install($before);
                    $this->removeTestUser($before, $result);
                    $createdUser = false;
                }

                return $result;
            }
            $lockAfter = UpgradeRunner::locked($this->path);
            $result->packages = self::packageChanges($lockBefore, $lockAfter);

            $log = new AppLog($this->path);
            $log->mark();
            if ($tests !== null && $testsBefore !== null) {
                ($this->progress)('Running the tests on the change…');
                $testsAfter = $tests->run($after);
                $result->testsBefore = $testsBefore->count();
                $result->testsAfter = $testsAfter->count();
                $result->newFailures = $testsAfter->newFailuresSince($testsBefore);
                $result->missingTests = $testsAfter->missingSince($testsBefore);
                $result->fixedTests = array_keys(array_diff_key($testsBefore->failed, $testsAfter->failed, array_flip($result->missingTests)));
            }
            if ($verifier->available()) {
                ($this->progress)('Comparing the change with the baseline…');
                try {
                    foreach ($verifier->verify($after) as $d) {
                        if (isset($unstable[$d->subject]) && $d->severity !== Difference::INFO) {
                            continue;
                        }
                        $result->differences[] = $d;
                    }
                } catch (UpgradeFailed | LoginFailed $e) {
                    // It worked on the base: on the change, failing to serve or sign in is a finding, not a tool error.
                    $result->problems[] = "The pages could not be compared on {$head} with PHP {$phpAfter}: " . $e->getMessage();
                }
            }
            foreach (Migration::installed($lockAfter) as $migration) {
                if (($left = $migration->residueIn($this->path)) !== []) {
                    $result->residue[$migration->title] = $left;
                }
            }
            $result->logged = $log->errorsSinceMark();

            return $result;
        } finally {
            if ($createdUser && !$keepTestUser) {
                $this->removeTestUser($after, $result);
            }
            if ($git->currentBranch() !== $start) {
                $this->checkout($start);
                if (!$composer->install($start === $base ? $before : $after)->ok()) {
                    $result->notes[] = "vendor/ could not be installed back for {$start}: run composer install with the PHP it needs.";
                }
            }
        }
    }

    private function removeTestUser(string $php, VerifyResult $result): void
    {
        if (TestUser::load($this->path) === null) {
            return;
        }
        try {
            (new TestUserManager($this->path, $php))->remove();
        } catch (\Throwable) {
            $result->notes[] = 'The test user could not be removed: run laravel-upgrader test-user:remove.';
        }
    }

    private function checkout(string $ref): void
    {
        $this->shell->mustRun(['git', 'checkout', '--quiet', $ref], $this->path, 120);
    }

    private function mustInstall(Composer $composer, string $php, string $ref): void
    {
        $result = $composer->install($php);
        if (!$result->ok()) {
            throw new UpgradeFailed("composer install fails on {$ref}:\n" . $result->tail());
        }
    }

    /**
     * @param array<string, string> $before
     * @param array<string, string> $after
     * @return list<string> "name 1.2 → 2.0", "name added 1.0", "name removed"
     */
    public static function packageChanges(array $before, array $after): array
    {
        $changes = [];
        foreach ($after as $name => $version) {
            if (!isset($before[$name])) {
                $changes[] = "{$name} added ({$version})";
            } elseif ($before[$name] !== $version) {
                $changes[] = "{$name} {$before[$name]} → {$version}";
            }
        }
        foreach (array_diff_key($before, $after) as $name => $version) {
            $changes[] = "{$name} removed (was {$version})";
        }
        sort($changes);

        return $changes;
    }
}
