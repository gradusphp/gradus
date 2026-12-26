<?php

declare(strict_types=1);

namespace Gradus\Audit;

use Composer\MetadataMinifier\MetadataMinifier;
use Composer\Semver\Intervals;
use Composer\Semver\Semver;
use Composer\Semver\VersionParser;
use Gradus\Project\Dependency;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * For each direct dependency, finds the newest stable release that works
 * with the target Laravel major and PHP version, using Packagist metadata.
 *
 * This is a per-package check. Conflicts that only appear when the whole
 * tree is resolved together are caught later by a Composer dry run.
 */
final class PackageCompatibility
{
    private const METADATA_URL = 'https://repo.packagist.org/p2/%s.json';
    private const ADVISORIES_URL = 'https://packagist.org/api/security-advisories/?packages[]=%s';
    /** How long after its publication a fix for an advisory can still be expected any day. */
    public const RECENT_DAYS = 30;
    private const REQUIRED_DEV_OF_FRAMEWORK = ['phpunit/phpunit'];

    private readonly VersionParser $parser;
    /** @var array<string, int> package => the first major the app's own JavaScript cannot talk to */
    private array $beyondFrontend = [];

    /** @var array<string, list<array<string, mixed>>> releases of the sister packages looked at already */
    private array $sisters = [];

    public function __construct(private readonly HttpClientInterface $http)
    {
        $this->parser = new VersionParser();
    }

    /**
     * Keeps the PHP half of a package at a major its JavaScript half, installed with npm, understands
     * (data/frontend-pairs.json): inertia-laravel 3 with an older Inertia client answers 200 and shows a blank page.
     */
    public function fitFrontendOf(string $projectPath): void
    {
        $this->beyondFrontend = [];
        $package = json_decode((string) @file_get_contents("{$projectPath}/package.json"), true) ?: [];
        $npm = ($package['dependencies'] ?? []) + ($package['devDependencies'] ?? []);
        foreach (json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/data/frontend-pairs.json'), true) ?: [] as $name => $pair) {
            $clients = [];
            foreach (is_array($pair) ? array_intersect_key($npm, array_flip($pair['npm'])) : [] as $constraint) {
                if (is_string($constraint) && preg_match('/^[v^~=\s]*(\d+)/', $constraint, $m)) {
                    $clients[] = (int) $m[1];
                }
            }
            if ($clients !== [] && max($clients) < $pair['from']) {
                $this->beyondFrontend[$name] = $pair['from'];
            }
        }
    }

    /**
     * @param array<string, Dependency> $dependencies
     * @return array<string, PackageVerdict>
     */
    public function check(array $dependencies, int $targetLaravel, string $targetPhp): array
    {
        // Fire all requests first: the client runs them concurrently.
        $framework = $this->http->request('GET', sprintf(self::METADATA_URL, 'laravel/framework'));
        $responses = [];
        foreach ($dependencies as $name => $dependency) {
            $responses[$name] = $this->http->request('GET', sprintf(self::METADATA_URL, $name));
        }

        \Gradus\Console\Activity::status('Checking packages on Packagist');
        $frameworkRelease = self::latestStableOfMajor(
            MetadataMinifier::expand($framework->toArray()['packages']['laravel/framework'] ?? []),
            $targetLaravel,
        );

        $verdicts = [];
        $done = 0;
        foreach ($responses as $name => $response) {
            \Gradus\Console\Activity::progress('Checking packages on Packagist', ++$done, count($responses));
            $dependency = $dependencies[$name];
            try {
                if ($response->getStatusCode() === 404) {
                    $verdicts[$name] = new PackageVerdict($dependency, PackageVerdict::UNKNOWN, null, 'Not on Packagist (private or path repository): check by hand.');
                    continue;
                }
                $versions = MetadataMinifier::expand($response->toArray()['packages'][$name] ?? []);
            } catch (\Throwable $e) {
                $verdicts[$name] = new PackageVerdict($dependency, PackageVerdict::UNKNOWN, null, 'Packagist lookup failed: ' . $e->getMessage());
                continue;
            }

            $versions = $this->withFittingParts($name, $versions, $targetLaravel, $targetPhp);
            $verdicts[$name] = $this->judge($dependency, $versions, $targetLaravel, $targetPhp, $frameworkRelease);
            if (($beyond = $this->beyondFrontend[$name] ?? null) !== null) {
                $within = array_values(array_filter($versions, static fn (array $v) => self::major(ltrim((string) $v['version'], 'v')) < $beyond));
                $verdict = $this->judge($dependency, $within, $targetLaravel, $targetPhp, $frameworkRelease);
                // Nothing older runs on the target: the newer one is better than no upgrade.
                $verdicts[$name] = $verdict->latestCompatible !== null ? $verdict : $verdicts[$name];
            }
        }

        \Gradus\Console\Activity::done();

        return $verdicts;
    }

