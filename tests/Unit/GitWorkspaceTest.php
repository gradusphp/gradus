<?php

declare(strict_types=1);

namespace LaravelUpgrader\Tests\Unit;

use LaravelUpgrader\Upgrade\GitWorkspace;
use LaravelUpgrader\Upgrade\Shell;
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
}
