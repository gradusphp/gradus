<?php

declare(strict_types=1);

namespace LaravelUpgrader\Data;

use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Rebuilds data/versions.json from endoflife.date, the public source for
 * release cycles, support dates and Laravel's supported PHP range.
 */
final class CatalogSynchronizer
{
    private const LARAVEL_URL = 'https://endoflife.date/api/laravel.json';
    private const PHP_URL = 'https://endoflife.date/api/php.json';

    /** Oldest cycles worth tracking: anything older is out of scope for the tool. */
    private const MIN_LARAVEL_MAJOR = 8;
    private const MIN_PHP = '7.3';

    public function __construct(private readonly HttpClientInterface $http)
    {
    }

    /** @return array<string, mixed> */
    public function build(): array
    {
        $laravelResponse = $this->http->request('GET', self::LARAVEL_URL);
        $phpResponse = $this->http->request('GET', self::PHP_URL);

        $laravel = [];
        foreach ($laravelResponse->toArray() as $cycle) {
            if (!ctype_digit((string) $cycle['cycle']) || (int) $cycle['cycle'] < self::MIN_LARAVEL_MAJOR) {
                continue;
            }
            $laravel[(string) $cycle['cycle']] = [
                'released' => $cycle['releaseDate'],
                'bugfix_until' => $cycle['support'],
                'security_until' => $cycle['eol'],
                'php' => self::expandPhpRange((string) $cycle['supportedPhpVersions']),
                'latest' => $cycle['latest'],
            ];
        }
        ksort($laravel, SORT_NUMERIC);

        $php = [];
        foreach ($phpResponse->toArray() as $cycle) {
            if (version_compare((string) $cycle['cycle'], self::MIN_PHP, '<')) {
                continue;
            }
            $php[(string) $cycle['cycle']] = [
                'released' => $cycle['releaseDate'],
                'active_until' => $cycle['support'],
                'security_until' => $cycle['eol'],
                'latest' => $cycle['latest'],
            ];
        }
        uksort($php, 'version_compare');

        return [
            'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'source' => 'https://endoflife.date',
            'laravel' => $laravel,
            'php' => $php,
        ];
    }

    /**
     * "8.2 - 8.5" → ["8.2","8.3","8.4","8.5"]. Minor numbers are assumed to stay
     * within one PHP major, which holds for every Laravel release so far.
     *
     * @return list<string>
     */
    public static function expandPhpRange(string $range): array
    {
        if (!preg_match('/^(\d+)\.(\d+)\s*-\s*(\d+)\.(\d+)$/', trim($range), $m)) {
            throw new \UnexpectedValueException("Unrecognised PHP range: {$range}");
        }

        [$fromMajor, $fromMinor, $toMajor, $toMinor] = array_map('intval', array_slice($m, 1));
        $versions = [];
        for ($major = $fromMajor; $major <= $toMajor; $major++) {
            $first = $major === $fromMajor ? $fromMinor : 0;
            // Upper minor for a lower major is unknown here; PHP 7 ended at 7.4.
            $last = $major === $toMajor ? $toMinor : ($major === 7 ? 4 : 9);
            for ($minor = $first; $minor <= $last; $minor++) {
                $versions[] = "{$major}.{$minor}";
            }
        }

        return $versions;
    }
}