    /**
     * A bundle says nothing about Laravel itself, only its parts do: yajra/laravel-datatables 13 needs PHP 8.3, and every
     * package it pulls in needs Laravel 13. Its releases whose parts have none for the target are left out.
     *
     * @param list<array<string, mixed>> $versions
     * @return list<array<string, mixed>>
     */
    private function withFittingParts(string $name, array $versions, int $targetLaravel, string $targetPhp): array
    {
        $vendor = explode('/', $name)[0] . '/';
        $parts = static fn (array $version): array => array_filter(is_array($version['require'] ?? null) ? $version['require'] : [], static fn (string $p) => str_starts_with($p, $vendor), ARRAY_FILTER_USE_KEY);
        $newest = is_array($versions[0]['require'] ?? null) ? $versions[0]['require'] : [];
        // Symfony's components never ask for Laravel; a package that names it is judged by what it says.
        if ($vendor === 'symfony/' || ($versions[0] ?? []) === [] || $parts($versions[0]) === []
            || array_filter(array_keys($newest), static fn (string $p) => $p === 'laravel/framework' || str_starts_with($p, 'illuminate/')) !== []) {
            return $versions;
        }
        $responses = [];
        foreach (array_keys(array_merge(...array_map($parts, $versions))) as $part) {
            $responses[$part] = $this->http->request('GET', sprintf(self::METADATA_URL, $part));
        }
        $releases = [];
        foreach ($responses as $part => $response) {
            try {
                $releases[$part] = MetadataMinifier::expand($response->toArray()['packages'][$part] ?? []);
            } catch (\Throwable) {
                // Not known: no reason to leave a release out.
            }
        }
        $fits = [];

        return array_values(array_filter($versions, function (array $version) use ($parts, $releases, $targetLaravel, $targetPhp, &$fits): bool {
            foreach ($parts($version) as $part => $constraint) {
                if (($releases[$part] ?? []) === [] || $constraint === 'self.version') {
                    continue;
                }
                $fits["{$part} {$constraint}"] ??= array_filter($releases[$part], fn (array $r) => $this->overlaps((string) $constraint, (string) $r['version'])
                    && $this->supports($r, $targetLaravel, $targetPhp)) !== [];
                if (!$fits["{$part} {$constraint}"]) {
                    return false;
                }
            }

            return true;
        }));
    }

    /** @return list<string> the namespaces a package's newest release gives its classes ("Dingo\\Api\\"); empty when not known */
    public function namespaces(string $package): array
    {
        try {
            $newest = MetadataMinifier::expand($this->http->request('GET', sprintf(self::METADATA_URL, $package))->toArray()['packages'][$package] ?? [])[0] ?? [];
        } catch (\Throwable) {
            return [];
        }
        $autoload = is_array($newest['autoload'] ?? null) ? $newest['autoload'] : [];

        return array_map('strval', array_keys(($autoload['psr-4'] ?? []) + ($autoload['psr-0'] ?? [])));
    }

    /**
     * True when a successor gives every namespace of the package it follows (dingo/api → api-ecosystem-for-laravel/dingo-api):
     * the code that uses it stays as it is. Another namespace is another API (paypal-checkout-sdk → paypal-server-sdk).
     *
     * @param list<string> $old
     * @param list<string> $new
     */
    public static function sameNamespaces(array $old, array $new): bool
    {
        $covered = static fn (string $namespace) => array_filter($new, static fn (string $n) => trim($n, '\\') !== '' && str_starts_with(strtolower(trim($namespace, '\\') . '\\'), strtolower(trim($n, '\\') . '\\'))) !== [];

        return $old !== [] && array_filter($old, static fn (string $n) => !$covered($n)) === [];
    }

    /** @return array<string, string> what a release of the package requires; empty when it is not known */
    public function requiresOf(string $package, string $version): array
    {
        try {
            $versions = MetadataMinifier::expand($this->http->request('GET', sprintf(self::METADATA_URL, $package))->toArray()['packages'][$package] ?? []);
        } catch (\Throwable) {
            return [];
        }
        foreach ($versions as $release) {
            if (ltrim((string) $release['version'], 'v') === ltrim($version, 'v')) {
                return is_array($release['require'] ?? null) ? array_map('strval', $release['require']) : [];
            }
        }

        return [];
    }

