<?php

declare(strict_types=1);

namespace Gradus\Audit;

use Symfony\Component\Process\Process;

/**
 * Known vulnerabilities in the locked dependency tree, via `composer audit`.
 * Composer sends package names and versions to Packagist's advisory API;
 * no source code leaves the machine.
 */
final class SecurityScanner
{
    public const SEVERITIES = ['critical', 'high', 'medium', 'low', 'unknown'];

    public function __construct(private readonly ?string $composerBinary = null)
    {
    }

    public function scan(string $projectPath): SecurityReport
    {
        $process = new Process(
            // --no-plugins/--no-scripts: never execute code from the audited project.
            // Gradus's own Composer (the tested version), run by Gradus's own PHP.
            [PHP_BINARY, $this->composerBinary ?? \Gradus\Upgrade\ComposerBinary::resolve(), 'audit', '--locked', '--format=json', '--no-interaction', '--no-plugins', '--no-scripts'],
            $projectPath,
            timeout: 120,
        );
        \Gradus\Console\Activity::run($process, 'Checking known vulnerabilities (composer audit)');

        // composer audit exits non-zero when it finds advisories, so the exit code alone means nothing.
        $data = json_decode($process->getOutput(), true);
        if (!is_array($data)) {
            throw new \RuntimeException('composer audit failed: ' . trim($process->getErrorOutput() ?: $process->getOutput()));
        }

        $advisories = [];
        foreach ($data['advisories'] ?? [] as $package => $items) {
            foreach ($items as $item) {
                $severity = strtolower((string) ($item['severity'] ?? ''));
                $advisories[] = new Advisory(
                    package: (string) $package,
                    title: (string) ($item['title'] ?? ''),
                    cve: $item['cve'] ?? null,
                    severity: in_array($severity, self::SEVERITIES, true) ? $severity : 'unknown',
                    link: $item['link'] ?? null,
                );
            }
        }

        $abandoned = [];
        foreach ($data['abandoned'] ?? [] as $package => $replacement) {
            $abandoned[(string) $package] = is_string($replacement) ? $replacement : null;
        }

        return new SecurityReport($advisories, $abandoned);
    }
}
