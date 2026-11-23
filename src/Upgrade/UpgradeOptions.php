<?php

declare(strict_types=1);

namespace LaravelUpgrader\Upgrade;

use LaravelUpgrader\Agent\AgentAdapter;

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
        /** The user's own coding agent, for what rules cannot fix (null: stop and report instead). */
        public readonly ?AgentAdapter $agent = null,
        /** Agent attempts per step at most. */
        public readonly int $agentAttempts = 10,
        public readonly int $agentTimeout = 1800,
        /** Continue a stopped run from .laravel-upgrader/upgrade-state.json. */
        public readonly bool $resume = false,
        /** A package with no release for the new major is kept as a local fork (packages/), its Laravel constraint widened. */
        public readonly bool $forkUnmaintained = false,
        /** @var array<string, string> the owner's answers to decisions: id => option (--decide=id=option) */
        public readonly array $decisions = [],
        /** A person is at the terminal: decisions are asked there instead of stopping the run. */
        public readonly bool $interactive = false,
        /** Agent attempts in a row without progress (fewer problems, none new) before the run stops. */
        public readonly int $agentPatience = 2,
        /** "full": pages must show what they showed (default); "status": only status codes, redirects and errors. */
        public readonly string $baselineScope = 'full',
        /** Compare with the baseline as recorded, instead of recording it again on the current version first. */
        public readonly bool $recordedBaseline = false,
    ) {
    }
}
