<?php

declare(strict_types=1);

namespace Gradus\Upgrade;

use Gradus\Audit\UpgradeStep;

/**
 * Where an upgrade run is, so a stopped run can resume (upgrade --resume) after the problem was fixed:
 * <path>/.gradus/upgrade-state.json, never committed.
 */
final class UpgradeState
{
    public const PREPARE = 'prepare';
    public const VERIFY = 'verify';

    /**
     * @param list<UpgradeStep> $steps
     * @param int $done steps fully applied and verified
     * @param string|null $stoppedIn phase of step $done that stopped the run: prepare (dependencies, rules) or verify
     * @param array{names: list<string>, failed: array<string, string>}|null $testsBefore
     * @param list<string> $unstable
     * @param array{commits: list<string>, toReview: list<string>, notes: list<string>} $log
     */
    public function __construct(
        public readonly string $branch,
        public readonly string $startBranch,
        public readonly string $currentPhp,
        public readonly int $target,
        public readonly bool $allowInsecureIntermediate,
        public array $steps,
        public int $done = 0,
        public ?string $stoppedIn = null,
        public ?array $testsBefore = null,
        public array $unstable = [],
        public array $log = ['commits' => [], 'toReview' => [], 'notes' => []],
        /** @var array<string, string> locked versions when the current step started */
        public array $stepLockBefore = [],
        /** @var array<string, string>|null files whose class did not load before the upgrade; null: not checked */
        public readonly ?array $classesBefore = null,
    ) {
    }

    /** The Laravel major the upgrade started from; null when no step changes it (the first step may be a PHP one). */
    public function startedFromLaravel(): ?string
    {
        foreach ($this->steps as $step) {
            if ($step->kind === UpgradeStep::LARAVEL) {
                return $step->from;
            }
        }

        return null;
    }

    public static function file(string $path): string
    {
        return "{$path}/.gradus/upgrade-state.json";
    }

    public static function load(string $path): ?self
    {
        $data = json_decode((string) @file_get_contents(self::file($path)), true);
        if (!is_array($data) || ($data['version'] ?? null) !== 1) {
            return null;
        }
        $steps = array_map(static fn (array $s) => new UpgradeStep($s['kind'], $s['from'], $s['to'], $s['reason'], $s['via'], $s['insecureTarget']), $data['steps']);

        return new self($data['branch'], $data['startBranch'], $data['currentPhp'], $data['target'], $data['allowInsecureIntermediate'], $steps,
            $data['done'], $data['stoppedIn'], $data['testsBefore'], $data['unstable'], $data['log'], $data['stepLockBefore'] ?? [], $data['classesBefore'] ?? null);
    }

    public function save(string $path): void
    {
        \Gradus\Baseline\TestUser::keepOutOfGit($path);
        @mkdir(dirname(self::file($path)), 0700, true);
        file_put_contents(self::file($path), json_encode([
            'version' => 1,
            'branch' => $this->branch,
            'startBranch' => $this->startBranch,
            'currentPhp' => $this->currentPhp,
            'target' => $this->target,
            'allowInsecureIntermediate' => $this->allowInsecureIntermediate,
            'steps' => array_map(static fn (UpgradeStep $s) => ['kind' => $s->kind, 'from' => $s->from, 'to' => $s->to, 'reason' => $s->reason, 'via' => $s->via, 'insecureTarget' => $s->insecureTarget], $this->steps),
            'done' => $this->done,
            'stoppedIn' => $this->stoppedIn,
            'testsBefore' => $this->testsBefore,
            'unstable' => $this->unstable,
            'log' => $this->log,
            'stepLockBefore' => $this->stepLockBefore,
            'classesBefore' => $this->classesBefore,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
    }

    public static function forget(string $path): void
    {
        @unlink(self::file($path));
    }

    /** PHP version the app runs on after the steps done so far. */
    public function phpAfterDone(): string
    {
        $php = $this->currentPhp;
        foreach (array_slice($this->steps, 0, $this->done) as $step) {
            if ($step->kind === UpgradeStep::PHP) {
                $php = $step->to;
            }
        }

        return $php;
    }
}
