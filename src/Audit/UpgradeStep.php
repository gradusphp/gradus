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
    ) {
    }

    public function label(): string
    {
        return $this->kind === self::PHP
            ? "PHP {$this->from} → {$this->to}"
            : "Laravel {$this->from} → {$this->to}";
    }
}