    /**
     * The nearest major that leaves the app's other packages where they are, when the newest one does not: a Filament
     * plugin fixed in 2.x (Filament 3) and in 4.x (Filament 5) must not take the whole admin panel to Filament 5.
     *
     * @param string $constraint the app's constraint today
     * @param string $latest the newest compatible release, which would be taken otherwise
     * @param array<string, string> $others package => constraint of the app's other requirements
     * @return string|null its newest release, or null when the newest major is as good
     */
    public function nearerMajor(string $package, string $constraint, string $latest, int $targetLaravel, string $targetPhp, array $others): ?string
    {
        if (!preg_match('/(\d+)/', $constraint, $c) || self::major(ltrim($latest, 'v')) <= (int) $c[1] + 1) {
            return null;
        }
        try {
            $versions = MetadataMinifier::expand($this->http->request('GET', sprintf(self::METADATA_URL, $package))->toArray()['packages'][$package] ?? []);
        } catch (\Throwable) {
            return null;
        }
        unset($others[$package], $others['laravel/framework'], $others['php']);
        $fitting = [];
        foreach ($versions as $version) {
            $number = ltrim((string) $version['version'], 'v');
            $major = self::major($number);
            if ($major <= (int) $c[1] || VersionParser::parseStability($number) !== 'stable' || !$this->supports($version, $targetLaravel, $targetPhp)) {
                continue;
            }
            $require = is_array($version['require'] ?? null) ? $version['require'] : [];
            $fits = array_filter($others, fn (string $wanted, string $name) => isset($require[$name]) && !$this->overlaps((string) $require[$name], $wanted), ARRAY_FILTER_USE_BOTH) === [];
            if ($fits && (!isset($fitting[$major]) || version_compare($number, $fitting[$major], '>'))) {
                $fitting[$major] = $number;
            }
        }
        if ($fitting === [] || isset($fitting[self::major(ltrim($latest, 'v'))])) {
            return null;
        }

        return $fitting[min(array_keys($fitting))];
    }

    /**
     * Plugins follow the package they extend: judged by Laravel alone, Breezy 1 (Filament 2) looks fine on Laravel 12 while
     * the panel goes to Filament 3, and the conflict then takes everything to the newest major, one package after the other.
     * For each package whose releases within its constraint all refuse the new major of another one: its nearest major that
     * accepts it. A plugin that never said which major it extends (filament-impersonate 2) goes to the first that says so.
     *
     * @param array<string, Dependency> $dependencies the packages that may move
     * @param array<string, string> $constraints every requirement of the app, as this step leaves it
     * @param array<string, string> $moved the packages this step takes to another major => their new constraint
     * @return array<string, string> package => constraint
     */
    public function followers(array $dependencies, array $constraints, array $moved, int $targetLaravel, string $targetPhp): array
    {
        if ($moved === []) {
            return [];
        }
        $responses = [];
        foreach (array_keys($dependencies + $moved) as $name) {
            $responses[$name] = $this->http->request('GET', sprintf(self::METADATA_URL, $name));
        }
        $releases = [];
        foreach ($responses as $name => $response) {
            try {
                $releases[$name] = array_values(array_filter(
                    MetadataMinifier::expand($response->toArray()['packages'][$name] ?? []),
                    static fn (array $v) => VersionParser::parseStability((string) $v['version']) === 'stable',
                ));
            } catch (\Throwable) {
                $releases[$name] = [];
            }
        }
        // Released together ("filament/forms": "self.version"): a plugin may name only the part it uses.
        $family = [];
        foreach ($moved as $name => $constraint) {
            $family[$name] = [$name => $constraint];
            foreach ($releases[$name] as $release) {
                if ($this->satisfiedBy(ltrim((string) $release['version'], 'v'), $constraint)) {
                    $family[$name] += array_fill_keys(array_keys((array) ($release['require'] ?? []), 'self.version', true), $constraint);
                    break;
                }
            }
        }
        $found = [];
        foreach ($dependencies as $name => $dependency) {
            $installed = ltrim((string) $dependency->installed, 'v');
            if (!preg_match('/^\d+(\.\d+)*$/', $installed) || !isset($constraints[$name])) {
                continue;
            }
            $others = array_diff_key($family, [$name => true]);
            $names = static fn (array $release, array $parts): bool => array_intersect_key((array) ($release['require'] ?? []), $parts) !== [];
            $accepts = fn (array $release): bool => array_filter($others, fn (array $parts): bool => !$this->acceptsParts($release, $parts)) === [];
            $usable = array_values(array_filter($releases[$name], fn (array $r) => version_compare(ltrim((string) $r['version'], 'v'), $installed, '>=') && $this->supports($r, $targetLaravel, $targetPhp)));
            $within = array_values(array_filter($usable, fn (array $r) => $this->satisfiedBy(ltrim((string) $r['version'], 'v'), $constraints[$name])));
            if ($within === []) {
                continue; // blocked or replaced: decided elsewhere
            }
            $silentAbout = [];
            foreach ($others as $host => $parts) {
                if (str_contains($name, explode('/', $host)[0]) && array_filter($within, static fn (array $r) => $names($r, $parts)) === []
                    && array_filter($usable, static fn (array $r) => $names($r, $parts)) !== []) {
                    $silentAbout[] = $parts;
                }
            }
            if ($silentAbout === [] && array_filter($within, $accepts) !== []) {
                continue;
            }
            $highest = max(array_map(static fn (array $r) => self::major(ltrim((string) $r['version'], 'v')), $within));
            $nearest = null;
            foreach ($usable as $release) {
                $number = ltrim((string) $release['version'], 'v');
                if ($this->satisfiedBy($number, $constraints[$name]) || self::major($number) < $highest || !$accepts($release)
                    || array_filter($silentAbout, static fn (array $parts) => !$names($release, $parts)) !== []) {
                    continue;
                }
                if ($nearest === null || self::major($number) < self::major($nearest) || (self::major($number) === self::major($nearest) && version_compare($number, $nearest, '>'))) {
                    $nearest = $number;
                }
            }
            if ($nearest !== null) {
                $found[$name] = '^' . $this->majorConstraintOf($nearest);
            }
        }

        return $found;
    }

