<?php

declare(strict_types=1);

namespace LaravelUpgrader\Audit;

final class SecurityReport
{
    /**
     * @param list<Advisory> $advisories
     * @param array<string, ?string> $abandoned package → suggested replacement
     */
    public function __construct(
        public readonly array $advisories,
        public readonly array $abandoned,
    ) {
    }

    /** Only advisories affecting code that is deployed, i.e. not in development-only packages. */
    public function production(array $devOnlyPackages): self
    {
        return new self(
            array_values(array_filter($this->advisories, static fn (Advisory $a) => !in_array($a->package, $devOnlyPackages, true))),
            $this->abandoned,
        );
    }

    /** @return array<string, int> severity → count, in SecurityScanner::SEVERITIES order */
    public function countBySeverity(): array
    {
        $counts = array_fill_keys(SecurityScanner::SEVERITIES, 0);
        foreach ($this->advisories as $advisory) {
            $counts[$advisory->severity]++;
        }

        return $counts;
    }

    /** @return array<string, array<string, int>> package → severity → count, worst packages first */
    public function byPackage(): array
    {
        $packages = [];
        foreach ($this->advisories as $advisory) {
            $packages[$advisory->package] ??= array_fill_keys(SecurityScanner::SEVERITIES, 0);
            $packages[$advisory->package][$advisory->severity]++;
        }

        uasort($packages, static fn (array $a, array $b) => array_values($b) <=> array_values($a));

        return $packages;
    }
}
