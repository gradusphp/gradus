<?php

declare(strict_types=1);

namespace LaravelUpgrader\Report\Client;

final class ClientReportOptions
{
    public const LANGUAGES = ['it', 'en'];

    public function __construct(
        public readonly string $lang = 'en',
        public readonly ?string $preparedBy = null,
        public readonly ?string $preparedFor = null,
        public readonly ?string $logoPath = null,
        /** Hourly rate: when set, the estimate shows amounts, not just hours. */
        public readonly ?float $hourlyRate = null,
        public readonly string $currency = '€',
        public readonly ?string $projectName = null,
    ) {
        if (!in_array($lang, self::LANGUAGES, true)) {
            throw new \InvalidArgumentException("Unsupported language '{$lang}'. Available: " . implode(', ', self::LANGUAGES));
        }
        if ($logoPath !== null && !is_file($logoPath)) {
            throw new \InvalidArgumentException("Logo not found: {$logoPath}");
        }
    }
}
