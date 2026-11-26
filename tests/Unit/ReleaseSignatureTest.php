<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Setup\ReleaseSignature;
use Gradus\Setup\SelfUpdater;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Releases install only when one of the release keys signed them (a test key here, never a real one). */
final class ReleaseSignatureTest extends TestCase
{
    private string $dir;
    private string $secret;
    private string $public;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/gradus-sig-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $pair = sodium_crypto_sign_keypair();
        [$this->secret, $this->public] = [sodium_crypto_sign_secretkey($pair), sodium_crypto_sign_publickey($pair)];
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** @return array<string, string> */
    private function keys(): array
    {
        return [ReleaseSignature::keyId($this->public) => base64_encode($this->public)];
    }

    public function testAcceptsOnlyTheSignedFileByATrustedKey(): void
    {
        $sig = ReleaseSignature::sign('phar bytes', $this->secret, $this->public);
        ReleaseSignature::verify('phar bytes', $sig, $this->keys());

        $fails = static function (callable $f, string $needle): void {
            try {
                $f();
                self::fail("Expected a refusal: {$needle}");
            } catch (\RuntimeException $e) {
                self::assertStringContainsString($needle, $e->getMessage());
            }
        };
        $fails(fn () => ReleaseSignature::verify('tampered bytes', $sig, $this->keys()), 'does not match');
        $other = sodium_crypto_sign_keypair();
        $fails(fn () => ReleaseSignature::verify('phar bytes', ReleaseSignature::sign('phar bytes', sodium_crypto_sign_secretkey($other), sodium_crypto_sign_publickey($other)), $this->keys()), 'does not trust');
        $fails(fn () => ReleaseSignature::verify('phar bytes', '{"key":"x"}', $this->keys()), 'malformed');
        $fails(fn () => ReleaseSignature::verify('phar bytes', 'not json', $this->keys()), 'malformed');
    }

    public function testSelfUpdateRefusesAnUnsignedOrForgedRelease(): void
    {
        $phar = 'new phar bytes';
        $sum = hash('sha256', $phar) . "  gradus.phar\n";
        $signed = new MockHttpClient([new MockResponse($phar), new MockResponse($sum), new MockResponse(ReleaseSignature::sign($phar, $this->secret, $this->public))]);
        $file = (new SelfUpdater('acme/gradus', null, $signed, $this->keys()))->download('0.2.0', "{$this->dir}/gradus");
        self::assertSame($phar, file_get_contents($file));

        $missing = new MockHttpClient([new MockResponse($phar), new MockResponse($sum), new MockResponse('', ['http_code' => 404])]);
        try {
            (new SelfUpdater('acme/gradus', null, $missing, $this->keys()))->download('0.2.0', "{$this->dir}/gradus");
            self::fail('A release without a signature must be refused.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('gradus.phar.sig', $e->getMessage());
        }
        self::assertSame([], glob("{$this->dir}/.gradus-update-*") ?: [], 'nothing left behind');

        // A build of your own, said so explicitly.
        $unsigned = new MockHttpClient([new MockResponse($phar), new MockResponse($sum)]);
        self::assertFileExists((new SelfUpdater('acme/gradus', null, $unsigned, $this->keys(), allowUnsigned: true))->download('0.2.0', "{$this->dir}/gradus"));
    }

    public function testTheInstallersCarryTheSameKeysAsTheData(): void
    {
        $root = dirname(__DIR__, 2);
        $trusted = ReleaseSignature::trustedKeys();
        self::assertSame($trusted, ReleaseSignature::keysInInstaller((string) file_get_contents("{$root}/install/install.sh")), 'install.sh: run bin/release-key, never edit the keys by hand');
        self::assertSame($trusted, ReleaseSignature::keysInInstaller((string) file_get_contents("{$root}/install/install.ps1")), 'install.ps1: run bin/release-key, never edit the keys by hand');

        [$sh, $ps1] = ReleaseSignature::installersWithKeys("a\nRELEASE_KEYS='{}'\nb\n", "a\n\$ReleaseKeys = '{}'\nb\n", $this->keys());
        self::assertSame($this->keys(), ReleaseSignature::keysInInstaller($sh));
        self::assertSame($this->keys(), ReleaseSignature::keysInInstaller($ps1));
        self::assertStringEndsWith("\nb\n", $sh);
    }
}
