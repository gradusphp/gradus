<?php

declare(strict_types=1);

namespace Gradus\Upgrade;

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The Composer Gradus runs: one version for every user (data/composer.json), so the dependency resolution and the
 * blocking of vulnerable releases are the ones Gradus was tested with, on every machine. Composer 2.9 and 2.11 resolve
 * the same project differently (seen: a framework moved onto a development branch with one and not the other).
 *
 * Downloaded once from getcomposer.org into ~/.cache/gradus/composer/<version>/composer.phar, checked against the
 * SHA-256 in the data file, and always run as `<php> composer.phar …` with the step's PHP. --composer=/path (or
 * GRADUS_COMPOSER) uses another Composer instead: for a network without access to getcomposer.org.
 */
final class ComposerBinary
{
    /** @var array{version: string, sha256: string, url: string, min_php: string} */
    private array $pin;

    public function __construct(?string $dataFile = null, private readonly ?HttpClientInterface $http = null, private readonly ?string $cacheBase = null)
    {
        $this->pin = json_decode((string) file_get_contents($dataFile ?? dirname(__DIR__, 2) . '/data/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /** The Composer to run: the one given (option or GRADUS_COMPOSER), else Gradus's own, downloaded on first use. */
    public static function resolve(?string $given = null): string
    {
        $given = $given ?? (getenv('GRADUS_COMPOSER') ?: null);
        if ($given !== null) {
            if (!is_file($given)) {
                throw new UpgradeFailed("Composer not found at {$given} (--composer or GRADUS_COMPOSER).");
            }

            return $given;
        }

        return (new self())->path();
    }

    public function version(): string
    {
        return $this->pin['version'];
    }

    /** True when $composer is not Gradus's own: another version may resolve dependencies differently. */
    public static function isOwn(string $composer): bool
    {
        return str_contains(str_replace('\\', '/', $composer), '/gradus/composer/');
    }

    public function path(): string
    {
        $file = $this->dir() . '/composer.phar';
        if (is_file($file) && hash_file('sha256', $file) === $this->pin['sha256']) {
            return $file;
        }
        try {
            $content = $this->download();
        } catch (\Throwable $e) {
            throw new UpgradeFailed("Composer {$this->pin['version']} could not be downloaded from {$this->pin['url']} ({$e->getMessage()}). "
                . 'Gradus runs its own Composer, at the version it was tested with. Without access to getcomposer.org, pass yours with --composer=/path/to/composer (or GRADUS_COMPOSER): results can differ with another version.');
        }
        if (hash('sha256', $content) !== $this->pin['sha256']) {
            throw new UpgradeFailed("The downloaded Composer {$this->pin['version']} does not match its SHA-256: not used. Try again later, or pass --composer=/path/to/composer.");
        }
        @mkdir(dirname($file), 0755, true);
        // Written aside, then moved: a run interrupted mid-download never leaves half a file in place.
        $partial = "{$file}." . getmypid() . '.part';
        file_put_contents($partial, $content);
        if (!@rename($partial, $file)) {
            @unlink($partial);
            throw new UpgradeFailed("Composer could not be written into {$file}.");
        }

        return $file;
    }

    private function dir(): string
    {
        $base = $this->cacheBase ?? (getenv('XDG_CACHE_HOME') ?: (getenv('HOME') ? getenv('HOME') . '/.cache' : (getenv('LOCALAPPDATA') ?: sys_get_temp_dir())));

        return rtrim($base, '/\\') . '/gradus/composer/' . $this->pin['version'];
    }

    private function download(): string
    {
        if (str_starts_with($this->pin['url'], 'file://')) {
            return (string) file_get_contents($this->pin['url']);
        }
        $http = $this->http ?? HttpClient::create(['timeout' => 120, 'headers' => ['User-Agent' => 'gradus']]);
        $response = $http->request('GET', $this->pin['url']);
        if ($response->getStatusCode() !== 200) {
            throw new \RuntimeException("HTTP {$response->getStatusCode()}");
        }

        return $response->getContent();
    }
}
