<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Setup\CopyCleanup;
use Gradus\Setup\WorkingCopies;
use Gradus\Upgrade\UpgradeFailed;
use PHPUnit\Framework\TestCase;

final class CopyCleanupTest extends TestCase
{
    private string $dir;

    private string $project;

    private string $copy;

    private string|false $config;

    protected function setUp(): void
    {
        $this->dir = realpath(sys_get_temp_dir()) . '/gradus-cleanup-' . bin2hex(random_bytes(4));
        $this->project = "{$this->dir}/shop";
        $this->copy = "{$this->dir}/shop-upgrade";
        mkdir($this->project, 0777, true);
        $this->config = getenv('XDG_CONFIG_HOME');
        putenv("XDG_CONFIG_HOME={$this->dir}/config");

        $this->git($this->project, 'init', '-q', '-b', 'master');
        file_put_contents("{$this->project}/composer.json", '{}');
        file_put_contents("{$this->project}/.env", "DB_DATABASE=shop\n");
        file_put_contents("{$this->project}/.gitignore", ".env\n");
        $this->git($this->project, 'add', '-A');
        $this->git($this->project, 'commit', '-q', '-m', 'start');
        exec('git clone -q ' . escapeshellarg($this->project) . ' ' . escapeshellarg($this->copy));
        WorkingCopies::remember($this->project, $this->copy, '8.3');
    }

    protected function tearDown(): void
    {
        putenv($this->config === false ? 'XDG_CONFIG_HOME' : "XDG_CONFIG_HOME={$this->config}");
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testAFreshCopyHasNothingToLose(): void
    {
        $cleanup = (new CopyCleanup($this->copy))->inspect();

        self::assertTrue($cleanup->safe());
        self::assertSame($this->project, $cleanup->source);
        self::assertNull($cleanup->database);
    }

    public function testAnUpgradeBranchNotInTheProjectBlocksUntilItIsFetched(): void
    {
        $this->upgradeCommit();
        $cleanup = (new CopyCleanup($this->copy))->inspect();
        self::assertFalse($cleanup->safe());
        self::assertSame(["git fetch {$this->copy} gradus/laravel-13:gradus/laravel-13"], array_values($cleanup->unsaved));

        // What cleanup tells the user to run, in the project.
        $this->git($this->project, 'fetch', '-q', $this->copy, 'gradus/laravel-13:gradus/laravel-13');
        self::assertTrue((new CopyCleanup($this->copy))->inspect()->safe());
    }

    public function testACommitOnlyInTheProjectsObjectStoreIsNotEnough(): void
    {
        $this->upgradeCommit();
        // Fetched without a branch to hold it (FETCH_HEAD only): gc may drop it, so it does not count.
        $this->git($this->project, 'fetch', '-q', $this->copy, 'gradus/laravel-13');

        self::assertFalse((new CopyCleanup($this->copy))->inspect()->safe());
    }

    public function testUncommittedChangesAndStashesBlock(): void
    {
        file_put_contents("{$this->copy}/composer.json", '{"name":"changed"}');
        $cleanup = (new CopyCleanup($this->copy))->inspect();
        self::assertSame(['composer.json'], $cleanup->uncommitted);
        self::assertFalse($cleanup->safe());

        $this->git($this->copy, 'stash', '-q');
        $cleanup = (new CopyCleanup($this->copy))->inspect();
        self::assertSame([], $cleanup->uncommitted);
        self::assertTrue($cleanup->stashed);
        self::assertFalse($cleanup->safe());
    }

    public function testNeverDropsTheProjectsDatabase(): void
    {
        WorkingCopies::recordDatabase($this->copy, 'mysql', 'shop');
        self::assertNull((new CopyCleanup($this->copy))->inspect()->database);

        WorkingCopies::recordDatabase($this->copy, 'mysql', 'shop_upgrade');
        self::assertSame('shop_upgrade', (new CopyCleanup($this->copy))->inspect()->database);
    }

    public function testRemovesOnlyAFolderInitMade(): void
    {
        $this->expectException(UpgradeFailed::class);
        (new CopyCleanup($this->project))->inspect();
    }

    public function testRemovesTheFolderAndItsRegistryEntry(): void
    {
        (new CopyCleanup($this->copy))->inspect()->removeFolder();

        self::assertDirectoryDoesNotExist($this->copy);
        self::assertDirectoryExists("{$this->project}/.git");
        self::assertFileExists("{$this->project}/composer.json");
        self::assertNull(WorkingCopies::copyOf($this->project));
    }

    public function testACopyMadeBeforeTheRenameMovesToItsNewFolder(): void
    {
        rename("{$this->copy}/.gradus", "{$this->copy}/.lockstep");
        mkdir("{$this->project}/.lockstep");

        self::assertSame($this->copy, WorkingCopies::copyOf($this->project));
        self::assertFileExists("{$this->copy}/.gradus/copy.json");
        self::assertDirectoryDoesNotExist("{$this->copy}/.lockstep");
        self::assertStringContainsString('/.gradus/', (string) file_get_contents("{$this->copy}/.git/info/exclude"));
        // A project is never touched, whatever folder it holds.
        self::assertDirectoryExists("{$this->project}/.lockstep");
        self::assertDirectoryDoesNotExist("{$this->project}/.gradus");
    }

    private function upgradeCommit(): void
    {
        $this->git($this->copy, 'checkout', '-q', '-b', 'gradus/laravel-13');
        file_put_contents("{$this->copy}/composer.json", '{"require":{"laravel/framework":"^13.0"}}');
        $this->git($this->copy, 'commit', '-q', '-am', 'Laravel 13');
    }

    private function git(string $dir, string ...$args): void
    {
        exec('git -C ' . escapeshellarg($dir) . ' -c user.email=t@sandbox.invalid -c user.name=t ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $out, $code);
        self::assertSame(0, $code, implode("\n", $out));
    }
}
