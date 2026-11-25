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
}