    /**
     * The newest major of a package others extend can be out of reach for one of them: Filament 5 for a plugin that stops
     * at Filament 4, while Filament 4 runs on this Laravel and every plugin has a release for it. Then the package goes to
     * the lowest major that leaves the fewest of them behind, its plugins to their releases for it, and later bumps of the
     * same step do not take them past it.
     *
     * @param array<string, string> $bumps package => new constraint
     * @param array<string, Dependency> $dependencies the app's packages that may move
     * @param array<string, string> $constraints every requirement of the app, as it is now
     * @param array<string, string> $settled the packages kept at a major this way earlier in the step => their constraint
     * @return array{array<string, string>, array<string, string>} the bumps to make, the packages settled
     */
    public function withinReach(array $bumps, array $dependencies, array $constraints, array $settled, int $targetLaravel, string $targetPhp): array
    {
        $bumps = array_diff_key($bumps, $settled);
        $releases = [];
        $usable = function (string $name) use (&$releases, $dependencies, $targetLaravel, $targetPhp): array {
            $installed = ltrim((string) ($dependencies[$name]->installed ?? ''), 'v');

            return $releases[$name] ??= array_values(array_filter($this->stableReleases($name), fn (array $r) => $this->supports($r, $targetLaravel, $targetPhp)
                && (!preg_match('/^\d+(\.\d+)*$/', $installed) || version_compare(ltrim((string) $r['version'], 'v'), $installed, '>='))));
        };
        $partsAt = function (string $host, int $major) use ($usable): ?array {
            foreach ($usable($host) as $release) {
                if (self::major(ltrim((string) $release['version'], 'v')) === $major) {
                    return [$host => "^{$major}.0"] + array_fill_keys(array_keys((array) ($release['require'] ?? []), 'self.version', true), "^{$major}.0");
                }
            }

            return null;
        };
        foreach ($bumps as $host => $bump) {
            if (!preg_match('/^\^(\d+)/', $bump, $to) || !preg_match('/(\d+)/', $constraints[$host] ?? '', $from) || (int) $to[1] <= (int) $from[1] + 1 || ($newest = $partsAt($host, (int) $to[1])) === null) {
                continue;
            }
            $extending = array_values(array_filter(array_keys(array_diff_key($dependencies, [$host => true])),
                static fn (string $name) => array_filter($usable($name), static fn (array $r) => array_intersect_key((array) ($r['require'] ?? []), $newest) !== []) !== []));
            $behind = fn (array $parts): int => count(array_filter($extending, fn (string $name) => array_filter($usable($name), fn (array $r) => $this->acceptsParts($r, $parts)) === []));
            $best = $behind($newest);
            $nearest = null;
            for ($major = (int) $from[1] + 1; $major < (int) $to[1]; $major++) {
                $parts = $partsAt($host, $major);
                if ($parts !== null && ($left = $behind($parts)) < $best) {
                    [$best, $nearest] = [$left, "^{$major}.0"];
                }
            }
            if ($nearest !== null) {
                $settled[$host] = $nearest;

                return [[$host => $nearest] + $this->followers(array_diff_key($dependencies, $settled), [$host => $nearest] + $constraints, [$host => $nearest], $targetLaravel, $targetPhp), $settled];
            }
        }
        // What goes past a package settled before (Livewire 4 beside Filament 4, a plugin's release for Filament 5) stays.
        foreach ($settled as $host => $constraint) {
            $parts = preg_match('/^\^(\d+)/', $constraint, $m) ? $partsAt($host, (int) $m[1]) : null;
            foreach ($parts === null ? [] : $bumps as $name => $bump) {
                $within = array_filter($usable($name), fn (array $r) => $this->satisfiedBy(ltrim((string) $r['version'], 'v'), $bump));
                $refuses = $within !== [] && array_filter($within, fn (array $r) => $this->acceptsParts($r, $parts)) === [];
                foreach ($refuses ? [] : array_keys($parts) as $part) {
                    $ofPart = array_filter($usable($part), fn (array $r) => $this->satisfiedBy(ltrim((string) $r['version'], 'v'), $constraint));
                    $refuses = $refuses || ($ofPart !== [] && array_filter($ofPart, fn (array $r) => !isset($r['require'][$name]) || $this->overlaps((string) $r['require'][$name], $bump)) === []);
                }
                if ($refuses) {
                    unset($bumps[$name]);
                }
            }
        }

        return [$bumps, $settled];
    }

