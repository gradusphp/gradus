<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Console\Application;
use Gradus\Setup\CopyCleanup;
use Gradus\Setup\FileCopy;
use Gradus\Setup\WorkingCopies;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** A project without git: copied file by file, git in the copy only, kept with export, then cleaned up. */
final class WithoutGitTest extends TestCase
{
    private string $dir;
    private string $project;
    private string $copy;
    private string|false $config;

    protected function setUp(): void
    {
        $this->dir = realpath(sys_get_temp_dir()) . '/gradus-nogit-' . bin2hex(random_bytes(4));
        $this->project = "{$this->dir}/shop";
        $this->copy = "{$this->dir}/shop-upgrade";
        $this->config = getenv('XDG_CONFIG_HOME');
        putenv("XDG_CONFIG_HOME={$this->dir}/config");
        // An old app as found on a server: code next to dumps, backups, credentials and editor deployment settings.
        foreach ([
            'composer.json' => '{"require": {"php": "^8.1"}}', 'artisan' => '<?php', 'app/Models/User.php' => '<?php class User {}',
            'app/Old.php' => '<?php // removed by the upgrade', 'resources/views/home.blade.php' => 'Hi', '.env' => 'DB_PASSWORD=secret', '.env.production' => 'DB_PASSWORD=live',
            '.env.example' => 'DB_PASSWORD=', '.env.example.complete' => 'A=', 'leads.sql' => 'INSERT INTO leads', 'backup-2019.zip' => 'PK', 'sftp-config.json' => '{"password": "x"}',
            '.vscode/sftp.json' => '{"password": "x"}', 'vendor/autoload.php' => '<?php', 'node_modules/x/index.js' => '', 'storage/logs/laravel.log' => 'log',
            'storage/app/public/invoice.pdf' => '%PDF', 'storage/oauth-private.key' => 'KEY', 'database/database.sqlite' => 'SQLite', 'public/index.php' => '<?php',
        ] as $file => $content) {
            @mkdir(dirname("{$this->project}/{$file}"), 0777, true);
            file_put_contents("{$this->project}/{$file}", $content);
        }
    }

    protected function tearDown(): void
    {
        putenv($this->config === false ? 'XDG_CONFIG_HOME' : "XDG_CONFIG_HOME={$this->config}");
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testTheCopyHasTheCodeOnlyAndItsOwnGit(): void
    {
        $files = new FileCopy();
        $copy = $files->create($this->project, $this->copy);

        foreach (['app/Models/User.php', 'resources/views/home.blade.php', '.env.example', '.env.example.complete', 'public/index.php', 'artisan'] as $kept) {
            self::assertFileExists("{$copy}/{$kept}");
        }
        foreach (['.env', '.env.production', 'leads.sql', 'backup-2019.zip', 'sftp-config.json', '.vscode', 'vendor', 'node_modules', 'storage/logs/laravel.log', 'storage/app/public/invoice.pdf', 'storage/oauth-private.key', 'database/database.sqlite'] as $left) {
            self::assertFileDoesNotExist("{$copy}/{$left}", "{$left} must not travel");
            self::assertArrayHasKey(str_starts_with($left, 'storage/') ? 'storage' : $left, $files->left);
        }
        self::assertDirectoryExists("{$copy}/storage/framework/views", 'runtime folders are made again');
        self::assertDirectoryDoesNotExist("{$this->project}/.git", 'the project is only read');

        exec('git -C ' . escapeshellarg($copy) . ' log --format=%s', $log);
        self::assertSame(['The project as it was, copied by gradus init'], $log);
        exec('git -C ' . escapeshellarg($copy) . ' ls-files .env.example.complete', $tracked);
        self::assertSame(['.env.example.complete'], $tracked, 'templates are kept in git too');
        mkdir("{$copy}/storage/clockwork");
        file_put_contents("{$copy}/storage/clockwork/1.json", '{}');
        // What init and upgrade add later (vendor, .env) stays out of git without touching the app's .gitignore.
        mkdir("{$copy}/vendor");
        file_put_contents("{$copy}/vendor/autoload.php", '<?php');
        file_put_contents("{$copy}/.env", 'DB_DATABASE=shop_upgrade');
        exec('git -C ' . escapeshellarg($copy) . ' status --porcelain', $status);
        self::assertSame([], $status);
    }

    public function testExportGivesTheUpgradedAppAndCleanupTakesItAsKept(): void
    {
        $copy = (new FileCopy())->create($this->project, $this->copy);
        WorkingCopies::remember($this->project, $copy, '8.1');
        WorkingCopies::recordWithoutGit($copy);
        $git = static fn (string ...$args) => exec('git -C ' . escapeshellarg($copy) . ' -c user.name=t -c user.email=t@sandbox.invalid ' . implode(' ', array_map('escapeshellarg', $args)));
        $git('checkout', '-q', '-b', 'gradus/laravel-13');
        file_put_contents("{$copy}/composer.json", '{"require": {"php": "^8.3"}}');
        unlink("{$copy}/app/Old.php");
        $git('commit', '-q', '-am', 'Laravel 12 → 13: dependencies');

        $cleanup = (new CopyCleanup($copy))->inspect();
        self::assertSame(['gradus/laravel-13'], array_keys($cleanup->unsaved), 'main, the project as it was, is not work to lose');
        self::assertStringStartsWith('gradus export', $cleanup->unsaved['gradus/laravel-13']);

        $tester = new CommandTester((new Application())->find('export'));
        self::assertSame(0, $tester->execute(['path' => $copy]), $tester->getDisplay());

        $out = "{$this->project}-upgraded";
        self::assertStringContainsString('^8.3', (string) file_get_contents("{$out}/composer.json"));
        self::assertFileDoesNotExist("{$out}/app/Old.php");
        self::assertFileDoesNotExist("{$out}/.env");
        $summary = (string) file_get_contents("{$out}.md");
        self::assertStringContainsString("## Deleted (1)\n\n- `app/Old.php`", $summary);
        self::assertStringContainsString('Laravel 12 → 13: dependencies', $summary);
        self::assertStringContainsString('(PHP ^8.3)', $summary);
        self::assertStringContainsString('app/Old.php', (string) file_get_contents("{$out}.diff"));

        self::assertTrue((new CopyCleanup($copy))->inspect()->safe(), 'exported at this commit: kept');
        $git('commit', '-q', '--allow-empty', '-m', 'one more');
        self::assertFalse((new CopyCleanup($copy))->inspect()->safe(), 'a commit after the export is not kept');
        self::assertSame(1, (new CommandTester((new Application())->find('export')))->execute(['path' => $copy]), 'never overwrites a folder');
    }

    public function testInitWithoutATerminalNeedsTheOption(): void
    {
        $tester = new CommandTester((new Application())->find('init'));
        $code = $tester->execute(['project' => $this->project, '--copy-database' => true], ['interactive' => false]);

        self::assertSame(2, $code);
        self::assertStringContainsString('--without-git', $tester->getDisplay());
        self::assertDirectoryDoesNotExist($this->copy);
    }
}
