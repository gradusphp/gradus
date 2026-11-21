<?php

declare(strict_types=1);

namespace LaravelUpgrader\Data;

/**
 * Read-only view over data/versions.json: Laravel majors, the PHP versions
 * each one supports, and support dates for both.
 */
final class VersionCatalog
{
    /**
     * @param array<string, array{released: string, bugfix_until: string, security_until: string, php: list<string>, latest: string}> $laravel
     * @param array<string, array{released: string, active_until: string, security_until: string, latest: string}> $php
     */
    public function __construct(
        private readonly array $laravel,
        private readonly array $php,
        public readonly string $generatedAt,
    ) {
    }

    public static function default(): self
    {
        return self::fromFile(self::userFile() !== null && is_file(self::userFile()) && self::newer(self::userFile(), self::bundledFile())
            ? self::userFile() : self::bundledFile());
    }

    /** Shipped with the tool (refreshed with data:sync in a development checkout). */
    public static function bundledFile(): string
    {
        return dirname(__DIR__, 2) . '/data/versions.json';
    }

    /**
     * Where data:sync writes when the tool's own folder is read-only (the .phar, a global Composer install):
     * ~/.config/laravel-upgrader/versions.json, used while it is newer than the shipped copy.
     */
    public static function userFile(): ?string
    {
        $base = getenv('XDG_CONFIG_HOME') ?: ((getenv('HOME') ?: '') !== '' ? getenv('HOME') . '/.config' : null);

        return $base !== null ? "{$base}/laravel-upgrader/versions.json" : null;
    }

    /** Where data:sync should write. */
    public static function writableFile(): string
    {
        $bundled = self::bundledFile();
        if (!str_starts_with($bundled, 'phar://') && is_writable($bundled) && is_dir(dirname($bundled, 2) . '/.git')) {
            return $bundled;
        }

        return self::userFile() ?? throw new \RuntimeException('No HOME or XDG_CONFIG_HOME: cannot save the refreshed catalog.');
    }

    private static function newer(string $a, string $b): bool
    {
        $at = static fn (string $f) => (string) (json_decode((string) @file_get_contents($f), true)['generated_at'] ?? '');

        return $at($a) > $at($b);
    }

    public static function fromFile(string $path): self
    {
        if (!is_file($path)) {
            throw new \RuntimeException("Version catalog not found: {$path}. Run `laravel-upgrader data:sync`.");
        }

        $data = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

        return new self($data['laravel'], $data['php'], $data['generated_at']);
    }

    /** @return list<int> Laravel majors, ascending. */
    public function laravelMajors(): array
    {
        $majors = array_map('intval', array_keys($this->laravel));
        sort($majors);

        return $majors;
    }

    public function latestLaravelMajor(): int
    {
        $majors = $this->laravelMajors();

        return end($majors);
    }

    public function hasLaravel(int $major): bool
    {
        return isset($this->laravel[(string) $major]);
    }

    /** @return array{released: string, bugfix_until: string, security_until: string, php: list<string>, latest: string} */
    public function laravel(int $major): array
    {
        return $this->laravel[(string) $major]
            ?? throw new \InvalidArgumentException("Unknown Laravel major: {$major}");
    }

    /** @return list<string> PHP minor versions supported by a Laravel major, ascending (e.g. ["8.3","8.4","8.5"]). */
    public function phpSupportedBy(int $laravelMajor): array
    {
        return $this->laravel($laravelMajor)['php'];
    }

    /** @return list<string> Known PHP minor versions, ascending. */
    public function phpVersions(): array
    {
        $versions = array_keys($this->php);
        usort($versions, 'version_compare');

        return array_values(array_map('strval', $versions));
    }

    public function latestPhp(): string
    {
        $versions = $this->phpVersions();

        return end($versions);
    }

    /** @return array{released: string, active_until: string, security_until: string, latest: string}|null */
    public function php(string $minor): ?array
    {
        return $this->php[$minor] ?? null;
    }
}
