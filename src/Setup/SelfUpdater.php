<?php

declare(strict_types=1);

namespace Gradus\Setup;

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Replaces the running gradus.phar with another release from GitHub: the latest, or a named one. The download is
 * checked against the release's SHA-256 and its signature (one of the release keys this Gradus carries, see
 * ReleaseSignature), and run once (`--version`) before it takes the old file's place; the old file is kept for a
 * rollback. Gradus never checks for updates on its own: only this command goes online for it.
 */
final class SelfUpdater
{
    public const DEFAULT_REPO = 'gradusphp/gradus';

    private HttpClientInterface $http;

    /** @var array<string, string> */
    private array $keys;

    /**
     * @param array<string, string>|null $keys trusted release keys (default: data/release-keys.json)
     * @param bool $allowUnsigned GRADUS_ALLOW_UNSIGNED=1: a build of your own, which no release key signed
     */
    public function __construct(
        private readonly string $repo = self::DEFAULT_REPO,
        private readonly ?string $downloadBase = null,
        ?HttpClientInterface $http = null,
        ?array $keys = null,
        private readonly bool $allowUnsigned = false,
    ) {
        $this->http = $http ?? HttpClient::create(['timeout' => 120, 'headers' => ['User-Agent' => 'gradus-self-update']]);
        $this->keys = $keys ?? ReleaseSignature::trustedKeys();
    }

    public static function fromEnvironment(): self
    {
        return new self(getenv('GRADUS_REPO') ?: self::DEFAULT_REPO, getenv('GRADUS_DOWNLOAD_URL') ?: null, allowUnsigned: getenv('GRADUS_ALLOW_UNSIGNED') === '1');
    }

    /** The newest published release, without the leading v (0.2.0). */
    public function latest(): string
    {
        $data = $this->http->request('GET', "https://api.github.com/repos/{$this->repo}/releases/latest", ['headers' => ['Accept' => 'application/vnd.github+json']])->toArray();

        return ltrim((string) ($data['tag_name'] ?? throw new \RuntimeException('GitHub returned no release.')), 'v');
    }

    /** True when $candidate is a newer release than $current. Build metadata (+abc123) is ignored. */
    public static function isNewer(string $candidate, string $current): bool
    {
        $clean = static fn (string $v) => preg_replace('/\+.*$/', '', ltrim($v, 'v'));

        return version_compare((string) $clean($candidate), (string) $clean($current), '>');
    }

    /** Where a release's files are: the release on GitHub, or GRADUS_DOWNLOAD_URL (mirrors, testing). */
    public function baseUrl(?string $version): string
    {
        if ($this->downloadBase !== null) {
            return rtrim($this->downloadBase, '/');
        }

        return $version === null
            ? "https://github.com/{$this->repo}/releases/latest/download"
            : "https://github.com/{$this->repo}/releases/download/v{$version}";
    }

    /**
     * Downloads the phar and its checksum next to $target and verifies them. Returns the path of the verified file,
     * to be installed with install(). Throws when the download or the checksum fails (the file is removed).
     */
    public function download(?string $version, string $target): string
    {
        $base = $this->baseUrl($version);
        $tmp = dirname($target) . '/.gradus-update-' . getmypid() . '.phar';
        try {
            file_put_contents($tmp, $this->fetch("{$base}/gradus.phar"));
            $expected = strtolower(strtok(trim($this->fetch("{$base}/gradus.phar.sha256")), " \t") ?: '');
            if (!preg_match('/^[0-9a-f]{64}$/', $expected)) {
                throw new \RuntimeException("The checksum file at {$base} is not a SHA-256.");
            }
            if (!hash_equals($expected, hash_file('sha256', $tmp))) {
                throw new \RuntimeException('The download does not match its SHA-256: nothing was changed.');
            }
            // A build of this checkout carries no keys yet (none was generated): nothing to check against.
            if ($this->keys !== [] && !$this->allowUnsigned) {
                ReleaseSignature::verify((string) file_get_contents($tmp), $this->fetch("{$base}/gradus.phar.sig"), $this->keys);
            }
        } catch (\Throwable $e) {
            @unlink($tmp);
            throw $e;
        }

        return $tmp;
    }

    /** Puts the verified file in the target's place, keeping the old one in $backup. */
    public static function install(string $verified, string $target, string $backup): void
    {
        @mkdir(dirname($backup), 0700, true);
        if (!@copy($target, $backup)) {
            @unlink($verified);
            throw new \RuntimeException("Could not keep a copy of the current version in {$backup}: nothing was changed.");
        }
        chmod($verified, 0755);
        if (!@rename($verified, $target)) {
            @unlink($verified);
            throw new \RuntimeException("Could not replace {$target}" . (PHP_OS_FAMILY === 'Windows' ? ' (on Windows, close other Gradus windows and try again)' : '') . ': nothing was changed.');
        }
    }

    /** Where the previous version is kept, for --rollback. */
    public static function backupPath(): string
    {
        $base = getenv('XDG_CACHE_HOME') ?: (getenv('HOME') ? getenv('HOME') . '/.cache' : (getenv('LOCALAPPDATA') ?: sys_get_temp_dir()));

        return $base . '/gradus/previous.phar';
    }

    private function fetch(string $url): string
    {
        if (str_starts_with($url, 'file://')) {
            $content = @file_get_contents($url);
            if ($content === false) {
                throw new \RuntimeException("Download failed: {$url}");
            }

            return $content;
        }
        $response = $this->http->request('GET', $url);
        if ($response->getStatusCode() !== 200) {
            throw new \RuntimeException("Download failed ({$response->getStatusCode()}): {$url}");
        }

        return $response->getContent();
    }
}
