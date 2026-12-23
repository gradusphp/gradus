<?php

declare(strict_types=1);

namespace Gradus\Project;

final class Project
{
    /**
     * @param array<string, Dependency> $dependencies Direct dependencies (require + require-dev), keyed by name.
     */
    public function __construct(
        public readonly string $path,
        public readonly string $phpConstraint,
        public readonly string $laravelConstraint,
        public readonly ?string $laravelInstalled,
        public readonly int $laravelMajor,
        public readonly array $dependencies,
        public readonly bool $hasLockFile,
        public readonly bool $usesLegacySkeleton,
        public readonly int $phpFileCount,
        public readonly int $realTestCount,
        public readonly int $autoloadedFileCount,
        /** @var list<string> Packages installed only for development (composer.lock "packages-dev"): never deployed. */
        public readonly array $devOnlyPackages = [],
        /** @var array<string, array{version: string, php: string, requiredBy: list<string>}> locked packages not required directly, with a PHP constraint */
        public readonly array $indirectPhpConstraints = [],
        /** @var list<string> Packages composer.json takes from its own repositories (a "path" fork, a "package" entry), not from Packagist. */
        public readonly array $localPackages = [],
    ) {
    }

    /** Packages a Laravel upgrade must care about: everything except php, extensions and the framework itself. */
    public function upgradablePackages(): array
    {
        return array_filter(
            $this->dependencies,
            // A package from the app's own repositories (a fork kept in packages/) is the app's code: Packagist does
            // not decide which Laravel it supports, its composer.json does. illuminate/*, when
            // no package of that name is installed, is a part of the framework: it moves with it (frameworkParts()).
            fn (Dependency $d) => $d->name !== 'laravel/framework' && !self::isFrameworkPart($d) && str_contains($d->name, '/') && !in_array($d->name, $this->localPackages, true),
        );
    }

    /** @return array<string, Dependency> illuminate/* packages the app requires beside laravel/framework, which provides them */
    public function frameworkParts(): array
    {
        return array_filter($this->dependencies, self::isFrameworkPart(...));
    }

    private static function isFrameworkPart(Dependency $d): bool
    {
        return $d->installed === null && str_starts_with($d->name, 'illuminate/');
    }
}
