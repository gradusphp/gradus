<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Upgrade\ComposerBinary;
use Gradus\Upgrade\UpgradeFailed;
use PHPUnit\Framework\TestCase;

/** Gradus runs its own Composer at one tested version: downloaded once, checked against its SHA-256. */
final class ComposerBinaryTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/gradus-composerbin-' . bin2hex(random_bytes(4));
        mkdir("{$this->dir}/mirror", 0777, true);
        file_put_contents("{$this->dir}/mirror/composer.phar", '<?php echo "Composer version 2.11.3";');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function pin(string $sha): string
    {
        $file = "{$this->dir}/composer.json";
        file_put_contents($file, json_encode(['version' => '2.11.3', 'sha256' => $sha, 'url' => "file://{$this->dir}/mirror/composer.phar", 'min_php' => '7.2.5']));

        return $file;
    }

    public function testDownloadedOnceCheckedAndKeptInTheCache(): void
    {
        $binary = new ComposerBinary($this->pin(hash_file('sha256', "{$this->dir}/mirror/composer.phar")), null, "{$this->dir}/cache");

        $path = $binary->path();
        self::assertSame("{$this->dir}/cache/gradus/composer/2.11.3/composer.phar", $path);
        self::assertTrue(ComposerBinary::isOwn($path));
        unlink("{$this->dir}/mirror/composer.phar");
        self::assertSame($path, $binary->path(), 'the cached copy is used, no download');
        self::assertSame([], glob("{$this->dir}/cache/gradus/composer/2.11.3/*.part") ?: []);
    }

    public function testADownloadThatDoesNotMatchIsNotUsed(): void
    {
        $binary = new ComposerBinary($this->pin(str_repeat('0', 64)), null, "{$this->dir}/cache");

        try {
            $binary->path();
            self::fail('a mismatching download must be refused');
        } catch (UpgradeFailed $e) {
            self::assertStringContainsString('does not match its SHA-256', $e->getMessage());
        }
        self::assertFileDoesNotExist("{$this->dir}/cache/gradus/composer/2.11.3/composer.phar");
    }

    public function testAComposerGivenIsUsedAsItIs(): void
    {
        self::assertSame("{$this->dir}/mirror/composer.phar", ComposerBinary::resolve("{$this->dir}/mirror/composer.phar"));
        self::assertFalse(ComposerBinary::isOwn("{$this->dir}/mirror/composer.phar"));
        $this->expectException(UpgradeFailed::class);
        ComposerBinary::resolve("{$this->dir}/missing/composer");
    }

    public function testTheRealPinIsAnOfficialRelease(): void
    {
        $pin = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/data/composer.json'), true);
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $pin['version']);
        self::assertSame("https://getcomposer.org/download/{$pin['version']}/composer.phar", $pin['url']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $pin['sha256']);
        // Composer runs with the PHP of each step: it must run on the oldest PHP an upgrade starts from (7.3).
        self::assertTrue(version_compare($pin['min_php'], '7.3', '<='));
    }
}
