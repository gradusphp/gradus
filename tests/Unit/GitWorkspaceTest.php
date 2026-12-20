<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Upgrade\GitWorkspace;
use Gradus\Upgrade\Shell;
use PHPUnit\Framework\TestCase;

final class GitWorkspaceTest extends TestCase
{
    public function testACommitWithPathsLeavesOtherStagedChangesOut(): void
    {
        $dir = sys_get_temp_dir() . '/lu-git-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $shell = new Shell();
        foreach ([['init', '-q'], ['config', 'user.email', 't@t'], ['config', 'user.name', 't']] as $args) {
            $shell->mustRun(['git', ...$args], $dir);
        }
        file_put_contents("{$dir}/a.php", "a\n");
        file_put_contents("{$dir}/b.php", "b\n");
        $shell->mustRun(['git', 'add', '.'], $dir);
        $shell->mustRun(['git', 'commit', '-qm', 'init'], $dir);
        file_put_contents("{$dir}/a.php", "a2\n");
        file_put_contents("{$dir}/b.php", "b2\n");
        $shell->mustRun(['git', 'add', 'b.php'], $dir); // a leftover someone staged

        (new GitWorkspace($dir, $shell))->commit('rule', ['a.php']);

        $files = trim($shell->run(['git', 'show', '--name-only', '--format=', 'HEAD'], $dir)->output);
        $left = trim($shell->run(['git', 'status', '--short'], $dir)->output);
        exec('rm -rf ' . escapeshellarg($dir));
        self::assertSame('a.php', $files);
        self::assertStringContainsString('b.php', $left);
    }

    public function testVendorKeptInGitAndFilesTheAppRewritesDoNotDirtyTheCopy(): void
    {
        $dir = sys_get_temp_dir() . '/lu-git-' . bin2hex(random_bytes(4));
        mkdir("{$dir}/vendor/a", 0777, true);
        mkdir("{$dir}/storage/app", 0777, true);
        mkdir("{$dir}/bootstrap/cache", 0777, true);
        file_put_contents("{$dir}/bootstrap/cache/packages.php", '1');
        file_put_contents("{$dir}/vendor/a/x.php", '1');
        file_put_contents("{$dir}/storage/app/list.json", '1');
        file_put_contents("{$dir}/.env", 'APP_ENV=production');
        file_put_contents("{$dir}/INSTALLING", '');
        file_put_contents("{$dir}/.gitignore", "/node_modules\n");
        $shell = new Shell();
        foreach ([['init', '-q'], ['add', '.'], ['-c', 'user.email=t@t', '-c', 'user.name=t', 'commit', '-qm', 'init']] as $args) {
            $shell->mustRun(['git', ...$args], $dir);
        }
        $git = new GitWorkspace($dir, $shell);

        self::assertTrue($git->untrackVendor());
        file_put_contents("{$dir}/vendor/a/x.php", '2');
        file_put_contents("{$dir}/storage/app/list.json", '2');
        file_put_contents("{$dir}/bootstrap/cache/packages.php", '2'); // Composer's scripts write it again
        file_put_contents("{$dir}/.env", 'APP_ENV=local');
        unlink("{$dir}/INSTALLING"); // the app deletes it when it first runs
        self::assertSame(['.env', 'bootstrap/cache/packages.php', 'storage/app/list.json', 'INSTALLING'], $git->ignoreRuntimeChanges());

        self::assertSame('', trim($shell->run(['git', 'status', '--porcelain'], $dir)->output));
        self::assertFileExists("{$dir}/vendor/a/x.php");
        self::assertSame("/node_modules\n/vendor/\n", file_get_contents("{$dir}/.gitignore"));
        self::assertFalse($git->untrackVendor(), 'nothing left to take out');
        exec('rm -rf ' . escapeshellarg($dir));
    }

    public function testCompiledCachesKeptInGitLeaveIt(): void
    {
        $dir = sys_get_temp_dir() . '/lu-git-' . bin2hex(random_bytes(4));
        mkdir("{$dir}/bootstrap/cache", 0777, true);
        file_put_contents("{$dir}/bootstrap/cache/routes-v7.php", '1');
        file_put_contents("{$dir}/bootstrap/cache/.gitignore", "*\n!.gitignore\n");
        $shell = new Shell();
        foreach ([['init', '-q'], ['add', '-f', '.'], ['-c', 'user.email=t@t', '-c', 'user.name=t', 'commit', '-qm', 'init']] as $args) {
            $shell->mustRun(['git', ...$args], $dir);
        }
        $git = new GitWorkspace($dir, $shell);

        self::assertTrue($git->untrackCompiledCaches());
        file_put_contents("{$dir}/bootstrap/cache/routes-v7.php", '2');
        self::assertSame('', trim($shell->run(['git', 'status', '--porcelain'], $dir)->output));
        self::assertSame("bootstrap/cache/.gitignore", trim($shell->run(['git', 'ls-files', 'bootstrap'], $dir)->output));
        self::assertFalse($git->untrackCompiledCaches(), 'nothing left to take out');
        exec('rm -rf ' . escapeshellarg($dir));
    }

    public function testPublishedAssetsGoBackAndForksAreAddedAlsoWhenIgnored(): void
    {
        $dir = sys_get_temp_dir() . '/lu-git-' . bin2hex(random_bytes(4));
        mkdir("{$dir}/public/js", 0777, true);
        mkdir("{$dir}/packages/acme/x", 0777, true);
        file_put_contents("{$dir}/public/js/app.js", '1');
        file_put_contents("{$dir}/a.php", '1');
        file_put_contents("{$dir}/.gitignore", "packages\n");
        $shell = new Shell();
        foreach ([['init', '-q'], ['add', '.'], ['-c', 'user.email=t@t', '-c', 'user.name=t', 'commit', '-qm', 'init']] as $args) {
            $shell->mustRun(['git', ...$args], $dir);
        }
        file_put_contents("{$dir}/public/js/app.js", '2');
        file_put_contents("{$dir}/a.php", '2');
        file_put_contents("{$dir}/packages/acme/x/b.php", '1');
        $git = new GitWorkspace($dir, $shell);

        self::assertSame(['public/js/app.js'], $git->restorePublishedAssets());
        self::assertSame('2', file_get_contents("{$dir}/a.php"), 'only public/');
        $git->add(['packages/acme/x']);

        self::assertSame("A  packages/acme/x/b.php", trim($shell->run(['git', 'status', '--porcelain', 'packages'], $dir)->output));
        exec('rm -rf ' . escapeshellarg($dir));
    }

    public function testItWaitsForAnotherGitToLetTheIndexGo(): void
    {
        $dir = sys_get_temp_dir() . '/lu-git-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $shell = new Shell();
        $shell->mustRun(['git', 'init', '-q'], $dir);
        file_put_contents("{$dir}/a.php", "a\n");
        touch("{$dir}/.git/index.lock");
        $other = new \Symfony\Component\Process\Process([PHP_BINARY, '-r', 'usleep(800000); unlink($argv[1]);', "{$dir}/.git/index.lock"]);
        $other->start();

        $sha = (new GitWorkspace($dir, $shell))->commit('one', ['a.php']);
        $other->wait();
        exec('rm -rf ' . escapeshellarg($dir));
        self::assertNotNull($sha);
    }
}
