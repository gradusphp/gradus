<?php

declare(strict_types=1);

namespace LaravelUpgrader\Upgrade;

final class UpgradeOptions
{
    /** @param array<string, string> $phpBinaries minor => path */
    public function __construct(
        public readonly string $path,
        public readonly ?string $currentPhp = null,
        public readonly ?int $targetLaravel = null,
        public readonly ?string $targetPhp = null,
        public readonly bool $allowInsecureIntermediate = false,
        public readonly array $phpBinaries = [],
        public readonly ?string $composer = null,
        public readonly ?string $branch = null,
        public readonly bool $dryRun = false,
        public readonly bool $skipTests = false,
        public readonly bool $testDbIsDisposable = false,
        public readonly ?string $baselineDir = null,
        public readonly ?string $loginPassword = null,
        /** Remove the tool's test user once the whole upgrade succeeded. */
        public readonly bool $removeTestUser = true,
    ) {
    }
}
