<?php

declare(strict_types=1);

namespace LaravelUpgrader\Audit;

final class UpgradeStep
{
    public const PHP = 'php';
    public const LARAVEL = 'laravel';

    public function __construct(
        public readonly string $kind,
        public readonly string $from,
        public readonly string $to,
        public readonly string $reason,
        /** @var list<int> intermediate Laravel majors crossed without stopping (no secure release to install) */
        public readonly array $via = [],
        /** The step's target has no release free of known advisories: Composer blocks it by default. */
        public readonly bool $insecureTarget = false,
    ) {
    }

    public function label(): string
    {
        return $this->kind === self::PHP
            ? "PHP {$this->from} → {$this->to}"
            : "Laravel {$this->from} → {$this->to}" . ($this->via !== [] ? ' (via ' . implode(', ', $this->via) . ')' : '');
    }
}
