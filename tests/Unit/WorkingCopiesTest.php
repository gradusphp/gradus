<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Setup\WorkingCopies;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Output\BufferedOutput;

final class WorkingCopiesTest extends TestCase
{
    private string $dir;

    private string|false $config;

    protected function setUp(): void
    {
        $this->dir = realpath(sys_get_temp_dir()) . '/gradus-copies-' . bin2hex(random_bytes(4));
        mkdir("{$this->dir}/shop", 0777, true);
        mkdir("{$this->dir}/elsewhere/shop-copy", 0777, true);
        $this->config = getenv('XDG_CONFIG_HOME');
        putenv("XDG_CONFIG_HOME={$this->dir}/config");
    }

    protected function tearDown(): void
    {
        putenv($this->config === false ? 'XDG_CONFIG_HOME' : "XDG_CONFIG_HOME={$this->config}");
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testRemembersTheCopyOfAProject(): void
    {
        self::assertNull(WorkingCopies::copyOf("{$this->dir}/shop"));
        WorkingCopies::remember("{$this->dir}/shop", "{$this->dir}/elsewhere/shop-copy", '8.1');

        self::assertSame("{$this->dir}/elsewhere/shop-copy", WorkingCopies::copyOf("{$this->dir}/shop"));
        self::assertTrue(WorkingCopies::isCopy("{$this->dir}/elsewhere/shop-copy"));
        self::assertFalse(WorkingCopies::isCopy("{$this->dir}/shop"));
        self::assertFileDoesNotExist("{$this->dir}/shop/.gradus", 'the project is only read');
    }

    public function testKnowsThePhpTheCopyRunsOnNow(): void
    {
        $copy = "{$this->dir}/elsewhere/shop-copy";
        self::assertNull(WorkingCopies::currentPhp("{$this->dir}/shop"), 'not a copy');
        self::assertSame('php', WorkingCopies::phpBinary("{$this->dir}/shop", null));
        self::assertSame('/my/php', WorkingCopies::phpBinary($copy, '/my/php'), '--php-binary wins');

        WorkingCopies::remember("{$this->dir}/shop", $copy, '7.4');
        self::assertSame('7.4', WorkingCopies::currentPhp($copy), 'the PHP init set it up with');

        $steps = [new \Gradus\Audit\UpgradeStep(\Gradus\Audit\UpgradeStep::PHP, '7.4', '8.1', 'r'), new \Gradus\Audit\UpgradeStep(\Gradus\Audit\UpgradeStep::PHP, '8.1', '8.3', 'r')];
        (new \Gradus\Upgrade\UpgradeState('b', 'main', '7.4', 12, false, $steps, done: 1))->save($copy);
        self::assertSame('8.1', WorkingCopies::currentPhp($copy), 'after the steps a stopped upgrade has done');

        \Gradus\Upgrade\UpgradeState::forget($copy);
        WorkingCopies::recordPhp($copy, '8.3');
        self::assertSame('8.3', WorkingCopies::currentPhp($copy), 'the PHP an upgrade ended on');
    }

    public function testFindsTheDefaultCopyWithoutTheRegistry(): void
    {
        mkdir("{$this->dir}/shop-upgrade");
        WorkingCopies::remember("{$this->dir}/shop", "{$this->dir}/shop-upgrade", '8.1');
        unlink((string) WorkingCopies::registryFile());

        self::assertSame("{$this->dir}/shop-upgrade", WorkingCopies::copyOf("{$this->dir}/shop"));
    }

    public function testACommandRunOnTheProjectWorksOnItsCopy(): void
    {
        WorkingCopies::remember("{$this->dir}/shop", "{$this->dir}/elsewhere/shop-copy", '8.1');
        $input = new ArrayInput(['path' => "{$this->dir}/shop"], new InputDefinition([new InputArgument('path')]));
        $output = new BufferedOutput();
        WorkingCopies::redirect($input, $output);

        self::assertSame("{$this->dir}/elsewhere/shop-copy", $input->getArgument('path'));
        self::assertStringContainsString('is the real project', $output->fetch());
    }

    public function testACopyIsLeftAlone(): void
    {
        WorkingCopies::remember("{$this->dir}/shop", "{$this->dir}/elsewhere/shop-copy", '8.1');
        $input = new ArrayInput(['path' => "{$this->dir}/elsewhere/shop-copy"], new InputDefinition([new InputArgument('path')]));
        $output = new BufferedOutput();
        WorkingCopies::redirect($input, $output);

        self::assertSame("{$this->dir}/elsewhere/shop-copy", $input->getArgument('path'));
        self::assertSame('', $output->fetch());
    }

    public function testACopyMadeBeforeTheRenameMovesWithItsBaselineUser(): void
    {
        $copy = sys_get_temp_dir() . '/gradus-legacy-' . bin2hex(random_bytes(4));
        mkdir("{$copy}/.lockstep/baseline", 0777, true);
        file_put_contents("{$copy}/.lockstep/baseline/baseline.json", json_encode(['schema' => 1, 'login' => ['path' => '/login', 'username' => 'lockstep@sandbox.invalid', 'alternate_username' => 'lockstep']]));
        try {
            WorkingCopies::migrateLegacy($copy);
            $data = json_decode((string) file_get_contents("{$copy}/.gradus/baseline/baseline.json"), true);
        } finally {
            exec('rm -rf ' . escapeshellarg($copy));
        }
        self::assertSame(['path' => '/login', 'username' => 'gradus@sandbox.invalid', 'alternate_username' => 'gradus'], $data['login']);
    }

    public function testCopiesMadeAtTheSameTimeAreAllListed(): void
    {
        $dir = sys_get_temp_dir() . '/lu-registry-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents("{$dir}/remember.php", '<?php require $argv[1]; for ($i = 0; $i < 10; $i++) { $c = "{$argv[2]}/copy-{$argv[3]}-{$i}"; mkdir($c); \Gradus\Setup\WorkingCopies::remember($argv[2], $c, "8.3", "{$argv[2]}/copies.json"); }');
        $running = [];
        foreach (range(1, 6) as $n) {
            $running[] = $p = new \Symfony\Component\Process\Process([PHP_BINARY, "{$dir}/remember.php", dirname(__DIR__, 2) . '/vendor/autoload.php', $dir, (string) $n]);
            $p->start();
        }
        foreach ($running as $p) {
            self::assertSame(0, $p->wait(), $p->getErrorOutput());
        }

        self::assertCount(60, json_decode((string) file_get_contents("{$dir}/copies.json"), true));
        exec('rm -rf ' . escapeshellarg($dir));
    }
}
