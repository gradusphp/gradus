<?php

declare(strict_types=1);

namespace LaravelUpgrader\Tests\Unit;

use LaravelUpgrader\Data\VersionCatalog;
use PHPUnit\Framework\TestCase;

final class VersionCatalogFileTest extends TestCase
{
    private string $dir;
    private string|false $before;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/lu-config-' . bin2hex(random_bytes(4));
        $this->before = getenv('XDG_CONFIG_HOME');
        putenv("XDG_CONFIG_HOME={$this->dir}");
    }

    protected function tearDown(): void
    {
        putenv($this->before === false ? 'XDG_CONFIG_HOME' : "XDG_CONFIG_HOME={$this->before}");
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testARefreshedCatalogInTheUserFolderIsUsedOnlyWhileNewer(): void
    {
        $bundled = VersionCatalog::fromFile(VersionCatalog::bundledFile());
        mkdir("{$this->dir}/laravel-upgrader", 0777, true);
        $data = json_decode((string) file_get_contents(VersionCatalog::bundledFile()), true);

        $data['generated_at'] = '2999-01-01T00:00:00+00:00';
        file_put_contents((string) VersionCatalog::userFile(), json_encode($data));
        self::assertSame('2999-01-01T00:00:00+00:00', VersionCatalog::default()->generatedAt);

        $data['generated_at'] = '2000-01-01T00:00:00+00:00'; // older than the shipped copy: a newer tool release wins
        file_put_contents((string) VersionCatalog::userFile(), json_encode($data));
        self::assertSame($bundled->generatedAt, VersionCatalog::default()->generatedAt);
    }
}
