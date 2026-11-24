<?php

declare(strict_types=1);

namespace Lockstep\Tests\Unit;

use Lockstep\Setup\SelfUpdater;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class SelfUpdaterTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/lockstep-self-update-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob("{$this->dir}/{,.}*", GLOB_BRACE) ?: [] as $f) {
            is_file($f) && unlink($f);
        }
        @rmdir($this->dir);
    }

    public function testComparesReleasesIgnoringBuildMetadata(): void
    {
        self::assertTrue(SelfUpdater::isNewer('0.1.0', '0.1.0-dev+6d0d9dc.dirty'));
        self::assertTrue(SelfUpdater::isNewer('v0.2.0', '0.1.0'));
        self::assertFalse(SelfUpdater::isNewer('0.1.0', '0.1.0'));
        self::assertFalse(SelfUpdater::isNewer('0.1.0', '0.2.0-dev+abc1234'));
    }

    public function testReadsTheLatestReleaseAndBuildsItsUrls(): void
    {
        $http = new MockHttpClient(new MockResponse('{"tag_name":"v0.3.1"}'));
        $updater = new SelfUpdater('acme/lockstep', null, $http);

        self::assertSame('0.3.1', $updater->latest());
        self::assertSame('https://github.com/acme/lockstep/releases/download/v0.3.1', $updater->baseUrl('0.3.1'));
        self::assertSame('https://github.com/acme/lockstep/releases/latest/download', $updater->baseUrl(null));
        self::assertSame('https://mirror.test/x', (new SelfUpdater('acme/lockstep', 'https://mirror.test/x/', $http))->baseUrl('0.3.1'));
    }

    public function testDownloadsAndVerifiesTheChecksum(): void
    {
        $phar = 'new phar bytes';
        $http = new MockHttpClient([new MockResponse($phar), new MockResponse(hash('sha256', $phar) . "  lockstep.phar\n")]);
        $file = (new SelfUpdater('acme/lockstep', null, $http))->download('0.2.0', "{$this->dir}/lockstep");

        self::assertSame($phar, file_get_contents($file));
        self::assertSame($this->dir, dirname($file));
    }

    public function testRejectsADownloadThatDoesNotMatchItsChecksum(): void
    {
        $http = new MockHttpClient([new MockResponse('tampered'), new MockResponse(hash('sha256', 'original') . "  lockstep.phar\n")]);
        try {
            (new SelfUpdater('acme/lockstep', null, $http))->download('0.2.0', "{$this->dir}/lockstep");
            self::fail('A mismatching download must be rejected.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('SHA-256', $e->getMessage());
        }
        self::assertSame([], glob("{$this->dir}/.lockstep-update-*") ?: []);
    }

    public function testInstallKeepsThePreviousVersion(): void
    {
        file_put_contents("{$this->dir}/lockstep", 'old');
        file_put_contents("{$this->dir}/verified", 'new');
        SelfUpdater::install("{$this->dir}/verified", "{$this->dir}/lockstep", "{$this->dir}/previous.phar");

        self::assertSame('new', file_get_contents("{$this->dir}/lockstep"));
        self::assertSame('old', file_get_contents("{$this->dir}/previous.phar"));
        self::assertFileDoesNotExist("{$this->dir}/verified");
    }
}
