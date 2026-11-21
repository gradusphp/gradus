<?php

declare(strict_types=1);

namespace LaravelUpgrader\Audit;

use Composer\MetadataMinifier\MetadataMinifier;
use Composer\Semver\Semver;
use Composer\Semver\VersionParser;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Finds the Laravel majors where every release is affected by a known security advisory.
 * Composer 2.9+ refuses to install those (block-insecure), so an upgrade cannot stop there safely.
 */
final class SecureReleaseChecker
{
    private const METADATA_URL = 'https://repo.packagist.org/p2/laravel/framework.json';
    private const ADVISORIES_URL = 'https://packagist.org/api/security-advisories/?packages[]=laravel/framework';

    public function __construct(private readonly HttpClientInterface $http)
    {
    }

    /**
     * @param list<int> $majors
     * @return list<int> the majors without any release free of known advisories
     */
    public function majorsWithoutSecureRelease(array $majors): array
    {
        $metadata = $this->http->request('GET', self::METADATA_URL);
        $advisories = $this->http->request('GET', self::ADVISORIES_URL);

        $versions = array_column(MetadataMinifier::expand($metadata->toArray()['packages']['laravel/framework'] ?? []), 'version');
        $affected = array_column($advisories->toArray()['advisories']['laravel/framework'] ?? [], 'affectedVersions');

        return self::insecureMajors($majors, $versions, $affected);
    }

    /**
     * @param list<int> $majors
     * @param list<string> $versions every published version
     * @param list<string> $affectedRanges one constraint per advisory
     * @return list<int>
     */
    public static function insecureMajors(array $majors, array $versions, array $affectedRanges): array
    {
        $insecure = [];
        foreach ($majors as $major) {
            $releases = array_filter(
                $versions,
                static fn (string $v) => VersionParser::parseStability($v) === 'stable' && (int) ltrim($v, 'v') === $major,
            );
            if ($releases === []) {
                continue;
            }
            $secure = array_filter($releases, static function (string $release) use ($affectedRanges) {
                foreach ($affectedRanges as $range) {
                    if (Semver::satisfies($release, $range)) {
                        return false;
                    }
                }

                return true;
            });
            if ($secure === []) {
                $insecure[] = $major;
            }
        }

        return $insecure;
    }
}