    /** Whether a release works with these versions of the packages it names. @param array<string, mixed> $release @param array<string, string> $parts */
    private function acceptsParts(array $release, array $parts): bool
    {
        foreach (array_intersect_key((array) ($release['require'] ?? []), $parts) as $part => $wanted) {
            // Released together with it: the same number.
            if (!$this->overlaps($wanted === 'self.version' ? ltrim((string) $release['version'], 'v') : (string) $wanted, $parts[$part])) {
                return false;
            }
        }

        return true;
    }

    /** @return list<array<string, mixed>> newest first; empty when Packagist does not know it */
    private function stableReleases(string $package): array
    {
        try {
            return array_values(array_filter(
                MetadataMinifier::expand($this->http->request('GET', sprintf(self::METADATA_URL, $package))->toArray()['packages'][$package] ?? []),
                static fn (array $v) => VersionParser::parseStability((string) $v['version']) === 'stable',
            ));
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * A release without known vulnerabilities that only a newer PHP installs (laravolt/avatar 8.0.2 needs PHP 8.3, and
     * everything before it is vulnerable).
     *
     * @param list<string> $phps the newer PHP versions the upgrade may use, oldest first
     * @return array{string, string}|null the release and the oldest PHP it works with, or null when there is none
     */
    public function secureWithNewerPhp(string $package, int $targetLaravel, array $phps): ?array
    {
        if ($phps === []) {
            return null;
        }
        try {
            $versions = MetadataMinifier::expand($this->http->request('GET', sprintf(self::METADATA_URL, $package))->toArray()['packages'][$package] ?? []);
            $affected = array_column($this->http->request('GET', sprintf(self::ADVISORIES_URL, $package))->toArray()['advisories'][$package] ?? [], 'affectedVersions');
        } catch (\Throwable) {
            return null;
        }
        foreach ($phps as $php) {
            $found = null;
            foreach ($versions as $version) {
                $number = ltrim((string) $version['version'], 'v');
                if (VersionParser::parseStability($number) !== 'stable' || !$this->supports($version, $targetLaravel, $php)
                    || array_filter($affected, static fn (string $range) => Semver::satisfies($number, $range)) !== []) {
                    continue;
                }
                $found = $found === null || version_compare($number, $found, '>') ? $number : $found;
            }
            if ($found !== null) {
                return [$found, $php];
            }
        }

        return null;
    }

    /**
     * Whether a release is made for a Laravel after this one: it says so itself, or a sister package it requires does
     * (yajra/laravel-datatables-export 13 → yajra/laravel-datatables-buttons 13 → illuminate/console ^13), in every
     * release of it that would do.
     *
     * @param array<string, mixed> $release
     */
    private function needsLaterLaravel(array $release, int $laravel): bool
    {
        $require = self::requirementsOf($release);
        if (self::laravelFit($require, $laravel) > 0) {
            return true;
        }
        $vendor = strtok((string) ($release['name'] ?? ''), '/') . '/';
        foreach ($vendor === '/' ? [] : $require as $name => $constraint) {
            if (!str_starts_with((string) $name, $vendor)) {
                continue;
            }
            $later = null;
            foreach ($this->sisters[$name] ??= MetadataMinifier::expand($this->http->request('GET', sprintf(self::METADATA_URL, $name))->toArray()['packages'][$name] ?? []) as $version) {
                $number = ltrim((string) $version['version'], 'v');
                if (VersionParser::parseStability($number) !== 'stable' || !Semver::satisfies($number, $constraint)) {
                    continue;
                }
                $later = self::laravelFit(self::requirementsOf($version), $laravel) > 0;
                if (!$later) {
                    break;
                }
            }
            if ($later === true) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, string> $require @return int 0 when a release goes with this Laravel (or says nothing), 1 when it is for later ones, -1 for older ones */
    private static function laravelFit(array $require, int $laravel): int
    {
        $parser = new VersionParser();
        foreach ($require as $name => $constraint) {
            if (($name === 'laravel/framework' || str_starts_with($name, 'illuminate/'))
                && !Intervals::haveIntersections($wanted = $parser->parseConstraints($constraint), $parser->parseConstraints("^{$laravel}.0"))) {
                return Intervals::haveIntersections($wanted, $parser->parseConstraints('>=' . ($laravel + 1))) ? 1 : -1;
            }
        }

        return 0;
    }

    /** @param array<string, mixed> $release @return array<string, string> what it requires, "self.version" (Filament's sister packages) as the version it is */
    private static function requirementsOf(array $release): array
    {
        $own = ltrim((string) ($release['version'] ?? '*'), 'v');

        return array_map(static fn ($constraint) => str_replace('self.version', $own, (string) $constraint), (array) ($release['require'] ?? []));
    }

    /**
     * The advisories of the last RECENT_DAYS that alone keep Composer from installing a package: the releases asked for
     * have no other known vulnerability, and none of them is free of these.
     *
     * @param string $constraint the releases the app (or what needs the package) accepts
     * @param list<string> $ids the advisories Composer named
     * @param string|null $neededBy the package that asks for it: when a release of it for the step's Laravel takes a fixed one
     *     (or does without the package), there is nothing to wait for
     * @param int|null $laravel the Laravel the step goes to: the same, when that takes a fixed one (Carbon 3 instead of 2)
     * @return array{advisories: array<string, array{title: string, link: string, reported: string, days: int, affected: string}>, fixedIn: ?string}|null
     */
    public function onlyRecentAdvisories(string $package, string $constraint, array $ids, ?string $neededBy = null, ?int $laravel = null, ?\DateTimeImmutable $now = null): ?array
    {
        $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        try {
            $versions = MetadataMinifier::expand($this->http->request('GET', sprintf(self::METADATA_URL, $package))->toArray()['packages'][$package] ?? []);
            $known = $this->http->request('GET', sprintf(self::ADVISORIES_URL, $package))->toArray()['advisories'][$package] ?? [];
            $recent = $old = [];
            foreach ($known as $advisory) {
                $id = (string) ($advisory['advisoryId'] ?? '');
                $reported = new \DateTimeImmutable((string) ($advisory['reportedAt'] ?? '1970-01-01'), new \DateTimeZone('UTC'));
                $days = max(0, intdiv($now->getTimestamp() - $reported->getTimestamp(), 86400));
                if ($days > self::RECENT_DAYS || !in_array($id, $ids, true)) {
                    $old[] = (string) $advisory['affectedVersions'];
                    continue;
                }
                $recent[$id] = ['title' => (string) ($advisory['title'] ?? ''), 'link' => (string) ($advisory['link'] ?? ''), 'reported' => $reported->format('Y-m-d'), 'days' => $days, 'affected' => (string) $advisory['affectedVersions']];
            }
            $in = static fn (string $number, array $ranges): bool => array_filter($ranges, static fn (string $range) => Semver::satisfies($number, $range)) !== [];
            $blocked = $secure = [];
            foreach ($versions as $version) {
                $number = ltrim((string) $version['version'], 'v');
                if (VersionParser::parseStability($number) !== 'stable' || $in($number, $old)) {
                    continue;
                }
                $hit = $in($number, array_column($recent, 'affected'));
                if (!$hit) {
                    $secure[] = $number;
                }
                if (Semver::satisfies($number, $constraint)) {
                    if (!$hit) {
                        return null; // a release without it is there: something else is in the way
                    }
                    $blocked[] = $number;
                }
            }
            $takesFixed = static fn (?string $wanted): bool => $wanted !== null && Semver::satisfiedBy($secure, $wanted) !== [];
            if ($neededBy !== null) {
                $releases = array_filter(MetadataMinifier::expand($this->http->request('GET', sprintf(self::METADATA_URL, $neededBy))->toArray()['packages'][$neededBy] ?? []),
                    static fn (array $version) => VersionParser::parseStability((string) $version['version']) === 'stable');
                usort($releases, static fn (array $a, array $b) => version_compare(ltrim((string) $b['version'], 'v'), ltrim((string) $a['version'], 'v')));
                $stuck = false; // a release that wants a blocked one was seen: older ones without the package did not have it yet
                foreach ($releases as $i => $release) {
                    $wanted = $release['require'][$package] ?? null;
                    if ($wanted !== null ? !$takesFixed($wanted) : $stuck) {
                        $stuck = true;
                    } elseif ($i === 0 ? $laravel === null || !$this->needsLaterLaravel($release, $laravel)
                        : $laravel !== null && self::laravelFit(self::requirementsOf($release), $laravel) === 0 && !$this->needsLaterLaravel($release, $laravel)) {
                        return null;
                    }
                }
            }
            if ($laravel !== null) {
                $framework = self::latestStableOfMajor(MetadataMinifier::expand($this->http->request('GET', sprintf(self::METADATA_URL, 'laravel/framework'))->toArray()['packages']['laravel/framework'] ?? []), $laravel);
                if ($takesFixed($framework['require'][$package] ?? null)) {
                    return null;
                }
            }
        } catch (\Throwable) {
            return null;
        }
        if ($blocked === []) {
            return null;
        }
        usort($blocked, 'version_compare');
        $fixed = array_values(array_filter($secure, static fn (string $v) => version_compare($v, (string) end($blocked), '>')));
        usort($fixed, 'version_compare');

        return ['advisories' => $recent, 'fixedIn' => $fixed[0] ?? null];
    }

    /**
     * @param list<array<string, mixed>> $versions Expanded Packagist metadata, newest first.
     * @param array<string, mixed>|null $frameworkRelease Metadata of the target laravel/framework release:
     *        its require/conflict maps catch clashes through shared dependencies (e.g. symfony/console).
     */
    public function judge(Dependency $dependency, array $versions, int $targetLaravel, string $targetPhp, ?array $frameworkRelease = null): PackageVerdict
    {
        $abandoned = $versions[0]['abandoned'] ?? false;

        $compatible = [];
        foreach ($versions as $version) {
            $number = (string) $version['version'];
            if (VersionParser::parseStability($number) !== 'stable') {
                continue;
            }
            if ($this->supports($version, $targetLaravel, $targetPhp)
                && ($frameworkRelease === null || $this->agreesWithFramework($dependency->name, $version, $frameworkRelease))) {
                $compatible[] = ltrim($number, 'v');
            }
        }

        if ($compatible === []) {
            $note = "No stable release supports Laravel {$targetLaravel} with PHP {$targetPhp}.";
            if ($abandoned !== false) {
                $note .= ' Package is abandoned' . (is_string($abandoned) ? "; suggested replacement: {$abandoned}." : '.');
            }

            return new PackageVerdict($dependency, PackageVerdict::BLOCKED, null, $note);
        }

        usort($compatible, static fn (string $a, string $b) => version_compare($b, $a));
        $latest = $compatible[0];

        // Older than what is installed does not count: before a package named the Laravel it supports, every release looks
        // compatible (filament's tags plugin 2.0.14 on Laravel 12), and the app would stay on a major that does not install.
        $inUse = $dependency->installed !== null && preg_match('/^v?\d+(\.\d+)*$/', $dependency->installed) ? ltrim($dependency->installed, 'v') : null;
        $insideCurrent = array_values(array_filter($compatible, fn (string $v) => Semver::satisfies($v, $dependency->constraint) && ($inUse === null || version_compare($v, $inUse, '>='))));
        if ($insideCurrent !== []) {
            $status = PackageVerdict::OK;
            $best = $insideCurrent[0];
            $note = self::major($latest) > self::major($best) ? "Newer major also compatible: {$latest}." : '';

            $suggested = null;

            // A loose constraint ("*", ">=6") can hide a major jump from what is actually installed.
            // When the installed major already supports the target, pinning it is the smaller change.
            $installed = $dependency->installed;
            if ($installed !== null && ctype_digit(explode('.', $installed)[0]) && self::major($best) > self::major($installed)) {
                $sameMajor = array_values(array_filter($insideCurrent, static fn (string $v) => self::major($v) === self::major($installed)));
                if ($sameMajor !== []) {
                    $best = $sameMajor[0];
                    $suggested = self::caret($best);
                    $note = sprintf('Constraint "%s" would allow a jump to %d; %s already supports the target: pin to %s.', $dependency->constraint, self::major($latest), $best, $suggested);
                } else {
                    $status = PackageVerdict::BUMP;
                    $suggested = '^' . $this->majorConstraintOf($best);
                    $note = sprintf('Major jump %d → %d (constraint "%s" already allows it): check its upgrade notes.', self::major($installed), self::major($best), $dependency->constraint);
                }
            }
        } else {
            // The smallest jump that works: the lowest major with a compatible release, its newest release.
            // (Livewire 2 on Laravel 12: 3.x, not 4.x. Fewer breaking changes to deal with in one step.)
            // Never below what is installed: old releases without an illuminate/* requirement look compatible with
            // everything (yajra/laravel-datatables-oracle 1.5 "supports" Laravel 12).
            $status = PackageVerdict::BUMP;
            $installed = $dependency->installed;
            $floor = $installed !== null && ctype_digit(explode('.', ltrim($installed, 'v'))[0]) ? self::major($installed) : null;
            // Newer than what is installed: a later major, or a later release of the same major when the constraint
            // pins a minor ("3.5.*" while 3.16 supports the target).
            // A branch is installed ("dev-develop" as ^12.0): the constraint says which major it stands for (not a number in the
            // branch's own name, "dev-laravel-9").
            $branch = $floor === null && $installed !== null && preg_match('/(?:^|\sas\s)[\s^~>=v]*(\d+)(?:\.|$)/', $dependency->constraint, $c) ? (int) $c[1] : null;
            $forward = $floor === null ? array_values(array_filter($compatible, static fn (string $v) => $branch === null || self::major($v) >= $branch)) : array_values(array_filter($compatible, static fn (string $v) => self::major($v) > $floor
                || (self::major($v) === $floor && version_compare(ltrim($v, 'v'), ltrim((string) $installed, 'v'), '>'))));
            if ($forward === []) {
                return new PackageVerdict($dependency, PackageVerdict::BLOCKED, null, "No release newer than {$installed} supports Laravel {$targetLaravel} with PHP {$targetPhp}.");
            }
            $lowestMajor = min(array_map(static fn (string $v) => self::major($v), $forward));
            $best = array_values(array_filter($forward, static fn (string $v) => self::major($v) === $lowestMajor))[0];
            $suggested = '^' . $this->majorConstraintOf($best);
            $note = "Change constraint to {$suggested}.";
        }

        if ($abandoned !== false) {
            $status = PackageVerdict::ABANDONED;
            $note = 'Package is abandoned' . (is_string($abandoned) ? "; suggested replacement: {$abandoned}." : '; look for a maintained alternative.');
        }

        return new PackageVerdict($dependency, $status, $best, $note, $suggested, $latest);
    }

    /**
     * The target framework release and this package version must agree on
     * every dependency they share, and neither may declare a conflict with the other.
     *
     * @param array<string, mixed> $version
     * @param array<string, mixed> $framework
     */
    private function agreesWithFramework(string $name, array $version, array $framework): bool
    {
        $number = ltrim((string) $version['version'], 'v');
        $frameworkRequire = is_array($framework['require'] ?? null) ? $framework['require'] : [];
        // Laravel's testing layer extends PHPUnit, so the PHPUnit range the framework is
        // tested against is a real requirement even though it only appears in require-dev.
        foreach (self::REQUIRED_DEV_OF_FRAMEWORK as $package) {
            if (isset($framework['require-dev'][$package])) {
                $frameworkRequire[$package] ??= $framework['require-dev'][$package];
            }
        }
        $frameworkConflict = is_array($framework['conflict'] ?? null) ? $framework['conflict'] : [];

        if (isset($frameworkRequire[$name]) && !$this->satisfiedBy($number, (string) $frameworkRequire[$name])) {
            return false;
        }
        if (isset($frameworkConflict[$name]) && $this->satisfiedBy($number, (string) $frameworkConflict[$name])) {
            return false;
        }

        $require = is_array($version['require'] ?? null) ? $version['require'] : [];
        foreach ($require as $package => $constraint) {
            if ($package === 'php' || str_starts_with($package, 'ext-') || !isset($frameworkRequire[$package])) {
                continue;
            }
            if (!$this->overlaps((string) $constraint, (string) $frameworkRequire[$package])) {
                return false;
            }
        }

        return true;
    }

    private function satisfiedBy(string $version, string $constraint): bool
    {
        try {
            return Semver::satisfies($version, $constraint);
        } catch (\UnexpectedValueException) {
            return true;
        }
    }

    /** @param list<array<string, mixed>> $versions */
    private static function latestStableOfMajor(array $versions, int $major): ?array
    {
        foreach ($versions as $version) {
            $number = ltrim((string) $version['version'], 'v');
            if (VersionParser::parseStability($number) === 'stable' && self::major($number) === $major) {
                return $version;
            }
        }

        return null;
    }

    private static function major(string $version): int
    {
        return (int) explode('.', $version)[0];
    }

    /** @param array<string, mixed> $version */
    private function supports(array $version, int $targetLaravel, string $targetPhp): bool
    {
        $require = is_array($version['require'] ?? null) ? $version['require'] : [];
        $conflict = is_array($version['conflict'] ?? null) ? $version['conflict'] : [];

        if (isset($require['php']) && !$this->overlaps((string) $require['php'], "~{$targetPhp}.0")) {
            return false;
        }

        $laravelTarget = "^{$targetLaravel}.0";
        foreach ($require as $package => $constraint) {
            if (($package === 'laravel/framework' || str_starts_with($package, 'illuminate/'))
                && !$this->overlaps((string) $constraint, $laravelTarget)) {
                return false;
            }
        }

        foreach ($conflict as $package => $constraint) {
            if ($package === 'laravel/framework' && $this->overlaps((string) $constraint, $laravelTarget)) {
                return false;
            }
        }

        return true;
    }

    private function overlaps(string $a, string $b): bool
    {
        try {
            return $this->parser->parseConstraints($a)->matches($this->parser->parseConstraints($b));
        } catch (\UnexpectedValueException) {
            // Unparseable constraints (e.g. "self.version") are not ours to judge.
            return true;
        }
    }

    /** A whole major: "4.2.1" → "^4.0". Below 1.0 the minor is the major: "0.14.8" → "^0.14" ("^0.0" allows nothing). A branch stays itself. */
    public static function caret(string $version): string
    {
        if (!preg_match('/^v?\d/', $version)) {
            return $version;
        }
        $parts = explode('.', ltrim($version, 'v'));

        return $parts[0] === '0' ? '^0.' . ($parts[1] ?? '0') : "^{$parts[0]}.0";
    }

    /** "8.5.0" → "8.5", "4.0.7" → "4.0", "1.32.3" → "1.32" */
    private function majorConstraintOf(string $version): string
    {
        $parts = explode('.', $version);

        return $parts[0] . '.' . ($parts[1] ?? '0');
    }
}
